<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\{Archive, Profile, Queue, Storage, Worker};
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Lock\Backend\Database;
use Psr\Log\NullLogger;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$root = isset($argv[1]) ? realpath($argv[1]) : false;
$countArg = $argv[3] ?? '100000';
if (
    $root === false || !is_file($root . '/app/bootstrap.php') || ($argv[2] ?? '') !== '--isolated-test'
    || $argc > 4 || !ctype_digit($countArg) || (int)$countArg < 1 || (int)$countArg > 1000000
) {
    fwrite(STDERR, "Usage: php Test/HierarchyBenchmark.php MAGENTO_ROOT --isolated-test [order count, default 100000]\n");
    exit(2);
}
$count = (int)$countArg;
chdir($root);
require $root . '/app/bootstrap.php';

$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$resource = $objects->get(ResourceConnection::class);
$storage = $objects->get(Storage::class);
$db = $storage->db();
if ($db !== $resource->getConnection() || $db->getTransactionLevel() !== 0) {
    throw new RuntimeException('An idle, shared database connection is required.');
}

$workspace = $objects->get(DirectoryList::class)->getPath(DirectoryList::VAR_DIR) . '/kramkit_order_export';
$emptyWorkspace = static function () use ($workspace): bool {
    return !is_link($workspace) && (
        !file_exists($workspace) || (is_dir($workspace) && !(new FilesystemIterator($workspace))->valid())
    );
};
if (!$emptyWorkspace()) {
    throw new RuntimeException('An empty export workspace is required.');
}
$hadWorkspace = is_dir($workspace);
$moduleTables = array_map($storage->table(...), ['profile', 'revision', 'job', 'member', 'mark']);
$checkModuleTables = static function () use ($db, $moduleTables): void {
    foreach ($moduleTables as $table) {
        if ($db->fetchOne($db->select()->from($table, [new Zend_Db_Expr('1')])->limit(1)) !== false) {
            throw new RuntimeException("Expected an empty module table: $table");
        }
    }
};
foreach ($moduleTables as $table) {
    $engine = $db->fetchOne(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :name',
        ['name' => $table]
    );
    if (strtoupper((string)$engine) !== 'INNODB') {
        throw new RuntimeException("Transactional table required: $table");
    }
}
$checkModuleTables();

$archive = $objects->get(Archive::class);
$queue = $objects->get(Queue::class);
$worker = $objects->create(Worker::class, [
    'locks' => $objects->create(Database::class),
    'logger' => new NullLogger(),
]);
$tables = $jobs = [];
$prefix = 'fixture_' . bin2hex(random_bytes(6)) . '_';
$create = static function (string $logical, string $columns) use ($db, $resource, $prefix, &$tables): string {
    $table = $prefix . $logical;
    $quoted = $db->quoteIdentifier($table);
    if ($columns === '') {
        $db->query("CREATE TEMPORARY TABLE $quoted LIKE " . $db->quoteIdentifier($resource->getTableName($logical)));
    } else {
        $db->query("CREATE TEMPORARY TABLE $quoted ($columns) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    $tables[$logical] = [$quoted, $resource->getMappedTableName($logical)];
    $resource->setMappedTableName($logical, $table);
    if ($resource->getTableName($logical) !== $table) {
        throw new RuntimeException("Could not map source to its temporary table: $logical");
    }
    return $table;
};

$verify = static function (string $path, array $result, int $firstId, int $rows, bool $changed): void {
    $stream = fopen($path, 'rb');
    if ($stream === false) {
        throw new RuntimeException('Cannot open the JSONL artifact.');
    }
    $hash = hash_init('sha256');
    $seen = $bytes = 0;
    try {
        while (($line = fgets($stream, 4096)) !== false) {
            if ($seen >= $rows || !str_ends_with($line, "\n")) {
                throw new RuntimeException('Unexpected JSONL record boundary.');
            }
            $id = $firstId + $seen++;
            $items = [];
            for ($slot = 1; $slot <= 3; ++$slot) {
                $items[] = [
                    'item_id' => (string)(($id - 1) * 3 + $slot),
                    'parent_id' => (string)$id,
                    'sku' => $changed && $slot === 2 ? "SKU-$id-$slot-updated" : "SKU-$id-$slot",
                ];
            }
            $expected = ['order_id' => (string)$id, 'number' => "ORDER-$id", 'items' => $items];
            if (json_decode($line, true, 16, JSON_THROW_ON_ERROR) !== $expected) {
                throw new RuntimeException("Unexpected order or related item at source ID $id.");
            }
            $bytes += strlen($line);
            hash_update($hash, $line);
        }
        if (
            !feof($stream) || $seen !== $rows || $bytes !== (int)$result['bytes']
            || !hash_equals((string)$result['sha256'], hash_final($hash))
        ) {
            throw new RuntimeException('JSONL record count, size, or checksum mismatch.');
        }
    } finally {
        fclose($stream);
    }
};

try {
    // Large replay tests should not expand the store's permanent delivery indexes.
    foreach (['profile', 'revision', 'job', 'member', 'mark'] as $name) {
        $create('kramkit_export_' . $name, '');
    }
    $orders = $create('sales_order', 'entity_id INT UNSIGNED PRIMARY KEY, increment_id VARCHAR(32) NOT NULL');
    $items = $create('sales_order_item', 'item_id INT UNSIGNED PRIMARY KEY, order_id INT UNSIGNED NOT NULL,
        sku VARCHAR(64) NOT NULL, KEY order_item (order_id, item_id)');
    for ($start = 1; $start <= $count; $start += 500) {
        $orderBatch = $itemBatch = [];
        for ($id = $start; $id < min($start + 500, $count + 1); ++$id) {
            $orderBatch[] = [$id, "ORDER-$id"];
            for ($slot = 1; $slot <= 3; ++$slot) {
                $itemBatch[] = [($id - 1) * 3 + $slot, $id, "SKU-$id-$slot"];
            }
        }
        $db->insertArray($orders, ['entity_id', 'increment_id'], $orderBatch);
        $db->insertArray($items, ['item_id', 'order_id', 'sku'], $itemBatch);
    }
    unset($orderBatch, $itemBatch);

    $db->beginTransaction();
    $profile = $storage->save($objects->get(Profile::class)->validate([
        'name' => 'Order and item hierarchy benchmark',
        'prefix' => 'hierarchy-benchmark',
        'entity' => 'order',
        'format' => 'jsonl',
        'mode' => 'changed',
        'enabled' => true,
        'destination' => 'local',
        'columns' => [
            ['field' => 'order.entity_id', 'label' => 'order_id'],
            ['field' => 'order.increment_id', 'label' => 'number'],
        ],
        'lines' => [
            'entity' => 'item',
            'key' => 'items',
            'row' => 'item',
            'columns' => [
                ['field' => 'item.item_id', 'label' => 'item_id'],
                ['field' => 'order.entity_id', 'label' => 'parent_id'],
                ['field' => 'item.sku', 'label' => 'sku'],
            ],
        ],
    ]), 'benchmark');
    $changedId = intdiv($count + 1, 2);
    foreach (['first' => $count, 'unchanged' => 0, 'changed' => 1] as $pass => $expected) {
        if ($pass === 'changed') {
            $updated = $db->update($items, ['sku' => "SKU-$changedId-2-updated"], [
                'item_id = ?' => ($changedId - 1) * 3 + 2,
            ]);
            if ($updated !== 1) {
                throw new RuntimeException('Could not update exactly one benchmark item.');
            }
        }
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $started = hrtime(true);
        $job = $queue->enqueue($profile['id'], 'benchmark');
        $jobs[] = $job;
        $result = $worker->act($job);
        $seconds = (hrtime(true) - $started) / 1000000000;
        $peak = memory_get_peak_usage(true);

        if ($result['status'] !== ($expected ? 'complete' : 'empty') || (int)$result['row_count'] !== $expected) {
            throw new RuntimeException("Unexpected $pass result: " . $result['status'] . ' ' . ($result['message'] ?? ''));
        }
        if ($expected) {
            $verify($archive->verified($result), $result, $pass === 'changed' ? $changedId : 1, $expected, $pass === 'changed');
        } elseif ($result['filename'] !== null || $result['sha256'] !== null || (int)$result['bytes'] !== 0) {
            throw new RuntimeException('The unchanged run produced an artifact.');
        }
        printf(
            "jsonl %s: %d orders, %.3f s, %.1f rows/s, peak %d bytes, artifact %d bytes, sha256 %s\n",
            $pass,
            $expected,
            $seconds,
            $seconds > 0 ? $expected / $seconds : 0,
            $peak,
            (int)$result['bytes'],
            $result['sha256'] ?? '-'
        );
    }
} finally {
    $cleanupError = null;
    foreach ($jobs as $job) {
        try {
            $archive->remove($job);
        } catch (Throwable $error) {
            $cleanupError ??= $error;
        }
    }
    try {
        while ($db->getTransactionLevel() > 0) {
            $db->rollBack();
        }
        foreach (['profile', 'revision', 'job', 'member', 'mark'] as $name) {
            if ($db->fetchOne($db->select()->from($storage->table($name), [new Zend_Db_Expr('1')])->limit(1)) !== false) {
                throw new RuntimeException('Unexpected fixture data after rollback.');
            }
        }
        $checkModuleTables();
    } catch (Throwable $error) {
        $cleanupError ??= $error;
    }
    foreach (array_reverse($tables, true) as $logical => [$quoted, $mapped]) {
        $resource->setMappedTableName($logical, $mapped);
        try {
            $db->query("DROP TEMPORARY TABLE $quoted");
        } catch (Throwable $error) {
            $cleanupError ??= $error;
        }
    }
    if (!$emptyWorkspace() || (!$hadWorkspace && is_dir($workspace) && !rmdir($workspace))) {
        $cleanupError ??= new RuntimeException('Archive workspace cleanup failed.');
    }
    if ($cleanupError !== null) {
        throw new RuntimeException('Benchmark fixture cleanup failed.', 0, $cleanupError);
    }
}
echo "Archive cleanup, module rollback and temporary table removal verified.\n";
