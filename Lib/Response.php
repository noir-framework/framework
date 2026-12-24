<?php

/**
 * @noinspection UnknownInspectionInspection
 * @noinspection PhpUndefinedClassInspection
 * @noinspection PhpUndefinedNamespaceInspection
 * @noinspection PhpUnused
 */

declare(strict_types=1);

namespace Noirapi\Lib;

use Exception;
use JsonException;
use LaLit\Array2XML;
use Noirapi\Config;
use Noirapi\Helpers\RestMessage;
use RuntimeException;
use SimpleXMLElement;
use stdClass;

use function gettype;
use function is_array;
use function is_callable;
use function is_float;
use function is_int;
use function is_object;
use function is_resource;
use function is_string;

/**
 * @psalm-api
 * @SuppressWarnings("PHPMD.TooManyFields") this is a plain value object
 * representing the full outgoing HTTP response; each field is a distinct,
 * independently-needed piece of response state (status, headers, body, etc.).
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity") coordinates serialization
 * across every supported content type (HTML/JSON/XML/CSV) - complexity is
 * inherent to that responsibility, not a design smell.
 */
class Response
{
    /** @noinspection PhpGetterAndSetterCanBeReplacedWithPropertyHooksInspection */
    private int $status = 200;
    private int $csv_maxmem = 1024 * 1024; //1 MB
    private string|array|object $body = '';
    private string $contentType = self::TYPE_HTML;
    private string $xml_root = '<root/>';
    private array $headers = [];
    /** @noinspection PhpGetterAndSetterCanBeReplacedWithPropertyHooksInspection */
    private array $cookies = [];
    private array $headerCallback = [];
    private bool $csv_header = true;
    private bool $csv_formulas = true;
    private ?string $bodyFile = null;

    public const string TYPE_JSON = 'application/json';
    public const string TYPE_XML = 'text/xml';
    public const string TYPE_TEXT = 'text/plain';
    public const string TYPE_HTML = 'text/html; charset=utf-8';
    public const string TYPE_PDF = 'application/pdf';
    public const string TYPE_CSV = 'text/csv';
    public const string TYPE_CSS = 'text/css';
    public const string TYPE_JS = 'text/javascript';
    public const string TYPE_RAW = 'application/octet-stream';
    public const string TYPE_ZIP = 'application/zip';

    /** @psalm-suppress PossiblyUnusedProperty */
    public ?string $initiator_class = null;
    /** @psalm-suppress PossiblyUnusedProperty */
    public ?string $initiator_method = null;
    public ?int $initiator_line = null;
    public string $csv_separator = ",";
    public string $csv_enclosure = "\"";
    /** none, as spreadsheets read CSV: with a backslash here, a value with one before a quote would end its cell early */
    public string $csv_escape = '';
    /** @psalm-suppress PossiblyUnusedProperty */
    public string $csv_eol = "\n";
    public string $csv_utf8_bom = "\xEF\xBB\xBF";

    /**
     * @param mixed $body
     *
     * @return $this
     *
     * @psalm-external-mutation-free
     */
    public function setBody(mixed $body): self
    {
        if ($body === null) {
            $body = '';
        } elseif (is_float($body) || is_int($body)) {
            $body = (string)$body;
        } elseif ($body === true) {
            $body = 'true';
        } elseif ($body === false) {
            $body = 'false';
        } elseif (is_resource($body)) {
            throw new RuntimeException('Invalid body type: resource');
        } elseif (is_object($body) && is_callable($body)) {
            throw new RuntimeException('Invalid body type: callable');
        }

        $this->body = $body;

        return $this;
    }


    /**
     * @param mixed $body
     * @return $this
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function appendBody(mixed $body): self
    {
        if (gettype($body) !== gettype($this->body)) {
            throw new RuntimeException('Invalid body type: ' . gettype($body) . ' for response->body type: ' . gettype($this->body)); //phpcs:ignore
        }

        if (is_array($this->body)) {
            $this->body = array_merge($this->body, $body);

            return $this;
        }

        if (is_object($this->body)) {
            $this->body = $this->objectMerge($this->body, $body);

            return $this;
        }

        $this->body .= $body;

        return $this;
    }

    /**
     * If $body stringifies or JSON-serializes itself directly, returns that
     * string. Otherwise normalizes $this->body to an array (mutating it) and
     * returns null so getBody() continues with array-based serialization.
     *
     * @param object $body
     * @return string|null
     */
    private function objectBodyToString(object $body): ?string
    {
        if (method_exists($body, '__toString')) {
            return $body->__toString();
        }

        if (method_exists($body, 'toJson')) {
            return $body->toJson();
        }

        $this->body = method_exists($body, 'toArray') ? $body->toArray() : $this->object2array($body);

        return null;
    }

    /**
     * @return string
     * @throws Exception
     * @noinspection PhpUndefinedClassInspection
     */
    private function xmlBody(): string
    {
        $xml = class_exists(Array2XML::class)
            ? Array2XML::createXML($this->xml_root, $this->body)->saveXML()
            : $this->array2xml($this->body)->asXML();

        return is_string($xml) ? $xml : throw new RuntimeException('Unable to build the XML body');
    }

    /**
     * @return string
     * @throws JsonException
     * @throws RuntimeException
     * @throws Exception
     * @noinspection PhpUndefinedClassInspection
     */
    public function getBody(): string
    {
        if (is_string($this->body)) {
            return $this->body;
        }

        if (is_object($this->body)) {
            $asString = $this->objectBodyToString($this->body);
            if ($asString !== null) {
                return $asString;
            }
        }

        if ($this->contentType === self::TYPE_HTML && is_array($this->body)) {
            return implode(PHP_EOL, $this->body);
        }

        if ($this->contentType === self::TYPE_JSON) {
            return json_encode($this->body, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        }

        if ($this->contentType === self::TYPE_XML) {
            return $this->xmlBody();
        }

        if ($this->contentType === self::TYPE_CSV) {
            return $this->toCsv($this->body);
        }

        throw new RuntimeException('Invalid body type: ' . gettype($this->body) . ' for content type: ' . $this->contentType); //phpcs:ignore
    }

    /**
     * @return string|array|object
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function getRawBody(): string|array|object
    {
        return $this->body;
    }

    /**
     * @return RestMessage
     *
     * @psalm-suppress PossiblyUnusedMethod
     *
     * @psalm-mutation-free
     */
    public function getRestMessage(): RestMessage
    {
        if ($this->body instanceof RestMessage) {
            return $this->body;
        }

        throw new RuntimeException('Response body is not a RestMessage');
    }

    /**
     * @param int $status
     *
     * @return $this
     *
     * @psalm-external-mutation-free
     */
    public function withStatus(int $status): self
    {
        $this->status = $status;

        return $this;
    }

    /**
     * @return int
     */
    public function getStatus(): int
    {
        return $this->status;
    }

    /**
     * @param string $contentType
     *
     * @return $this
     *
     * @psalm-external-mutation-free
     */
    public function setContentType(string $contentType): self
    {
        $this->contentType = $contentType;
        $this->addHeader('Content-Type', $contentType);

        return $this;
    }

    /**
     * @return string
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function getContentType(): string
    {
        return $this->contentType;
    }

    /**
     * @param string $location
     *
     * @return $this
     *
     * @psalm-external-mutation-free
     */
    public function withLocation(string $location): self
    {
        $this->headers['Location'] = $location;

        return $this;
    }

    /**
     * @return string|null
     *
     * @psalm-suppress PossiblyUnusedMethod
     *
     * @psalm-mutation-free
     */
    public function getLocation(): ?string
    {
        return $this->headers['Location'] ?? null;
    }

    /**
     * @param string $key
     * @param string $value
     *
     * @return $this
     *
     * @psalm-suppress PossiblyUnusedMethod
     *
     * @psalm-external-mutation-free
     */
    public function addHeader(string $key, string $value): self
    {
        $this->headers[$key] = $value;

        return $this;
    }

    /**
     * @param string $key
     *
     * @return $this
     *
     * @psalm-suppress PossiblyUnusedMethod
     *
     * @psalm-external-mutation-free
     */
    public function removeHeader(string $key): self
    {
        unset($this->headers[$key]);

        return $this;
    }

    /**
     * @return array
     */
    public function getHeaders(): array
    {
        $headers = array_merge([], $this->headers);
        // a REST envelope is JSON, and as text/html a browser would run what a value in it says
        if ($this->body instanceof RestMessage && ! isset($headers['Content-Type'])) {
            $headers['Content-Type'] = self::TYPE_JSON;
        }

        foreach ($this->headerCallback as $callback) {
            $res = $callback($this);
            if (is_array($res)) {
                /** @noinspection SlowArrayOperationsInLoopInspection */
                $headers = array_merge($headers, $res);
            }
        }

        return $headers;
    }

    /**
     * Sends a file from disk as the body, streamed by the server entry point (kernel.php:
     * readfile(); swoole.php: sendfile()) instead of being loaded into memory. Use for large
     * files; the Content-Type stays whatever setContentType() set. With config `send_file`
     * the web server (nginx X-Accel-Redirect, X-Sendfile) or the desktop shell sends it
     * instead (Lib/SendFile.php).
     *
     * @return $this
     */
    public function sendFile(string $path): self
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('File not readable: ' . $path);
        }

        $this->bodyFile = $path;
        $size = filesize($path);
        if ($size !== false) {
            $this->addHeader('Content-Length', (string) $size);
        }

        return $this;
    }

    /**
     * The file set with sendFile(), or null for a normal body.
     *
     * @psalm-mutation-free
     */
    public function getBodyFile(): ?string
    {
        return $this->bodyFile;
    }

    /**
     * Forgets the sendFile() file, when the answer became another one (an error).
     *
     * @psalm-external-mutation-free
     */
    public function withoutFile(): self
    {
        if ($this->bodyFile !== null) {
            $this->bodyFile = null;
            unset($this->headers['Content-Length'], $this->headers['Content-Disposition']);
        }

        return $this;
    }

    /**
     * The header that hands the sendFile() file to the server in front of PHP (config `send_file`), or null when PHP
     * streams it (no file, no config, or a file outside `send_file.root`).
     *
     * @psalm-impure
     */
    public function getSendFileHeader(): ?string
    {
        return $this->bodyFile === null ? null : SendFile::header($this->bodyFile, Config::get('send_file'));
    }

    /**
     * @param string $filename
     *
     * @return $this
     *
     * @psalm-suppress PossiblyUnusedMethod
     *
     * @psalm-external-mutation-free
     */
    public function downloadFile(string $filename): self
    {
        $this->addHeader('Content-Disposition', self::contentDisposition('attachment', $filename));

        return $this;
    }

    /**
     * @param string $filename
     *
     * @return $this
     *
     * @psalm-suppress PossiblyUnusedMethod
     *
     * @psalm-external-mutation-free
     */
    public function inlineFile(string $filename): self
    {
        $this->addHeader('Content-Disposition', self::contentDisposition('inline', $filename));
        $this->addHeader('Content-Transfer-Encoding', 'binary');

        return $this;
    }


    /**
     * @param string $key
     * @param string $value
     * @param int $expire
     *
     * @return $this
     * $expire is the max date in the future supported by php
     *
     * @psalm-external-mutation-free
     */
    public function addCookie(string $key, string $value, int $expire = 2147483647): self
    {
        $this->cookies[$key] = [
            'key'      => $key,
            'value'    => $value,
            'expire'   => $expire,
            'secure'   => true,
            'httponly' => true,
            'samesite' => 'strict',
        ];

        return $this;
    }

    /**
     * @param string $key
     *
     * @return $this
     *
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function clearCookie(string $key): self
    {
        $this->addCookie($key, '', 0);

        return $this;
    }

    /**
     * @return array
     */
    public function getCookies(): array
    {
        return $this->cookies;
    }

    /**
     * @param callable $callback
     *
     * @return $this
     *
     * @psalm-suppress PossiblyUnusedMethod
     *
     * @psalm-external-mutation-free
     */
    public function addHeaderCallback(callable $callback): self
    {
        $this->headerCallback[] = $callback;

        return $this;
    }

    /**
     * @param string $root
     *
     * @return $this
     *
     * @psalm-suppress PossiblyUnusedMethod
     *
     * @psalm-external-mutation-free
     */
    public function setXmlRoot(string $root): self
    {
        $this->xml_root = $root;

        return $this;
    }

    /**
     * @return $this
     *
     * @psalm-suppress PossiblyUnusedMethod
     *
     * @psalm-external-mutation-free
     */
    public function disableCsvHeader(): self
    {
        $this->csv_header = false;

        return $this;
    }

    /**
     * Puts a `'` before each text a spreadsheet would run as a formula (it starts with = + - @, and is no number).
     * For files people open in one; a program that reads the CSV sees the `'` too.
     *
     * @return $this
     *
     * @psalm-external-mutation-free
     */
    public function withoutCsvFormulas(): self
    {
        $this->csv_formulas = false;

        return $this;
    }

    /**
     * A row's values as toCsv() writes them.
     *
     * @return array<array-key, mixed>
     *
     * @psalm-mutation-free
     */
    private function csvRow(array|object $row): array
    {
        if ($this->csv_formulas) {
            return (array) $row;
        }

        return array_map(
            static fn (mixed $value): mixed => is_string($value) && ! is_numeric($value)
                && preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'" . $value : $value,
            (array) $row,
        );
    }

    /**
     * @param object $class1
     * @param object $class2
     * @return stdClass
     */
    private function objectMerge(object $class1, object $class2): stdClass
    {
        $object = new stdClass();

        foreach ([$class1, $class2] as $source) {
            foreach ($source as $key => $value) {
                $object->$key = is_object($value) && isset($object->$key) && is_object($object->$key)
                    ? $this->objectMerge($object->$key, $value)
                    : $value;
            }
        }

        return $object;
    }

    /**
     * @param array|object $data
     * @return string
     */
    private function toCsv(array|object $data): string
    {
        $csv = $this->csv_utf8_bom;
        $written = 0;

        $buffer = fopen('php://temp', 'rwb');
        if ($buffer === false) {
            throw new RuntimeException('Unable to open php://temp for CSV generation');
        }

        $first = current((array)$data);
        if ($this->csv_header && $first !== false) {
            fputcsv($buffer, array_keys((array)$first), $this->csv_separator, $this->csv_enclosure, $this->csv_escape); //phpcs:ignore
        }

        foreach ($data as $key => $row) {
            $bytes = fputcsv($buffer, $this->csvRow((array) $row), $this->csv_separator, $this->csv_enclosure, $this->csv_escape);
            if ($bytes === false) {
                $error = error_get_last();

                throw new RuntimeException('fputcsv failed on key: ' . $key . ' with error: ' . ($error === null ? 'unknown' : $error['message'])); //phpcs:ignore
            }
            $written += $bytes;
            if ($written > $this->csv_maxmem) {
                rewind($buffer);
                $csv .= stream_get_contents($buffer);
                $written = 0;
                ftruncate($buffer, 0);
                // Important to avoid memory leaks
                rewind($buffer);
            }
        }

        rewind($buffer);

        $csv .= stream_get_contents($buffer);

        fclose($buffer);

        return $csv;
    }

    /**
     * A list becomes one element per entry, named by its key (`item` when it has none).
     *
     * @param array $array
     * @param SimpleXMLElement|null $xml
     * @return SimpleXMLElement
     * @throws Exception
     */
    private function array2xml(array $array, ?SimpleXMLElement $xml = null): SimpleXMLElement
    {
        $xml ?? ($xml = new SimpleXMLElement($this->xml_root));

        foreach ($array as $k => $v) {
            $name = is_int($k) ? 'item' : $k;
            foreach (is_array($v) && $v !== [] && array_is_list($v) ? $v : [$v] as $value) {
                is_array($value)
                    ? $this->array2xml($value, $xml->addChild($name))
                    : $xml->addChild($name, self::xmlText($value));
            }
        }

        return $xml;
    }

    /**
     * A value as the text of an element: addChild() reads entities, so `&` must be one.
     *
     * @psalm-pure
     */
    private static function xmlText(mixed $value): string
    {
        $text = is_bool($value) ? var_export($value, true) : (string) $value;

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Objects and arrays to nested arrays; scalars and null are returned as they are.
     * @param mixed $object
     * @return mixed
     */
    private function object2array(mixed $object): mixed
    {

        return (is_scalar($object) || is_null($object))
            ? $object
            : array_map([$this, 'object2array'], (array)$object);
    }

    /**
     * RFC 6266: an ASCII fallback in filename="..." (quotes, backslashes and control characters
     * replaced) plus the exact name, UTF-8 and percent-encoded, in filename*.
     *
     * @psalm-pure
     */
    private static function contentDisposition(string $type, string $filename): string
    {
        $fallback = (string) preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $filename);

        return $type . '; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename);
    }
}
