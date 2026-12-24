<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Output;

/** Converts a private, freshly written UTF-8 export without loading it into memory. */
final class Encoding
{
    public const OPTIONS = [
        'utf-8' => 'UTF-8',
        'utf-16le' => 'UTF-16 little endian',
        'windows-1252' => 'Windows-1252',
        'windows-1250' => 'Windows-1250',
        'windows-1251' => 'Windows-1251',
        'iso-8859-1' => 'ISO-8859-1',
        'iso-8859-15' => 'ISO-8859-15',
        'shift_jis' => 'Shift JIS',
    ];

    public static function convert(string $path, string $encoding, bool $bom): void
    {
        if (!isset(self::OPTIONS[$encoding]) || ($bom && !in_array($encoding, ['utf-8', 'utf-16le'], true))) {
            throw new \InvalidArgumentException('Unsupported encoding or byte order mark.');
        }
        if (!function_exists('iconv')) {
            throw new \RuntimeException('The iconv extension is required.');
        }
        $input = @fopen($path, 'rb');
        if ($input === false) {
            throw new \RuntimeException('Unable to open export for encoding.');
        }
        $temporary = false;
        $output = false;
        try {
            $temporary = @tempnam(dirname($path), '.encoding-');
            if ($temporary === false || realpath(dirname($temporary)) !== realpath(dirname($path))) {
                throw new \RuntimeException('Unable to create temporary export.');
            }
            $output = @fopen($temporary, 'wb');
            if ($output === false) {
                throw new \RuntimeException('Unable to open temporary export.');
            }
            if ($bom) {
                self::write($output, $encoding === 'utf-8' ? "\xEF\xBB\xBF" : "\xFF\xFE");
            }
            $pending = '';
            while (!feof($input)) {
                $data = fread($input, 65536);
                if ($data === false || ($data === '' && !feof($input))) {
                    throw new \RuntimeException('Unable to read export.');
                }
                $data = $pending . $data;
                $pending = '';
                if (!feof($input) && $data !== '') {
                    $i = strlen($data) - 1;
                    while ($i >= 0 && (ord($data[$i]) & 0xC0) === 0x80) {
                        --$i;
                    }
                    if ($i >= 0) {
                        $lead = ord($data[$i]);
                        $length = $lead < 0x80 ? 1 : ($lead >= 0xC2 && $lead <= 0xDF ? 2 : ($lead >= 0xE0 && $lead <= 0xEF ? 3 : ($lead >= 0xF0 && $lead <= 0xF4 ? 4 : 1)));
                        if (strlen($data) - $i < $length) {
                            $pending = substr($data, $i);
                            $data = substr($data, 0, $i);
                        }
                    }
                }
                if ($data !== '') {
                    $converted = @iconv('UTF-8', $encoding, $data);
                    if ($converted === false || @iconv($encoding, 'UTF-8', $converted) !== $data) {
                        throw new \RuntimeException('Export contains invalid or unrepresentable characters.');
                    }
                    self::write($output, $converted);
                }
            }
            if ($pending !== '') {
                throw new \RuntimeException('Export contains invalid or unrepresentable characters.');
            }
            if (!fflush($output)) {
                throw new \RuntimeException('Unable to flush encoded export.');
            }
            if (!fclose($output)) {
                $output = false;
                throw new \RuntimeException('Unable to close encoded export.');
            }
            $output = false;
            fclose($input);
            $input = false;
            if (!@rename($temporary, $path)) {
                throw new \RuntimeException('Unable to replace export.');
            }
            $temporary = false;
        } finally {
            if (is_resource($output)) {
                fclose($output);
            }
            if (is_resource($input)) {
                fclose($input);
            }
            if ($temporary !== false && is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private static function write($stream, string $data): void
    {
        $offset = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $written = fwrite($stream, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new \RuntimeException('Unable to write encoded export.');
            }
            $offset += $written;
        }
    }
}
