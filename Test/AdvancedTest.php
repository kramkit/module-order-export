<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\{Archive, Profile, Queue, Storage, Worker};
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
if (($argv[2] ?? '') !== '--isolated-test' || !isset($argv[1]) || !is_file($argv[1] . '/app/bootstrap.php')) {
    fwrite(STDERR, "Run with a disposable installation and an empty export workspace.\n");
    exit(2);
}
chdir($argv[1]);
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$s = $om->get(Storage::class);
$db = $s->db();
$resource = $om->get(ResourceConnection::class);
$queue = $om->get(Queue::class);
$worker = $om->create(Worker::class, ['logger' => new Psr\Log\NullLogger()]);
$archive = $om->get(Archive::class);
$validator = $om->get(Profile::class);
$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$workspace = BP . '/var/kramkit_order_export';
$check(
    !$s->profiles() && !$s->history() && !$db->getTransactionLevel()
    && !is_link($workspace) && (!is_dir($workspace) || count(scandir($workspace)) === 2),
    'Use a fresh export workspace and no active transaction.'
);
$items = $resource->getTableName('sales_order_item');
foreach ([$items, $s->table('profile'), $s->table('revision'), $s->table('job'), $s->table('member'), $s->table('mark')] as $table) {
    $engine = $db->fetchOne('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :name', ['name' => $table]);
    $check(strtoupper((string)$engine) === 'INNODB', 'Transactional fixture tables are required.');
}
$orders = array_map('intval', $db->fetchCol($db->select()->from($resource->getTableName('sales_order'), 'entity_id')->order('entity_id')->limit(2)));
$check(count($orders) === 2, 'At least two test orders are required.');
$prefix = 'Advanced-' . bin2hex(random_bytes(6));
$db->beginTransaction();
try {
    $store = (int)$db->fetchOne($db->select()->from($resource->getTableName('sales_order'), 'store_id')
        ->where('entity_id = ?', $orders[0]));
    $product = $db->fetchRow($db->select()->from($resource->getTableName('catalog_product_entity'), ['entity_id', 'sku'])->limit(1));
    $check((bool)$product, 'One catalog product is required.');
    $fixture = [];
    for ($i = 1; $i <= 27; ++$i) {
        $fixture[] = [
            'order_id' => $orders[0], 'product_id' => $product['entity_id'], 'sku' => $prefix . $i,
            'name' => 'Recorded at purchase', 'qty_ordered' => 1,
            'product_options' => $i === 26 ? '{"options":[{"option_type":"field","label":"Engraving","value":"Café"}]}' : null
        ];
    }
    $db->insertMultiple($items, $fixture);
    $mapper = $om->get(KramKit\OrderExport\Model\Mapper::class);
    $combined = $validator->validate([
        'name' => 'Groups and paging', 'entity' => 'item', 'batch_size' => 25, 'store_ids' => [$store],
        'columns' => [['field' => 'item.sku', 'label' => 'Purchased'], ['field' => 'product.sku', 'label' => 'Current'],
            ['field' => 'options.custom', 'label' => 'Selection']],
        'filters' => [['field' => 'item.sku', 'operator' => 'starts', 'value' => $prefix]],
        'groups' => [
            ['match' => 'any', 'filters' => [
                ['field' => 'item.sku', 'operator' => 'eq', 'value' => $prefix . '27'],
                ['field' => 'options.custom', 'operator' => 'contains', 'value' => 'CAFÉ']
            ]],
            ['match' => 'all', 'filters' => [
                ['field' => 'product.sku', 'operator' => 'eq', 'value' => $product['sku']],
                ['field' => 'item.qty_ordered', 'operator' => 'gte', 'value' => '1']
            ]]
        ]
    ]);
    $values = array_column(iterator_to_array($mapper->mapped($combined, $orders, 0), false), 'values');
    $check(
        $values === [[$prefix . '26', $product['sku'], 'Engraving: Café'], [$prefix . '27', $product['sku'], '']],
        'Mixed OR, grouped AND, purchase snapshot or second page mismatch.'
    );
    $composite = $validator->validate(array_replace($combined, [
        'columns' => [['field' => '@template', 'label' => 'Code', 'template' => '{{product.sku}} | {{item.sku}} | {{options.custom}}']],
        'naming' => 'feed_{date}_{run}_{format}'
    ]));
    $result = $mapper->preview($composite, $orders);
    $check($result['rows'][0]['values'] === [$product['sku'] . ' | ' . $prefix . '26 | Engraving: Café'], 'Template projection failed.');
    $check(KramKit\OrderExport\Model\Pattern::stem($composite, 18, 0) === 'feed_19700101_18_csv', 'File pattern failed.');
    $combined['store_ids'] = [$store ? 0 : 1];
    $check(!$mapper->preview($combined)['rows'], 'Store scope did not constrain an OR group.');
    $child = $combined;
    $child['key'] = 'products';
    $child['require_match'] = true;
    $strict = $validator->validate(['name' => 'Require children', 'entity' => 'order', 'format' => 'json',
        'columns' => [['field' => 'order.increment_id', 'label' => 'Number']], 'lines' => $child]);
    $result = $mapper->preview($strict, $orders);
    $check(count($result['rows']) === 1 && $result['rows'][0]['line_count'] === 2, 'Unexpected parent without matches.');
    $event = $s->save($validator->validate([
        'name' => 'Event batch test', 'prefix' => 'event-test', 'enabled' => true,
        'entity' => 'order', 'format' => 'jsonl', 'event' => 'order', 'event_batch' => true,
        'columns' => [['field' => 'order.increment_id', 'label' => 'Order']]
    ]), 'test');
    $queue->changed('order', $orders[0]);
    $queue->changed('order', $orders[1]);
    $queue->changed('order', $orders[0]);
    $history = $s->history($event['id']);
    $check(count($history) === 1, 'Events did not merge into one job.');
    $eventId = (int)$history[0]['job_id'];
    [$selected, $repeat] = Queue::readSelection($s->job($eventId)['selection']);
    $check($selected === $orders && !$repeat, 'Event selection was not merged and deduplicated.');
    $event = $s->save($validator->validate(array_replace($event, ['name' => 'Event batch revision'])), 'test');
    $queue->changed('order', $orders[1]);
    $history = $s->history($event['id']);
    $check(count($history) === 2, 'A revised profile did not create a separate event job.');
    $newJob = $s->job((int)$history[0]['job_id']);
    [$selected] = Queue::readSelection($newJob['selection']);
    $check((int)$newJob['revision'] === (int)$event['revision'] && $selected === [$orders[1]]
        && (int)$s->job($eventId)['revision'] !== (int)$newJob['revision'], 'Event revision or selection mismatch.');

    $check($s->health()['queued'] === 2 && !$s->health()['attention'], 'Unexpected queue summary.');
    $db->update($s->table('job'), ['created_at' => gmdate('Y-m-d H:i:s', time() - 901)], ['job_id = ?' => $eventId]);
    $check($s->health()['attention'] && $s->health()['oldest_seconds'] >= 900, 'A stalled queue was missed.');
    $s->update($eventId, ['status' => 'held']);
    $s->update((int)$newJob['job_id'], ['status' => 'failed']);
    $check($s->health()['failed_24h'] === 1 && $s->health()['held'] === 1, 'Missing failure summary.');
    $nested = $s->save($validator->validate([
        'name' => 'Nested changed test', 'prefix' => 'nested-test', 'enabled' => true,
        'entity' => 'order', 'format' => 'jsonl', 'mode' => 'changed',
        'columns' => [['field' => 'order.increment_id', 'label' => 'Order']],
        'lines' => ['entity' => 'item', 'key' => 'items', 'row' => 'item',
            'columns' => [['field' => 'item.sku', 'label' => 'SKU']]]
    ]), 'test');
    $run = static function (array $ids, bool $repeat = false) use ($queue, $worker, $nested): array {
        return $worker->act($queue->enqueue((int)$nested['id'], 'test', $ids, 0, $repeat));
    };
    try {
        $queue->enqueue((int)$nested['id'], 'test', [], 0, true);
        throw new RuntimeException('Unscoped repeat was accepted.');
    } catch (LocalizedException $expected) {
        // Expected: repeats must name specific orders.
    }
    $initial = $run($orders);
    $check($initial['status'] === 'complete' && (int)$initial['row_count'] === 2, 'Initial nested export failed.');
    $marks = $db->fetchPairs($db->select()->from($s->table('mark'), ['source_id', 'fingerprint'])
        ->where('profile_id = ?', $nested['id'])->order('source_id'));
    $check(count($marks) === 2 && $run($orders)['status'] === 'empty', 'Initial delivery memory was not established.');
    $repeated = $run([$orders[0]], true);
    $check($repeated['status'] === 'complete' && (int)$repeated['row_count'] === 1, 'Selected repeat did not include the delivered order.');
    $afterRepeat = $db->fetchPairs($db->select()->from($s->table('mark'), ['source_id', 'fingerprint'])
        ->where('profile_id = ?', $nested['id'])->order('source_id'));
    $check($afterRepeat === $marks && $run($orders)['status'] === 'empty', 'Repeat cleared or changed delivery memory.');
    $db->insert($items, ['order_id' => $orders[0], 'sku' => $prefix, 'name' => 'Synthetic item', 'qty_ordered' => 1]);
    $changed = $run($orders);
    $check($changed['status'] === 'complete' && (int)$changed['row_count'] === 1, 'A child change should export exactly its parent.');
    $content = file_get_contents($archive->verified($changed));
    $record = json_decode(trim($content), true, 32, JSON_THROW_ON_ERROR);
    $skus = array_column($record['items'] ?? [], 'SKU');
    $check(in_array($prefix, $skus, true), 'Changed export omitted the synthetic child.');
    $check($run($orders)['status'] === 'empty', 'Changed parent was not marked after delivery.');
} finally {
    try {
        foreach ($s->history() as $job) {
            if (in_array($job['actor'], ['test', 'event/order'], true)) {
                $archive->remove((int)$job['job_id']);
            }
        }
    } finally {
        $db->rollBack();
    }
}
$check(!$s->profiles() && !$s->history()
    && !$db->fetchOne($db->select()->from($items, 'item_id')->where('sku LIKE ?', $prefix . '%')->limit(1))
    && (!is_dir($workspace) || count(scandir($workspace)) === 2), 'Test cleanup failed.');
echo "Mixed filters, scoped purchases, event batching, revision isolation, selected repeat and nested changes verified.\n";
