<?php

namespace Eyika\Atom\Framework\Tests\Unit\Support;

use Eyika\Atom\Framework\Support\Session\FileSessionHandler;
use ErrorException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * FileSessionHandler::gc() evaluated `filemtime($file) + $maxLifetime < time() && is_file($file)`,
 * calling filemtime() (and then a bare unlink()) BEFORE the is_file() check. A session file that
 * vanished mid-GC — a concurrent destroy(), or a parallel GC pass — made filemtime() emit
 * "stat failed" and unlink() "No such file or directory". gc() now checks is_file() first and
 * @-suppresses the unlink, matching the TOCTOU hardening already in destroy(), and returns the
 * count actually swept (the SessionHandlerInterface contract) rather than a bare `true`.
 */
class FileSessionHandlerGcTest extends TestCase
{
    private string $dir = '';
    private FileSessionHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/atom_filesess_' . getmypid() . '_' . uniqid();
        mkdir($this->dir, 0777, true);

        $this->handler = new FileSessionHandler();
        $path = new ReflectionProperty(FileSessionHandler::class, 'savePath');
        $path->setAccessible(true);
        $path->setValue($this->handler, $this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);

        parent::tearDown();
    }

    /** Run a callback with warnings/notices promoted to exceptions, so any stray warning fails the test. */
    private function withoutWarnings(callable $fn): mixed
    {
        set_error_handler(static function (int $errno, string $errstr): bool {
            throw new ErrorException($errstr, 0, $errno);
        });
        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }

    public function test_gc_deletes_expired_files_keeps_fresh_and_returns_the_count(): void
    {
        $expired = $this->dir . '/sess_expired';
        $fresh   = $this->dir . '/sess_fresh';
        file_put_contents($expired, 'old');
        file_put_contents($fresh, 'new');
        touch($expired, time() - 100000);
        touch($fresh, time());

        $deleted = $this->withoutWarnings(fn () => $this->handler->gc(60));

        $this->assertSame(1, $deleted, 'exactly the one expired file should be counted');
        $this->assertFileDoesNotExist($expired, 'the expired session file was not collected');
        $this->assertFileExists($fresh, 'a fresh session file must survive GC');
    }

    public function test_gc_emits_no_warning_and_returns_zero_on_an_empty_directory(): void
    {
        $deleted = $this->withoutWarnings(fn () => $this->handler->gc(60));

        $this->assertSame(0, $deleted);
    }

    /**
     * The regression the reorder guards: a glob entry that is not a regular file — a dangling
     * symlink is the realistic case for "a session file that just vanished" — must be stepped over
     * without filemtime() ever touching it. With filemtime() first this raised "stat failed"; now
     * is_file() short-circuits before it. Symlink creation is privileged on Windows, so this adds
     * coverage where the OS allows it without turning into a hard skip of the whole case.
     */
    public function test_gc_steps_over_a_vanished_file_without_warning(): void
    {
        $dangling = $this->dir . '/sess_dangling';
        $created = @symlink($this->dir . '/does_not_exist_' . uniqid(), $dangling);

        if ($created === false) {
            // No symlink privilege (typical on Windows). Fall back to a subdirectory entry: glob()
            // still returns it, is_file() is still false, and filemtime() must still not fire first.
            $dangling = $this->dir . '/sess_subdir';
            mkdir($dangling);
        }

        // A real expired file alongside it, so gc() has work to do either way.
        $expired = $this->dir . '/sess_expired';
        file_put_contents($expired, 'old');
        touch($expired, time() - 100000);

        $deleted = $this->withoutWarnings(fn () => $this->handler->gc(60));

        $this->assertSame(1, $deleted, 'only the real expired file should be collected');
        $this->assertFileDoesNotExist($expired);

        // The non-file entry must be left untouched (it is not a regular file).
        if (is_dir($dangling)) {
            @rmdir($dangling);
        } else {
            $this->assertTrue(is_link($dangling), 'the dangling symlink should be left in place');
            @unlink($dangling);
        }
    }
}
