<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\Output\Writer;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
require_once __DIR__ . '/../Model/Output/Writer.php';

$size = (int)($argv[1] ?? 100000);
if ($size < 1 || $size > 1000000) {
    throw new InvalidArgumentException('Choose 1 to 1,000,000 rows.');
}
$columns = ['number', 'sku', 'units', 'amount', 'currency', 'market', 'name', 'note'];
$fixture = static function () use ($size): Generator {
    for ($i = 1; $i <= $size; ++$i) {
        yield [sprintf('%010d', $i), 'SKU-' . ($i % 1000), (string)(1 + $i % 5), '12.50',
            'EUR', 'Paris', 'Café item', 'Shelf & bin ' . ($i % 20)];
    }
};
$profile = ['columns' => array_map(static fn ($v) => ['label' => $v], $columns),
    'delimiter' => ',', 'header' => true, 'safe_csv' => true];
$writer = new Writer();
echo "format,rows,seconds,rows_per_second,bytes,php_peak_bytes\n";
foreach (['csv', 'jsonl', 'xml', 'xlsx', 'ods'] as $format) {
    $file = sys_get_temp_dir() . '/' . bin2hex(random_bytes(16)) . '.' . $format;
    memory_reset_peak_usage();
    $start = hrtime(true);
    try {
        $count = $writer->write($file, $profile + ['format' => $format], $fixture());
        $seconds = (hrtime(true) - $start) / 1e9;
        if ($count !== $size || !filesize($file)) {
            throw new RuntimeException('Unexpected file or row count.');
        }
        printf("%s,%d,%.3f,%d,%d,%d\n", $format, $count, $seconds, $count / $seconds, filesize($file), memory_get_peak_usage(true));
    } finally {
        if (is_file($file)) {
            unlink($file);
        }
    }
}
