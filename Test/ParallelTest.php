<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\Output\EncoderPool;
use KramKit\OrderExport\Model\Output\EncoderProcess;
use KramKit\OrderExport\Model\Output\Writer;
use Magento\Framework\Exception\LocalizedException;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
if (!isset($argv[1]) || !is_file($argv[1] . '/app/bootstrap.php')) {
    throw new RuntimeException('Run with a Magento root and an optional row count.');
}
chdir($argv[1]);
require 'app/bootstrap.php';
$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$size = (int)($argv[2] ?? 18000);
$check($size > 16384 && $size <= 1000000, 'Choose 16,385 to 1,000,000 rows.');
$writer = new Writer();
$fixture = static function (bool $nested) use ($size): Generator {
    for ($i = 1; $i <= $size; ++$i) {
        $row = [sprintf('%010d', $i), 'SKU-' . ($i % 1000), (string)(1 + $i % 5), '12.50',
            'EUR', 'Paris', 'Café item', $i % 100 === 0 ? '=A1' : 'Shelf & bin ' . ($i % 20)];
        if ($nested) {
            $row[] = $i % 3 ? [['雪', '001'], ["' <&", (string)$i]] : [];
        }
        yield $row;
    }
};
$columns = ['number', 'sku', 'units', 'amount', 'currency', 'market', 'name', 'note'];
$profile = ['columns' => array_map(static fn ($v) => ['label' => $v, 'width' => 24, 'align' => 'right'], $columns),
    'delimiter' => ';', 'header' => true, 'bom' => true, 'safe_csv' => true, 'xml_root' => 'Store', 'xml_row' => 'Order'];
$directory = sys_get_temp_dir() . '/' . bin2hex(random_bytes(16));
mkdir($directory, 0700);
try {
    // Both child processes must remain live with unconsumed output before the coordinator drains them.
    $pool = new EncoderPool('fragment', 2);
    $pids = [];
    $stream = fopen('php://memory', 'w+b');
    try {
        foreach (['01', '02'] as $value) {
            $packet = ['profile' => ['format' => 'jsonl', 'columns' => [['label' => 'n']]], 'offset' => 0, 'rows' => [[$value]]];
            $pool->submit(json_encode($packet, JSON_THROW_ON_ERROR), static fn ($child) => $child->copyTo($stream));
        }
        $pending = (new ReflectionProperty($pool, 'pending'))->getValue($pool);
        foreach ($pending as [$child]) {
            $resource = (new ReflectionProperty($child, 'process'))->getValue($child);
            $status = proc_get_status($resource);
            $check($status['running'], 'Worker exited before processing its frame.');
            $pids[] = $status['pid'];
        }
        $check(count(array_unique($pids)) === 2, 'Expected two distinct worker processes.');
        $pool->finish();
        rewind($stream);
        $check(stream_get_contents($stream) === "{\"n\":\"01\"}\n{\"n\":\"02\"}\n", 'Out-of-order completion.');
    } finally {
        $pool->close();
        fclose($stream);
    }
    foreach ($pending as [$child]) {
        $check(!is_resource((new ReflectionProperty($child, 'process'))->getValue($child)), 'Worker not closed.');
    }
    echo "format,rows,workers,seconds,parent_peak_bytes,content_bytes\n";
    $formats = ['csv', 'tsv', 'txt', 'fixed', 'json', 'jsonl', 'xml', 'excelxml', 'xlsx', 'ods'];
    foreach ($formats as $format) {
        if ($format === 'excelxml' && $size > 65535) {
            continue;
        }
        $p = $profile + ['format' => $format];
        $nested = in_array($format, ['json', 'jsonl', 'xml'], true);
        if ($nested) {
            $p['lines'] = ['key' => 'items', 'row' => 'part', 'columns' => [['label' => 'SKU'], ['label' => 'Qty']]];
        }
        $baseline = null;
        foreach ([1, 3] as $workers) {
            $path = $directory . '/' . $format . '-' . $workers;
            memory_reset_peak_usage();
            $start = hrtime(true);
            $count = $writer->write($path, $p + ['workers' => $workers], $fixture($nested));
            $elapsed = (hrtime(true) - $start) / 1e9;
            $peak = memory_get_peak_usage(true);
            $check($count === $size, 'Rows missing from ' . $format);
            $entry = ['xlsx' => 'xl/worksheets/sheet1.xml', 'ods' => 'content.xml'][$format] ?? null;
            $file = $entry ? 'zip://' . $path . '#' . $entry : $path;
            $hash = hash_file('sha256', $file);
            $check((bool)$hash && (!$baseline || hash_equals($baseline, $hash)), 'Output differs for ' . $format);
            $baseline = $hash;
            printf("%s,%d,%d,%.3f,%d,%d\n", $format, $size, $workers, $elapsed, $peak, filesize($path));
            unlink($path);
        }
    }

    // An idle child has not received a frame. Expiring its deadline must fail without a blocking read.
    $idle = new EncoderProcess('fragment');
    $sink = fopen('php://memory', 'w+b');
    try {
        (new ReflectionProperty($idle, 'deadline'))->setValue($idle, hrtime(true) - 1);
        $idle->copyTo($sink);
        throw new RuntimeException('An expired worker deadline was ignored.');
    } catch (LocalizedException $error) {
        $check(str_contains($error->getMessage(), 'timed out'), 'Unexpected worker timeout diagnostic.');
    } finally {
        $idle->close();
        fclose($sink);
    }
    $failedPath = $directory . '/failed';
    try {
        $badRows = (static function (): Generator {
            for ($n = 0; $n < 17000; $n++) {
                yield array_fill(0, 8, $n === 12001 ? str_repeat('X', 30) : 'OK');
            }
        })();
        $writer->write($failedPath, $profile + ['format' => 'fixed', 'workers' => 3], $badRows);
        throw new LogicException('Expected an invalid fixed-width block to abort the file.');
    } catch (LocalizedException) {
        $check(!file_exists($failedPath), 'Worker failure published a partial file.');
    }
    $check(count(scandir($directory)) === 2, 'Unexpected temporary files.');
    echo "Worker overlap, ordering, output equality, failure cleanup and shutdown verified.\n";
} finally {
    foreach (new FilesystemIterator($directory) as $file) {
        unlink($file->getPathname());
    }
    rmdir($directory);
}
