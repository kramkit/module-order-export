<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\Source\Catalog;
use KramKit\OrderExport\Model\Source\Reader;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;

// Run with php Test/SourceTest.php /path/to/local/magento from the module directory.
// This smoke test uses existing fixture orders and performs only read operations.
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$root = isset($argv[1]) ? realpath($argv[1]) : false;
if ($root === false || !is_file($root . '/app/bootstrap.php')) {
    fwrite(STDERR, "Usage: php Test/SourceTest.php /path/to/local/magento\n");
    exit(2);
}

chdir($root);
require $root . '/app/bootstrap.php';
require_once __DIR__ . '/../Model/Source/Catalog.php';
require_once __DIR__ . '/../Model/Source/Reader.php';

$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$resource = $objects->get(ResourceConnection::class);
$catalog = $objects->get(Catalog::class);
$reader = $objects->get(Reader::class);
$db = $resource->getConnection();

$checkSource = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$sourceProfile = static function (string $entity, array $fields): array {
    return [
        'entity' => $entity,
        'columns' => array_map(static fn (string $field): array => ['field' => $field], $fields),
        'filters' => [],
        'match' => 'all',
        'days' => 0,
        'items' => 'all',
        'mode' => 'all',
    ];
};

$tables = [
    'order' => 'sales_order',
    'item' => 'sales_order_item',
    'invoice' => 'sales_invoice',
    'shipment' => 'sales_shipment',
    'creditmemo' => 'sales_creditmemo',
    'invoice_item' => 'sales_invoice_item',
    'shipment_item' => 'sales_shipment_item',
    'creditmemo_item' => 'sales_creditmemo_item',
    'track' => 'sales_shipment_track',
];
$checkSource(array_keys($catalog->entities()) === array_keys($tables), 'Unexpected source entity list.');

foreach ($tables as $entity => $table) {
    $id = $entity === 'item' ? 'item_id' : 'entity_id';
    $table = $resource->getTableName($table);
    $sample = array_map('intval', $db->fetchCol($db->select()->from($table, [$id])->order($id)->limit(501)));
    $highest = (int) $db->fetchOne($db->select()->from($table, [$id])->order($id . ' DESC')->limit(1));
    $checkSource($reader->maxId($entity) === $highest, "Incorrect upper ID for $entity.");

    $fields = array_keys($catalog->fields($entity));
    $profile = $sourceProfile($entity, array_merge($fields, ['@constant']));
    $rows = iterator_to_array($reader->rows($profile, [], $sample === [] ? 0 : end($sample)));
    $aliases = array_merge(['_id'], $fields, ['_order_id']);
    $checkSource(array_column($rows, '_id') === $sample, "Wrong row IDs or duplicate rows for $entity.");
    foreach ($rows as $row) {
        $checkSource(is_int($row['_order_id']) && $row['_order_id'] > 0, "Invalid order ID for $entity.");
        $checkSource(array_keys($row) === $aliases, "Wrong fields for $entity.");
    }
    fwrite(STDOUT, sprintf("%s: %d fields and %d sampled rows checked.\n", $entity, count($fields), count($rows)));
}

$orderTable = $resource->getTableName('sales_order');
$order = $db->fetchRow($db->select()->from($orderTable, ['entity_id', 'increment_id', 'created_at'])
    ->order('entity_id')->limit(1));
if (!$order) {
    fwrite(STDOUT, "Source queries passed. Order filter assertions require existing orders.\n");
    exit(0);
}

$orderId = (int) $order['entity_id'];
$incrementId = (string) $order['increment_id'];
$profile = $sourceProfile('order', ['@constant', 'order.increment_id', 'payment.method']);
$results = iterator_to_array($reader->rows($profile, [$orderId]));
$checkSource(count($results) === 1 && $results[0]['_order_id'] === $orderId, 'Explicit order restriction failed.');
$checkSource($results[0]['order.increment_id'] === $order['increment_id'], 'Order number changed during export.');
$checkSource(
    array_column(iterator_to_array($reader->rows($profile, [], $orderId)), '_id') === [$orderId],
    'Inclusive source ID limit failed.'
);

$utc = new DateTimeZone('UTC');
$orderTimestamp = (new DateTimeImmutable($order['created_at'], $utc))->getTimestamp();
$cutoff = time() - 86400;
if (abs($orderTimestamp - $cutoff) > 2) {
    $profile['days'] = 1;
    $recent = iterator_to_array($reader->rows($profile, [$orderId]));
    $checkSource(count($recent) === (int) ($orderTimestamp >= $cutoff), 'Rolling UTC date scope failed.');
    $profile['days'] = 0;
}

$cases = [
    ['order.entity_id', 'eq', (string) $orderId, true],
    ['order.entity_id', 'neq', (string) $orderId, false],
    ['order.entity_id', 'in', "0, $orderId", true],
    ['order.entity_id', 'nin', "0, $orderId", false],
    ['order.entity_id', 'gt', (string) $orderId, false],
    ['order.entity_id', 'gte', (string) $orderId, true],
    ['order.entity_id', 'lt', (string) $orderId, false],
    ['order.entity_id', 'lte', (string) $orderId, true],
    ['order.entity_id', 'empty', '', false],
    ['order.entity_id', 'notempty', '', true],
];
if ($incrementId !== '') {
    $cases[] = ['order.increment_id', 'starts', $incrementId, true];
    $cases[] = ['order.increment_id', 'contains', $incrementId, true];
    $cases[] = ['order.increment_id', 'contains', '%_!\'雪', str_contains($incrementId, '%_!\'雪')];
}
foreach ($cases as [$field, $operator, $value, $expected]) {
    $profile['filters'] = [compact('field', 'operator', 'value')];
    $matches = iterator_to_array($reader->rows($profile, [$orderId]));
    $checkSource(count($matches) === (int) $expected, "Unexpected result for $operator.");
}

$profile['filters'] = [
    ['field' => 'order.entity_id', 'operator' => 'eq', 'value' => '0'],
    ['field' => 'order.entity_id', 'operator' => 'eq', 'value' => (string) $orderId],
];
$checkSource(iterator_to_array($reader->rows($profile, [$orderId])) === [], 'All-match filtering failed.');
$profile['match'] = 'any';
$checkSource(count(iterator_to_array($reader->rows($profile, [$orderId]))) === 1, 'Any-match filtering failed.');
$checkSource(
    iterator_to_array($reader->rows($profile, [0])) === [],
    'Any-match bypassed the explicit order restriction.'
);

$itemProfile = $sourceProfile('item', ['item.item_id', 'item.parent_item_id']);
$allItems = iterator_to_array($reader->rows($itemProfile, [$orderId]));
$parents = array_map('intval', array_filter(
    array_column($allItems, 'item.parent_item_id'),
    static fn ($id): bool => $id !== null
));
$itemProfile['items'] = 'parents';
$top = iterator_to_array($reader->rows($itemProfile, [$orderId]));
$checkSource(array_column($top, '_id') === array_column(array_filter(
    $allItems,
    static fn (array $row): bool => $row['item.parent_item_id'] === null
), '_id'), 'Parent item scope failed.');
$itemProfile['items'] = 'children';
$leaf = iterator_to_array($reader->rows($itemProfile, [$orderId]));
$checkSource(array_column($leaf, '_id') === array_column(array_filter(
    $allItems,
    static fn (array $row): bool => !in_array($row['_id'], $parents, true)
), '_id'), 'Leaf item scope failed.');

$markTable = $resource->getTableName('kramkit_export_mark');
if ($db->isTableExists($markTable)) {
    $profile['filters'] = [];
    $profile['mode'] = 'new';
    $profile['id'] = (int) $db->fetchOne($db->select()->from($markTable, [new Zend_Db_Expr('MAX(profile_id)')])) + 1;
    $checkSource(count(iterator_to_array($reader->rows($profile, [$orderId]))) === 1, 'Unmarked order was excluded.');

    $mark = $db->fetchRow($db->select()->from($markTable, ['profile_id', 'source_id'])
        ->where('entity = ?', 'order')->limit(1));
    if ($mark) {
        $profile['id'] = (int) $mark['profile_id'];
        $checkSource(
            iterator_to_array($reader->rows($profile, [(int) $mark['source_id']])) === [],
            'Marked order was included.'
        );
    } else {
        fwrite(STDOUT, "Order-mark exclusion requires an existing order mark.\n");
    }
} else {
    fwrite(STDOUT, "Mark filtering requires the installed module schema.\n");
}

fwrite(STDOUT, "Source smoke test passed.\n");
