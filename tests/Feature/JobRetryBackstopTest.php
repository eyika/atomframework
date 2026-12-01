<?php

namespace Eyika\Atom\Framework\Tests\Feature;

use Eyika\Atom\Framework\Foundation\Console\Concerns\ShouldQueue;
use Eyika\Atom\Framework\Foundation\Console\Contracts\QueueInterface;
use Eyika\Atom\Framework\Foundation\Console\Job_Queue;
use Eyika\Atom\Framework\Foundation\Console\JobRunner;
use Eyika\Atom\Framework\Support\SignedPayload;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Throwable;

/**
 * JobRunner::process() buried a throwing job on every drain and relied entirely on the app to give
 * up ("the app decides when to fail()"). There was no framework backstop, so a job that always
 * threw — including one whose own failure hook threw — was re-buried indefinitely: `attempts`
 * saturated at 255 (TINYINT UNSIGNED) and the job kept retrying. In the real incident a paid,
 * non-idempotent Claude-API job threw AFTER the external call succeeded and was re-billed hundreds
 * of times.
 *
 * process() now reads the reserved row's `attempts` (which counts the current attempt) and, once it
 * reaches the job's `tries()` (default 3), moves the job to the failed-jobs table and deletes it
 * from the live pipeline instead of re-burying — so a throwing job is attempted exactly `tries()`
 * times, then dead-lettered. `tries() <= 0` opts out and restores indefinite retry.
 *
 * Driven on SQLite (no privileged lock grammar, no external daemon), through the real reserve/bury
 * seam so the attempt accounting is exercised end to end rather than mocked.
 */
class JobRetryBackstopTest extends TestCase
{
    private PDO $sqlite;
    private string $sqliteFile = '';

    protected function setUp(): void
    {
        parent::setUp();

        // logger()->error() in the failure path writes to the fixture app's log; make sure the dir
        // exists so a StreamHandler open can't be the thing that fails the test.
        @mkdir(storage_path('logs'), 0777, true);

        $this->sqliteFile = sys_get_temp_dir() . '/atom_retry_' . getmypid() . '_' . uniqid() . '.sqlite';
        @unlink($this->sqliteFile);
        $this->sqlite = new PDO('sqlite:' . $this->sqliteFile, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    protected function tearDown(): void
    {
        unset($this->sqlite);
        @unlink($this->sqliteFile);

        parent::tearDown();
    }

    private function queue(): Job_Queue
    {
        $queue = new Job_Queue(Job_Queue::QUEUE_TYPE_SQLITE, [
            Job_Queue::QUEUE_TYPE_SQLITE => [
                'table_name' => 'atomtest_retry_jobs',
                'failed_table_name' => 'atomtest_retry_failed',
                'use_compression' => false,
            ],
        ]);
        $queue->flushCache();
        $queue->addQueueConnection($this->sqlite);
        $queue->setPipeline('default');
        $queue->selectPipeline('default');

        return $queue;
    }

    /** Enqueue one job, signed exactly as ShouldQueue::run() does. */
    private function enqueue(Job_Queue $queue, object $job): void
    {
        $queue->addJob(SignedPayload::sign($job), 0, 1024, 0);
    }

    /** Reserve the next runnable job (pending, else a due buried one), mirroring JobRunner::reserveNext(). */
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

    /**
     * Drain the queue the way JobRunner::__invoke() would, with a hard iteration cap so a regression
     * that reintroduces infinite retry fails loudly instead of hanging.
     *
     * @return int how many times process() actually ran
     */
    private function drain(Job_Queue $queue, int $cap = 50): int
    {
        $process = new ReflectionMethod(JobRunner::class, 'process');
        $process->setAccessible(true);
        $runner = new JobRunner();

        $ran = 0;
        while ($ran < $cap) {
            $job = $this->reserveNext($queue);
            if ($job === null) {
                break;
            }
            $process->invoke($runner, $queue, $job);
            $ran++;
        }

        return $ran;
    }

    private function countJobs(string $table): int
    {
        return (int) $this->sqlite->query("SELECT COUNT(*) c FROM {$table}")->fetch()['c'];
    }

    // ----------------------------------------------------------------------------- the backstop

    public function test_an_always_throwing_job_is_attempted_exactly_tries_times_then_dead_lettered(): void
    {
        $queue = $this->queue();
        $this->enqueue($queue, new AlwaysThrowsJob());

        $ran = $this->drain($queue);

        $this->assertSame(3, $ran, 'the job should be attempted exactly tries()=3 times');
        $this->assertSame(0, $this->countJobs('atomtest_retry_jobs'), 'the dead-lettered job must be gone from the live pipeline');

        $failed = $this->sqlite->query('SELECT attempts FROM atomtest_retry_failed')->fetchAll();
        $this->assertCount(1, $failed, 'the job should be recorded once in the failed-jobs table');
        $this->assertSame(3, (int) $failed[0]['attempts'], 'attempts must cap at tries()=3, not saturate at 255');
    }

    public function test_the_dead_lettered_job_is_never_reselected(): void
    {
        $queue = $this->queue();
        $this->enqueue($queue, new AlwaysThrowsJob());
        $this->drain($queue);

        // A fresh drain has nothing to do — the pipeline is empty, nothing is buried.
        $this->assertSame([], $queue->getNextJobAndReserve());
        $this->assertSame([], $queue->getNextBuriedJob());
    }

    /** The incident's worst case: a job whose own failure hook throws must still be dead-lettered. */
    public function test_a_job_whose_failed_hook_throws_is_still_dead_lettered(): void
    {
        $queue = $this->queue();
        $this->enqueue($queue, new ThrowingFailedHookJob());

        $ran = $this->drain($queue);

        $this->assertSame(3, $ran);
        $this->assertSame(0, $this->countJobs('atomtest_retry_jobs'));
        $this->assertSame(1, $this->countJobs('atomtest_retry_failed'));
    }

    /** tries() <= 0 opts out of the backstop — the job stays buried and is never dead-lettered. */
    public function test_a_job_with_tries_zero_retries_indefinitely_and_is_not_dead_lettered(): void
    {
        $queue = $this->queue();
        $this->enqueue($queue, new RetriesForeverJob());

        // Cap the drain well below 255: with the opt-out it would otherwise never stop.
        $ran = $this->drain($queue, 12);

        $this->assertSame(12, $ran, 'the opt-out job keeps being retried');
        $this->assertSame(0, $this->countJobs('atomtest_retry_failed'), 'an opt-out job must never be dead-lettered');
        $this->assertSame(1, $this->countJobs('atomtest_retry_jobs'), 'it stays in the pipeline (buried), awaiting the next retry');
    }
}

/** Always throws; default tries() = 3. Delay 0 so the buried retry is immediately due in the test loop. */
class AlwaysThrowsJob implements QueueInterface
{
    use ShouldQueue;

    public function handle()
    {
        throw new RuntimeException('boom');
    }

    public function getDelay(): int
    {
        return 0;
    }
}

/** Throws, and its failed() hook throws too — the worst case from the real incident. */
class ThrowingFailedHookJob implements QueueInterface
{
    use ShouldQueue;

    public function handle()
    {
        throw new RuntimeException('boom');
    }

    public function failed(Throwable $e): void
    {
        throw new RuntimeException('the failure hook also throws');
    }

    public function getDelay(): int
    {
        return 0;
    }
}

/** Opts out of the backstop: tries() <= 0 means retry forever. */
class RetriesForeverJob implements QueueInterface
{
    use ShouldQueue;

    public function handle()
    {
        throw new RuntimeException('boom');
    }

    public function tries(): int
    {
        return 0;
    }

    public function getDelay(): int
    {
        return 0;
    }
}
