<?php
namespace Eyika\Atom\Framework\Foundation\Console;

use Eyika\Atom\Framework\Foundation\Console\Contracts\QueueInterface;
use Eyika\Atom\Framework\Support\SignedPayload;
use Throwable;

/**
 * Drains the MySQL-backed job queue.
 *
 * Two run models, selected by options:
 *   - periodic (default): reserve and run due jobs until the pipeline is empty, then return.
 *     Invoke it on a schedule, e.g. Scheduler::command('queue:work')->everyMinute().
 *   - daemon (--daemon): stay resident, sleeping when idle, until a run-cap is hit. Run it
 *     under a process supervisor on hosts that permit long-lived processes.
 *
 * Run-caps (--max-jobs / --max-time / --once) bound a single invocation so a backlog can't make
 * one run overrun the next scheduler tick. The flock overlap guard (on by default) keeps two
 * workers off the same pipeline at once — the queue-worker equivalent of the scheduler's
 * withoutOverlapping(). A job that throws is buried for a later retry and logged; it never kills
 * the worker, so the rest of the batch still drains.
 */
class JobRunner
{
    /**
     * Attempt cap applied when the reserved payload is not a QueueInterface job (so it cannot be
     * asked for its own tries()). A real job's cap comes from ShouldQueue::tries(); both default to 3.
     */
    private const DEFAULT_TRIES = 3;

    /** @var array<string, mixed> */
    private array $options;

    /** @var resource|null Open handle whose flock is the overlap guard. */
    private $lockHandle = null;

    /**
     * @param array<string, mixed> $options daemon, once, max_jobs, max_time, sleep, pipeline, overlap_guard
     */
    public function __construct(array $options = [])
    {
        $this->options = array_merge([
            'daemon'        => false,
            'once'          => false,
            'max_jobs'      => 0,        // 0 = unlimited
            'max_time'      => 0,        // seconds; 0 = unlimited
            'sleep'         => 3,        // idle sleep (seconds), daemon mode only
            'pipeline'      => 'default',
            'overlap_guard' => true,
        ], $options);
    }

    public function __invoke(): void
    {
        $pipeline = (string) ($this->options['pipeline'] ?: 'default');

        if ($this->options['overlap_guard'] && !$this->acquireLock($pipeline)) {
            info("queue:work [{$pipeline}] skipped: another worker already holds the lock.");
            return;
        }

        try {
            $queue = $this->makeQueue($pipeline);
            $start = time();
            $processed = 0;

            while (true) {
                $job = $this->reserveNext($queue);

                if ($job !== null) {
                    $this->process($queue, $job);
                    $processed++;

                    if ($this->options['once']) {
                        break;
                    }
                    if ($this->maxJobs() > 0 && $processed >= $this->maxJobs()) {
                        break;
                    }
                } elseif (!$this->options['daemon']) {
                    break; // periodic mode: nothing due, drain-and-exit
                } elseif ($queue->sawContention()) {
                    // Not idle — this worker lost every race for a row that another worker took.
                    // Sleeping here is the starvation case: the busier the queue, the more often a
                    // worker would decide there was nothing to do and sleep on a backlog.
                    if ($this->maxTimeReached($start)) {
                        break;
                    }
                } else {
                    if ($this->maxTimeReached($start)) {
                        break;
                    }
                    sleep(max(1, (int) $this->options['sleep']));
                }

                if ($this->maxTimeReached($start)) {
                    break;
                }
            }
        } finally {
            $this->releaseLock();
        }
    }

    private function makeQueue(string $pipeline): Job_Queue
    {
        $queue = QueueConnector::make();
        $queue->watchPipeline($pipeline);

        return $queue;
    }

    /** Reserve the next pending job, falling back to a due buried job. Null when the pipeline is idle. */
    private function reserveNext(Job_Queue $queue): ?array
    {
        if (!empty($job = $queue->getNextJobAndReserve())) {
            return $job;
        }
        if (!empty($job = $queue->getNextBuriedJob())) {
            return $job;
        }
        return null;
    }

    private function process(Job_Queue $queue, array $job): void
    {
        $job_obj = null;
        try {
            $job_obj = SignedPayload::verify($job['payload']);

            if ($job_obj instanceof QueueInterface) {
                $job_obj->setJob($job);
                $job_obj->setQueue($queue);
                $job_obj->handle();
            } else {
                // A reserved-but-unrunnable payload: leave it reserved rather than looping on it.
                info('queue: reserved payload is not a QueueInterface job; skipping.');
            }
        } catch (Throwable $e) {
            // Isolate the failure and keep the worker alive so the rest of the batch still drains.
            $this->handleFailure($queue, $job, $job_obj, $e);
        }
    }

    /**
     * Decide a failed job's fate: retry (bury) or give up (dead-letter).
     *
     * The framework backstop. Previously a throwing job was buried on every drain and nothing ever
     * stopped re-selecting it, so "the app decides when to fail()" meant a job that always threw —
     * including one whose own fail() threw — retried forever. `getNextJobAndReserve()` /
     * `getNextBuriedJob()` increment and return `attempts`, which counts the CURRENT attempt, so once
     * it reaches the job's `tries()` the worker moves the job to the failed-jobs table and deletes it
     * from the live pipeline instead of re-burying — capping attempts at `tries()` (default 3) rather
     * than letting them saturate the TINYINT column at 255 while re-billing a non-idempotent job each
     * pass. The database copy + delete and the optional `failed()` hook are each best-effort and
     * wrapped, so neither a failJob() error nor a throwing hook can revive the job or kill the loop.
     *
     * A job may opt out with `tries() <= 0`, restoring indefinite retry for a genuinely idempotent
     * job that must never be dropped.
     */
    private function handleFailure(Job_Queue $queue, array $job, ?QueueInterface $job_obj, Throwable $e): void
    {
        $attempts = (int) ($job['attempts'] ?? 0);
        $maxTries = ($job_obj instanceof QueueInterface) ? $job_obj->tries() : self::DEFAULT_TRIES;
        $delay    = ($job_obj instanceof QueueInterface) ? $job_obj->getDelay() : 60;

        $exhausted = $maxTries > 0 && $attempts >= $maxTries;

        if (!$exhausted) {
            try {
                $queue->buryJob($job, $delay);
            } catch (Throwable) {
                // best-effort: never let a bury failure escape and kill the loop
            }
            logger()->error('queue: job failed, buried for retry: ' . $e->getMessage(), [
                'exception' => get_class($e),
                'job_id'    => $job['id'] ?? null,
                'attempts'  => $attempts,
                'max_tries' => $maxTries,
            ]);
            return;
        }

        // Attempts exhausted: dead-letter. Record it in the failed-jobs table, then remove it from
        // the live pipeline so it can never be reserved again.
        try {
            $queue->failJob($job);
            $queue->deleteJob($job);
        } catch (Throwable) {
            // best-effort: a failure to record/delete must not re-throw into the drain loop
        }

        if ($job_obj !== null && method_exists($job_obj, 'failed')) {
            try {
                $job_obj->failed($e);
            } catch (Throwable) {
                // the job's own failure hook must not resurrect or re-bury the job
            }
        }

        logger()->error('queue: job dead-lettered after exhausting attempts: ' . $e->getMessage(), [
            'exception' => get_class($e),
            'job_id'    => $job['id'] ?? null,
            'attempts'  => $attempts,
            'max_tries' => $maxTries,
        ]);
    }

    private function maxJobs(): int
    {
        return (int) $this->options['max_jobs'];
    }

    private function maxTimeReached(int $start): bool
    {
        $max = (int) $this->options['max_time'];
        return $max > 0 && (time() - $start) >= $max;
    }

    // ---- overlap guard (flock; the OS releases it automatically if the worker dies) ----

    private function acquireLock(string $pipeline): bool
    {
        $dir = storage_path('framework');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $safe = preg_replace('/[^A-Za-z0-9_.-]/', '_', $pipeline);
        $handle = @fopen($dir . '/queue-work-' . $safe . '.lock', 'c');

        if ($handle === false) {
            return true; // can't create a lock file — fail open rather than block the queue
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false; // another worker holds it
        }

        $this->lockHandle = $handle;
        return true;
    }

    private function releaseLock(): void
    {
        if (is_resource($this->lockHandle)) {
            @flock($this->lockHandle, LOCK_UN);
            @fclose($this->lockHandle);
            $this->lockHandle = null;
        }
    }
}
