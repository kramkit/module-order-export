<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\{Archive, Profile, Queue, Storage, Worker};
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
if (
    ($argv[2] ?? '') !== '--isolated-test' || !isset($argv[1]) || !is_file($argv[1] . '/app/bootstrap.php')
    || (isset($argv[3]) && (!ctype_digit($argv[3]) || (int)$argv[3] < 1 || (int)$argv[3] > 1000000))
) {
    fwrite(STDERR, "Usage: php RunBenchmark.php MAGENTO_ROOT --isolated-test [count, default 12000]\n");
    exit(2);
}
$count = (int)($argv[3] ?? 12000);
chdir($argv[1]);
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$storage = $om->get(Storage::class);
$db = $storage->db();
$resource = $om->get(ResourceConnection::class);
$items = $resource->getTableName('sales_order_item');
$tables = [$items];
foreach (['profile', 'revision', 'job', 'member', 'mark'] as $name) {
    $tables[] = $storage->table($name);
}
foreach ($tables as $table) {
    $engine = $db->fetchOne('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :name', ['name' => $table]);
    if (strtoupper((string)$engine) !== 'INNODB') {
        throw new RuntimeException("Transactional table required: $table");
    }
}
$workspace = BP . '/var/kramkit_order_export';
if (
    $db->getTransactionLevel() || $storage->profiles() || $storage->history()
    || is_link($workspace) || (is_dir($workspace) && count(scandir($workspace)) > 2)
) {
    throw new RuntimeException('An empty export workspace and no active transaction are required.');
}
$order = (int)$db->fetchOne($db->select()->from($resource->getTableName('sales_order'), 'entity_id')->limit(1));
if (!$order) {
    throw new RuntimeException('A disposable installation with a test order is required.');
}
$prefix = 'Benchmark-' . bin2hex(random_bytes(6)) . '-';
$archive = $om->get(Archive::class);
$jobs = [];
$db->beginTransaction();
try {
    for ($start = 1; $start <= $count; $start += 500) {
        $batch = [];
        for ($i = $start; $i < min($start + 500, $count + 1); ++$i) {
            $batch[] = ['order_id' => $order, 'sku' => $prefix . $i, 'name' => 'Benchmark product',
                'qty_ordered' => 1, 'price' => 12, 'row_total' => 12];
        }
        $db->insertMultiple($items, $batch);
    }
    foreach (['csv', 'xlsx'] as $format) {
        $profile = ['name' => 'Benchmark ' . $format, 'prefix' => 'benchmark', 'entity' => 'item',
            'format' => $format, 'mode' => 'changed', 'enabled' => true, 'destination' => 'local',
            'filters' => [['field' => 'item.sku', 'operator' => 'starts', 'value' => $prefix]],
            'columns' => [
                ['field' => 'item.sku', 'label' => 'SKU'],
                ['field' => 'item.name', 'label' => 'Name', 'transform' => 'lookup', 'lookup' => '{"Benchmark product":"Mapped product"}'],
                ['field' => 'item.qty_ordered', 'label' => 'Quantity'],
                ['field' => 'item.price', 'label' => 'Price'],
                ['field' => 'item.row_total', 'label' => 'Row total'],
                ['field' => 'order.increment_id', 'label' => 'Order'],
                ['field' => 'order.created_at', 'label' => 'Created'],
                ['field' => 'order.status', 'label' => 'Status'],
            ]];
        $p = $storage->save($om->get(Profile::class)->validate($profile), 'benchmark');
        foreach (['first', 'unchanged'] as $pass) {
            if (function_exists('memory_reset_peak_usage')) {
                memory_reset_peak_usage();
            }
            $start = microtime(true);
            $job = $om->get(Queue::class)->enqueue($p['id'], 'benchmark', [$order]);
            $jobs[] = $job;
            $result = $om->get(Worker::class)->act($job);
            $seconds = microtime(true) - $start;
            $expected = $pass === 'first' ? $count : 0;
            if (($result['status'] ?? '') !== ($expected ? 'complete' : 'empty') || (int)$result['row_count'] !== $expected) {
                throw new RuntimeException("Unexpected $format $pass result: " . json_encode($result));
            }
            if ($expected) {
                $path = $archive->verified($result);
                if (!hash_equals($result['sha256'], hash_file('sha256', $path))) {
                    throw new RuntimeException('Checksum mismatch.');
                }
                $first = $last = null;
                $rows = 0;
                if ($format === 'csv') {
                    $stream = fopen($path, 'rb');
                    try {
                        while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                            if (++$rows === 2) {
                                $first = $row;
                            }
                            $last = $row;
                        }
                    } finally {
                        fclose($stream);
                    }
                } else {
                    $xml = new XMLReader();
                    if (!$xml->open('zip://' . $path . '#xl/worksheets/sheet1.xml')) {
                        throw new RuntimeException('Cannot read XLSX worksheet.');
                    }
                    try {
                        while ($xml->read()) {
                            if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'row') {
                                $element = new SimpleXMLElement($xml->readOuterXml());
                                $row = [];
                                foreach ($element->children() as $cell) {
                                    $row[] = (string)$cell->is->t;
                                }
                                if (++$rows === 2) {
                                    $first = $row;
                                }
                                $last = $row;
                            }
                        }
                    } finally {
                        $xml->close();
                    }
                }
                if (
                    $rows !== $count + 1 || count($first ?? []) !== 8 || count($last ?? []) !== 8
                    || $first[0] !== $prefix . '1' || $last[0] !== $prefix . $count
                    || $first[1] !== 'Mapped product' || $last[1] !== 'Mapped product'
                ) {
                    throw new RuntimeException("$format artifact content mismatch.");
                }
            }
            printf(
                "%s %s: %.3f s, %.1f rows/s, peak %d bytes, artifact %d bytes, sha256 %s\n",
                $format,
                $pass,
                $seconds,
                $seconds > 0 ? $expected / $seconds : 0,
                memory_get_peak_usage(true),
                (int)($result['bytes'] ?? 0),
                $result['sha256'] ?? '-'
            );
        }
    }
} finally {
    try {
        foreach ($jobs as $job) {
            $archive->remove($job);
        }
    } finally {
        $db->rollBack();
    }
}
if (
    $db->fetchOne($db->select()->from($items, 'item_id')->where('sku LIKE ?', $prefix . '%')->limit(1))
    || $storage->profiles() || $storage->history()
    || (is_dir($workspace) && count(scandir($workspace)) > 2)
) {
    throw new RuntimeException('Fixture cleanup failed.');
}
echo "Fixture rollback and archive cleanup verified.\n";
