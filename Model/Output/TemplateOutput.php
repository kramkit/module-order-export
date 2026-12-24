<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Output;

use Magento\Framework\Exception\LocalizedException;

final class TemplateOutput
{
    public const FORMATS = ['twig', 'xslt'];
    public const EXTENSIONS = ['txt', 'csv', 'tsv', 'json', 'jsonl', 'xml'];
    public const MAX_ROWS = 5000;
    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** A probe has the actual field names but no order, customer or deployment data. */
    public static function check(array $profile): void
    {
        [$packet] = self::packet($profile, [self::probeRow($profile)], true);
        $child = new EncoderProcess($profile['format']);
        $buffer = fopen('php://memory', 'w+b');
        try {
            $child->send($packet);
            $child->copyTo($buffer);
        } finally {
            $child->close();
            fclose($buffer);
        }
    }

    private static function probeRow(array $config): array
    {
        $row = array_fill(0, count($config['columns']), '1');
        if (isset($config['lines'])) {
            $row[] = [self::probeRow($config['lines'])];
        }
        return $row;
    }

    private static function shape(array $config): array
    {
        $lines = $config['lines'] ?? null;
        return [
            'labels' => array_column($config['columns'], 'label'),
            'key' => $lines['key'] ?? null,
            'line' => $lines !== null ? self::shape($lines) : null,
        ];
    }

    private static function record(array $shape, array $values, int &$cells): array
    {
        ['labels' => $labels, 'key' => $key, 'line' => $line] = $shape;
        $cells += count($labels);
        if ($cells > 100000) {
            throw new LocalizedException(__('Set smaller file parts. A template accepts 5,000 parents and 100,000 mapped values per part.'));
        }
        if (!array_is_list($values) || count($values) !== count($labels) + ($line !== null ? 1 : 0)) {
            throw new \UnexpectedValueException('Row does not match columns.');
        }
        $nested = $line !== null ? array_pop($values) : [];
        if (!is_array($nested) || !array_is_list($nested)) {
            throw new \UnexpectedValueException('Invalid line rows.');
        }
        $record = array_combine($labels, $values);
        if ($line !== null) {
            $record[$key] = [];
            foreach ($nested as $row) {
                $record[$key][] = self::record($line, $row, $cells);
            }
        }
        return $record;
    }

    /** Serialize incrementally so an oversized input is rejected before the full document is built. */
    private static function packet(array $profile, iterable $rows, bool $probe = false): array
    {
        $shape = self::shape($profile);
        $count = $cells = 0;
        $input = '[';
        foreach ($rows as $values) {
            if (++$count > self::MAX_ROWS) {
                throw new LocalizedException(__('Set smaller file parts. A template accepts 5,000 parents and 100,000 mapped values per part.'));
            }
            $record = self::record($shape, $values, $cells);
            $input .= ($count > 1 ? ',' : '') . json_encode($record, self::JSON);
            if (strlen($input) + 1 > 8388608) {
                throw new LocalizedException(__('Template input exceeds 8 MiB. Reduce the number of records per file or map fewer fields.'));
            }
        }
        $packet = '{"template":' . json_encode($profile['document_template'], self::JSON)
            . ',"probe":' . ($probe ? 'true' : 'false') . ',"records":' . $input . ']}';
        return [$packet, $count];
    }

    public static function submit(EncoderPool $pool, string $path, array $profile, iterable $rows): int
    {
        [$packet, $count] = self::packet($profile, $rows);
        $pool->submit($packet, static function (EncoderProcess $child) use ($path) {
            $stream = fopen($path, 'xb');
            if (!$stream) {
                throw new \RuntimeException('Cannot create a template file.');
            }
            try {
                $child->copyTo($stream);
                if (!fflush($stream)) {
                    throw new \RuntimeException('Could not flush the template output.');
                }
            } catch (\Throwable $e) {
                fclose($stream);
                unlink($path);
                throw $e;
            }
            fclose($stream);
        });
        return $count;
    }

    public static function write(string $path, array $profile, iterable $rows): int
    {
        $pool = new EncoderPool($profile['format'], 1);
        try {
            $count = self::submit($pool, $path, $profile, $rows);
            $pool->finish();
            return $count;
        } finally {
            $pool->close();
        }
    }
}
