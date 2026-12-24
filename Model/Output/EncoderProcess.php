<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Output;

use Magento\Framework\Exception\LocalizedException;
use Twig\Environment;

/** One child owns one outstanding frame. Only mapped records and output settings cross the pipes. */
final class EncoderProcess
{
    private const LIMIT = 15;
    private const MAX_PACKET = 16777216;
    private $process;
    private array $pipes = [];
    private int $deadline;

    public static function capabilities(): array
    {
        $available = PHP_OS_FAMILY !== 'Windows' && is_executable(self::binary());
        foreach (['proc_open', 'proc_terminate', 'proc_close', 'stream_select', 'stream_set_blocking'] as $name) {
            $available = $available && function_exists($name);
        }
        return [
            'workers' => $available ? 4 : 1,
            'twig' => $available && class_exists(Environment::class)
                && DocumentTemplate::supportsTwig(Environment::VERSION_ID),
            'xslt' => $available && extension_loaded('xsl') && extension_loaded('dom')
        ];
    }

    private static function binary(): string
    {
        return PHP_SAPI === 'cli' ? PHP_BINARY : PHP_BINDIR . '/php';
    }

    public function __construct(private string $kind)
    {
        $capabilities = self::capabilities();
        if (!($kind === 'fragment' ? $capabilities['workers'] > 1 : ($capabilities[$kind] ?? false))) {
            throw new LocalizedException(__('The requested export engine is unavailable. Check PHP CLI and installed dependencies.'));
        }
        $entry = dirname(__DIR__, 2) . '/bin/encode.php';
        $twig = $kind === 'twig' ? dirname((new \ReflectionClass(Environment::class))->getFileName()) : '';
        $paths = [__DIR__, dirname($entry)];
        if ($twig !== '') {
            $paths[] = $twig;
        }
        $command = [
            self::binary(), '-d', 'memory_limit=192M', '-d', 'display_errors=0', '-d', 'log_errors=0',
            '-d', 'allow_url_fopen=0', '-d', 'auto_prepend_file=', '-d', 'auto_append_file=',
            '-d', 'opcache.enable_cli=0', '-d', 'open_basedir=' . implode(PATH_SEPARATOR, $paths),
            '-d', 'disable_functions=exec,system,passthru,shell_exec,proc_open,popen,pcntl_exec,pcntl_fork',
            $entry, $kind, $twig
        ];
        $pipes = [];
        $this->process = proc_open($command, [
            0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']
        ], $pipes, __DIR__, [], ['bypass_shell' => true]);
        $this->pipes = $pipes;
        if (!is_resource($this->process) || !stream_set_blocking($pipes[0], false) || !stream_set_blocking($pipes[1], false)) {
            $this->close();
            throw new LocalizedException(__('Cannot start the export worker. Check PHP CLI permissions.'));
        }
        stream_set_chunk_size($pipes[0], 65536);
        stream_set_chunk_size($pipes[1], 65536);
        stream_set_read_buffer($pipes[1], 0);
    }

    public function send(string $packet): void
    {
        $length = strlen($packet);
        if ($length > self::MAX_PACKET) {
            throw new LocalizedException(__('A worker input is too large. Reduce the mapped fields or use one writer.'));
        }
        $this->deadline = hrtime(true) + self::LIMIT * 1000000000;
        $frame = pack('N', $length) . $packet;
        for ($offset = 0; $offset < $length + 4;) {
            $this->wait(true);
            $n = fwrite($this->pipes[0], substr($frame, $offset, 65536));
            if (!$n) {
                $this->failed();
            }
            $offset += $n;
        }
    }

    public function copyTo($destination): int
    {
        $header = '';
        while (strlen($header) < 4) {
            $header .= $this->read(4 - strlen($header));
        }
        $size = unpack('Nbytes', $header)['bytes'];
        if ($size === 0x70000001) {
            throw new LocalizedException(__('The template returned an empty document. Review its conditions and output fields.'));
        }
        if ($size === 0x70000002) {
            throw new LocalizedException(__('Template output exceeds 16 MiB. Choose smaller parts.'));
        }
        if ($size > 0x60000000 && $size <= 0x60010000) {
            throw new LocalizedException(__(
                '%1 error near line %2. Check syntax, allowed operations and mapped headings.',
                strtoupper($this->kind),
                $size - 0x60000000
            ));
        }
        if (!$size || $size > ($this->kind === 'fragment' ? 67108864 : 16777216)) {
            $this->failed();
        }
        for ($left = $size; $left > 0;) {
            $bytes = $this->read(min(65536, $left));
            if (fwrite($destination, $bytes) !== strlen($bytes)) {
                throw new \RuntimeException('Cannot write the complete export block.');
            }
            $left -= strlen($bytes);
        }
        return $size;
    }

    private function read(int $length): string
    {
        $this->wait(false);
        $chunk = fread($this->pipes[1], $length);
        if ($chunk === false || $chunk === '') {
            $this->failed();
        }
        return $chunk;
    }

    private function wait(bool $sending): void
    {
        $read = $sending ? [] : [$this->pipes[1]];
        $write = $sending ? [$this->pipes[0]] : [];
        $except = [];
        $us = max(0, intdiv($this->deadline - hrtime(true), 1000));
        if (!stream_select($read, $write, $except, intdiv($us, 1000000), $us % 1000000)) {
            throw new LocalizedException(__('The export worker timed out. Use smaller parts or simplify the template.'));
        }
    }

    private function failed(): never
    {
        if ($this->kind === 'fragment') {
            throw new LocalizedException(__('An export block could not be encoded. Check field values and file limits.'));
        }
        throw new LocalizedException(__('The %1 document could not be rendered. Check syntax, allowed operations, mapped headings and part limits.', strtoupper($this->kind)));
    }

    public function close(): void
    {
        if (is_resource($this->process)) {
            foreach ($this->pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_terminate($this->process, 9);
            proc_close($this->process);
        }
        $this->pipes = [];
    }

    public function __destruct()
    {
        $this->close();
    }
}
