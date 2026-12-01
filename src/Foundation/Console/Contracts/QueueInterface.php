<?php
namespace Eyika\Atom\Framework\Foundation\Console\Contracts;

use Eyika\Atom\Framework\Foundation\Console\Job_Queue;
use PDO;
use SQLite3;

interface QueueInterface
{
    
    /**
     * handles the queue logic
     * 
     * @return void
     */
    public function handle();

    public function setJob(array $job): void;

    public function setQueue(Job_Queue $queue): void;

    /**
     * Maximum number of attempts before the worker dead-letters the job to the failed-jobs table.
     *
     * This is the framework's backstop against a job that throws on every run: without a cap, a
     * throwing job is re-buried on every drain forever (saturating the TINYINT `attempts` column at
     * 255), and a paid, non-idempotent job — a Claude-API call that threw AFTER the external call
     * succeeded — was re-billed on every retry. The default is 3 (see ShouldQueue). Return <= 0 to
     * opt OUT of the backstop and retry indefinitely.
     */
    public function tries(): int;

    public function init (): self;

    public function delay(int $delay): self;

    // public function fail();

    // public function delete(): void;

    public function priority(int $prio): self;

    public static function dispatch(): self;

    public function onQueue(string $pipeline_name): self;

    public function onConnection(PDO|SQLite3 $connection): self;

    public function run(): void;
}