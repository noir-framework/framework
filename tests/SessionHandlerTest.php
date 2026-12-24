<?php

declare(strict_types=1);

namespace Noirapi\Tests;

use Noirapi\Lib\Session;
use Noirapi\Lib\Session\SessionHandlerFactory;
use Noirapi\Lib\Session\SQLiteSessionHandler;
use Noirapi\Tests\Support\TempApp;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Override;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SessionIdInterface;

final class SessionHandlerTest extends TestCase
{
    private TempApp $app;

    #[Before]
    public function createApp(): void
    {
        $this->app = new TempApp();
    }

    #[After]
    public function removeApp(): void
    {
        $this->app->remove();
    }

    public function testSqliteRoundTrip(): void
    {
        $handler = SessionHandlerFactory::create(['driver' => 'sqlite', 'dsn' => 'sessions.db']);
        self::assertInstanceOf(SQLiteSessionHandler::class, $handler);

        self::assertTrue($handler->open('', 'PHPSESSID'));
        self::assertSame('', $handler->read('abc'));
        self::assertTrue($handler->write('abc', 'user|i:1;'));
        self::assertSame('user|i:1;', $handler->read('abc'));
        self::assertTrue($handler->write('abc', 'user|i:2;'));
        self::assertSame('user|i:2;', $handler->read('abc'));
        self::assertTrue($handler->destroy('abc'));
        self::assertSame('', $handler->read('abc'));
        self::assertTrue($handler->close());
        self::assertFileExists($this->app->root . '/data/sessions.db');
    }

    public function testGcRemovesOldSessions(): void
    {
        $handler = SessionHandlerFactory::create(['driver' => 'sqlite', 'dsn' => 'sessions.db']);
        $handler->write('old', 'x');

        self::assertSame(0, $handler->gc(3600));
        self::assertGreaterThanOrEqual(1, $handler->gc(-1));
        self::assertSame('', $handler->read('old'));
    }

    /**
     * An expired session is deleted while it is read. Another request's write between the SELECT and the DELETE
     * must not make the DELETE fail at once with "database is locked" (busy_timeout does not cover a stale snapshot).
     */
    public function testExpiredWhileOthersWrite(): void
    {
        $path = $this->app->root . '/data/sessions.db';
        $handler = new class ($path, ['busy_timeout' => 5000, 'journal_mode' => 'wal']) extends SQLiteSessionHandler {
            public ?PDO $other = null;

            #[Override]
            protected function doDestroy(string $id): bool
            {
                $this->other?->exec("INSERT OR REPLACE INTO sessions VALUES ('b', 'x', " . time() . ')');

                return parent::doDestroy($id);
            }
        };
        $handler->write('warm', 'x');
        $other = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $other->exec("INSERT INTO sessions VALUES ('old', 'x', 0)");
        $handler->other = $other;

        self::assertSame('', $handler->read('old'));
        self::assertFalse($other->query("SELECT 1 FROM sessions WHERE id = 'old'")?->fetchColumn());
    }

    /**
     * Two requests at once: one signs out while the other still runs. Its write at the end must not bring the session
     * back, or a copied cookie would outlive the sign-out.
     */
    public function testAnEndedSessionStaysEnded(): void
    {
        $config = ['driver' => 'sqlite', 'dsn' => 'sessions.db'];
        $slow = SessionHandlerFactory::create($config);
        $slow->write('abc', 'user|i:1;');
        self::assertSame('user|i:1;', $slow->read('abc'));

        SessionHandlerFactory::create($config)->destroy('abc');
        self::assertTrue($slow->write('abc', 'user|i:1;'));
        self::assertTrue($slow->updateTimestamp('abc', 'user|i:1;'));

        self::assertSame('', SessionHandlerFactory::create($config)->read('abc'));
    }

    public function testUnknownDriver(): void
    {
        $this->expectException(RuntimeException::class);
        SessionHandlerFactory::create(['driver' => 'redis']);
    }

    /**
     * session.use_strict_mode only works for a handler that can tell whether an ID exists.
     */
    #[RunInSeparateProcess]
    public function testAnUnknownIdIsNotAdopted(): void
    {
        $handler = SessionHandlerFactory::create(['driver' => 'sqlite', 'dsn' => 'sessions.db']);
        ini_set('session.cache_limiter', '');
        session_set_save_handler($handler, true);

        $sent = str_repeat('a', 32);
        session_id($sent);
        Session::start();
        $issued = (string) session_id();
        self::assertNotSame($sent, $issued);
        $_SESSION['user'] = 1;
        session_write_close();

        session_id($issued);
        Session::start();
        self::assertSame($issued, session_id(), 'an existing session is kept');
        self::assertSame(1, $_SESSION['user']);
        session_write_close();
    }

    /** PHP 8.6 deprecates a handler without create_sid(), PHP 9 refuses it. */
    public function testMakesItsOwnSessionIds(): void
    {
        $handler = SessionHandlerFactory::create(['driver' => 'sqlite', 'dsn' => 'sessions.db']);
        self::assertInstanceOf(SessionIdInterface::class, $handler);

        $id = $handler->create_sid();
        self::assertMatchesRegularExpression('/^[a-zA-Z0-9,-]{22,256}$/', $id);
        self::assertNotSame($id, $handler->create_sid());
    }

    public function testValidateIdAndTimestamps(): void
    {
        $handler = SessionHandlerFactory::create(['driver' => 'sqlite', 'dsn' => 'sessions.db']);
        self::assertInstanceOf(SQLiteSessionHandler::class, $handler);
        self::assertFalse($handler->validateId('abc'));

        $handler->write('abc', 'x');
        self::assertTrue($handler->validateId('abc'));
        self::assertSame('x', $handler->read('abc'));

        self::assertTrue($handler->validateId('abc'));
        $handler->write('abc', 'y');
        self::assertSame('y', $handler->read('abc'), 'never what an older check read');

        $pdo = new PDO('sqlite:' . $this->app->root . '/data/sessions.db');
        $pdo->exec('UPDATE sessions SET last_activity = last_activity - 100');
        self::assertTrue($handler->updateTimestamp('abc', 'y'));
        self::assertGreaterThanOrEqual(time() - 5, (int) $pdo->query('SELECT last_activity FROM sessions')->fetchColumn());
    }
}
