<?php

namespace Eyika\Atom\Framework\Tests\Unit\Http;

use Eyika\Atom\Framework\Http\Session;
use PHPUnit\Framework\TestCase;

/**
 * Session::has() did `array_key_exists($key, $_SESSION)`, but $_SESSION is null until
 * session_start() runs and the constructor only registers a save handler — it never starts the
 * session. On any sessionless request that reached has() (directly, or via get()/unset()/forget(),
 * which all route through it) PHP fataled with "array_key_exists(): Argument #2 must be of type
 * array, null given". The path that surfaced it was error rendering itself —
 * ExceptionHandler::render() -> Response::back() -> Route::previous() -> Url::previous() ->
 * Session::get('previous_url') -> has() — so the handler masked the real exception with its own 500.
 */
class SessionSessionlessAccessTest extends TestCase
{
    /** @var mixed */
    private $savedSession;
    private bool $hadSession = false;

    protected function setUp(): void
    {
        parent::setUp();

        // Reproduce a request where no session was ever started: $_SESSION unset entirely.
        $this->hadSession = array_key_exists('_SESSION', $GLOBALS);
        if ($this->hadSession) {
            $this->savedSession = $_SESSION;
        }
        unset($GLOBALS['_SESSION']);
    }

    protected function tearDown(): void
    {
        if ($this->hadSession) {
            $_SESSION = $this->savedSession;
        } else {
            unset($GLOBALS['_SESSION']);
        }

        parent::tearDown();
    }

    public function test_has_returns_false_without_a_started_session_instead_of_fataling(): void
    {
        $session = new Session();

        // Before the fix this was a fatal TypeError, not a boolean.
        $this->assertFalse($session->has('anything'));
    }

    public function test_get_returns_the_default_without_a_started_session(): void
    {
        $session = new Session();

        $this->assertSame('fallback', $session->get('previous_url', 'fallback'));
        $this->assertNull($session->get('previous_url'));
    }

    public function test_unset_and_forget_are_no_ops_without_a_started_session(): void
    {
        $session = new Session();

        // Both route through has(); neither may fatal when $_SESSION is absent.
        $session->unset('previous_url');
        $session->forget('previous_url');

        $this->assertFalse($session->has('previous_url'));
    }

    /** $_SESSION explicitly null (seen between session_write_close() and the next start) is also safe. */
    public function test_has_is_safe_when_session_global_is_null(): void
    {
        $_SESSION = null;

        $session = new Session();

        $this->assertFalse($session->has('previous_url'));
        $this->assertSame('d', $session->get('previous_url', 'd'));
    }
}
