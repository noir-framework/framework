<?php

declare(strict_types=1);

namespace Noirapi\Helpers;

use Noirapi\Config;
use Override;
use Random\RandomException;
use RuntimeException;
use Tracy\NativeSession;
use Tracy\SessionStorage;

class TracyFileSession implements SessionStorage
{
    private const string FILE_PREFIX = 'sess_tracy_';
    private const int COOKIE_LIFETIME = 31_557_600;

    public string $cookieName = 'tracy-session';

    /**
     * Tracy's session storage for this app: files in the first writable folder of the session save path, the app's
     * temp, the upload folder and the system's temp, as Tracy's own storage never cleans up old sessions; PHP's native
     * session when none exists.
     *
     * @psalm-impure
     */
    public static function forThisApp(): SessionStorage
    {
        $savePath = session_save_path();
        $uploadTmp = ini_get('upload_tmp_dir');

        foreach ([$savePath, Config::getTemp(), $uploadTmp, sys_get_temp_dir()] as $dir) {
            if (is_string($dir) && $dir !== '' && is_dir($dir)) {
                return new self($dir);
            }
        }

        return new NativeSession();
    }

    /** probability that the clean() routine is started */
    public float $gcProbability = 0.03;
    private string $dir;

    /** @var resource|null */
    private $file;
    /** @noinspection PhpGetterAndSetterCanBeReplacedWithPropertyHooksInspection */
    private array $data = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(string $dir)
    {
        $this->dir = $dir;
    }


    /**
     * @return bool
     * @throws RandomException
     */
    #[Override]
    public function isAvailable(): bool
    {
        if (! is_resource($this->file)) {
            $this->open();
        }

        return true;
    }

    /**
     * $id is only ever used to build a file path after passing the allowlist
     * regex in open() (exactly 10 word characters, anchored), so it cannot
     * contain '/' or '..' and cannot escape $this->dir - safe for file ops.
     *
     * @psalm-taint-escape file
     * @psalm-taint-escape ssrf the id was checked against ^\w{10}$ and the path starts with our own directory
     * @psalm-taint-escape url_component same reason
     * @psalm-taint-escape url_path same reason
     *
     * @psalm-mutation-free
     */
    private function sessionFilePath(string $id): string
    {
        return $this->dir . '/' . self::FILE_PREFIX . $id;
    }

    /**
     * @return void
     * @throws RandomException
     */
    private function open(): void
    {
        $file = $this->openExisting($_COOKIE[$this->cookieName] ?? null);

        if ($file === null) {
            $id = bin2hex(random_bytes(5));
            $https = (bool) Config::get('is_https');
            setcookie($this->cookieName, $id, time() + self::COOKIE_LIFETIME, '/', '', secure: $https, httponly: true);

            $path = $this->sessionFilePath($id);
            $file = fopen($path, 'c+b');
            if ($file === false) {
                throw new RuntimeException("Unable to create file '$path'. " . (error_get_last()['message'] ?? ''));
            }
        }

        if (! flock($file, LOCK_EX)) {
            throw new RuntimeException('Unable to acquire exclusive lock on the Tracy session file.');
        }

        $this->file = $file;
        // Empty for a new session; unserialize('') is false without a warning
        $data = unserialize((string)stream_get_contents($this->file), ['allowed_classes' => false]);
        $this->data = is_array($data) ? $data : [];

        if (mt_rand() / mt_getrandmax() < $this->gcProbability) {
            $this->clean();
        }
    }

    /**
     * Opens the session file named by the cookie, if the id is valid and the file exists.
     *
     * @param mixed $id
     * @return resource|null
     */
    private function openExisting(mixed $id): mixed
    {
        if (! is_string($id) || preg_match('#^\w{10}\z#i', $id) !== 1) {
            return null;
        }

        $path = $this->sessionFilePath($id);
        if (! is_file($path)) {
            return null;
        }

        $file = fopen($path, 'r+b');

        return $file === false ? null : $file;
    }


    #[Override]
    public function &getData(): array
    {
        return $this->data;
    }


    public function clean(): void
    {
        $old = strtotime('-1 week');
        foreach (glob($this->dir . '/' . self::FILE_PREFIX . '*') as $file) {
            if (filemtime($file) < $old) {
                unlink($file);
            }
        }
    }

    public function __destruct()
    {
        if (! is_resource($this->file)) {
            return;
        }

        ftruncate($this->file, 0);
        fseek($this->file, 0);
        fwrite($this->file, serialize($this->data));
        flock($this->file, LOCK_UN);
        fclose($this->file);
        $this->file = null;
    }
}
