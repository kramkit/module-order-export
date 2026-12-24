<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\{Archive, Profile, Queue, Recipes, Storage, Worker};
use KramKit\OrderExport\Model\Source\Reader;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
if (($argv[2] ?? '') !== '--isolated-test' || !is_file($argv[1] . '/app/bootstrap.php')) {
    fwrite(STDERR, "Use a disposable Magento installation with test orders.\n");
    exit(2);
}
chdir($argv[1]);
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$s = $om->get(Storage::class);
$db = $s->db();
$resource = $om->get(ResourceConnection::class);
$items = $resource->getTableName('sales_order_item');
$engine = $db->fetchOne(
    'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :name',
    ['name' => $items]
);
$order = (int)$db->fetchOne($db->select()->from($resource->getTableName('sales_order'), 'entity_id')->limit(1));
if (!$order || $engine !== 'InnoDB' || $db->getTransactionLevel() || $s->profiles()) {
    throw new RuntimeException('Use an empty export workspace and transactional fixture tables.');
}
$prefix = 'Sample-' . bin2hex(random_bytes(6)) . '-';
$profile = $om->get(Recipes::class)->all()[1];
$profile['enabled'] = true;
$profile['mode'] = 'new';
$profile['filters'] = [['field' => 'item.sku', 'operator' => 'starts', 'value' => $prefix]];
$profile['columns'] = [['field' => 'item.sku', 'label' => 'SKU', 'required' => true],
    ['field' => 'item.name', 'label' => 'Name', 'transform' => 'upper']];
$job = 0;
$archive = $om->get(Archive::class);
$db->beginTransaction();
try {
    for ($i = 1; $i <= 1201; $i += 100) {
        $batch = [];
        for ($v = $i; $v < min($i + 100, 1202); $v++) {
            $batch[] = ['order_id' => $order, 'sku' => $prefix . $v, 'qty_ordered' => 1, 'name' => 'Café'];
        }
        $db->insertMultiple($items, $batch);
    }
    $p = $s->save($om->get(Profile::class)->validate($profile), 'test');
    $job = $om->get(Queue::class)->enqueue($p['id'], 'test', [$order]);
    $result = $om->get(Worker::class)->act($job);
    if ($result['status'] !== 'complete' || (int)$result['row_count'] !== 1201) {
        throw new RuntimeException('Pagination count mismatch.');
    }
    $stream = fopen($archive->verified($result), 'rb');
    try {
        $read = static fn () => fgetcsv($stream, 0, ',', '"', '');
        if ($read() !== ['SKU', 'Name']) {
            throw new RuntimeException('Header mismatch.');
        }
        for ($i = 1; $i <= 1201; ++$i) {
            if ($read() !== [$prefix . $i, 'CAFÉ']) {
                throw new RuntimeException('Missing, duplicate or reordered row.');
            }
        }
        if ($read() !== false || $om->get(Reader::class)->rows($p, [$order])->valid()) {
            throw new RuntimeException('Expected an empty follow-up query.');
        }
    } finally {
        fclose($stream);
    }
} finally {
    try {
        if ($job) {
            $archive->remove($job);
        }
    } finally {
        $db->rollBack();
    }
}
if (
    $db->fetchOne($db->select()->from($items, 'item_id')->where('sku LIKE ?', $prefix . '%')->limit(1))
    || $s->profiles() || $s->history()
) {
    throw new RuntimeException('Unexpected fixture data after rollback.');
}
echo "Verified 1,201 ordered items across three source pages, all marks and rollback.\n";
