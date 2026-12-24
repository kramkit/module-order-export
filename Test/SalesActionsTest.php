<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\{ActionException, Archive, Profile, Queue, SalesActions, Storage, Worker};
use Magento\Framework\App\{Bootstrap, ResourceConnection, State};

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
if (($argv[2] ?? '') !== '--isolated-test' || !isset($argv[1]) || !is_file($argv[1] . '/app/bootstrap.php')) {
    fwrite(STDERR, "Use a disposable Magento lab without external sales integrations.\n");
    exit(2);
}
chdir($argv[1]);
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('crontab');
$s = $om->get(Storage::class);
$db = $s->db();
$resource = $om->get(ResourceConnection::class);
$check = static function (bool $ok, string $test): void {
    if (!$ok) {
        throw new RuntimeException($test);
    }
};
$workspace = BP . '/var/kramkit_order_export';
$check(!$s->profiles() && !$s->history() && !$db->getTransactionLevel() && $db === $resource->getConnection('sales')
    && !is_link($workspace) && (!is_dir($workspace) || count(scandir($workspace)) === 2), 'Use a disposable, empty workspace.');
$tables = $before = [];
foreach (
    [
    'sales_order', 'sales_order_item', 'sales_order_payment', 'sales_order_address', 'sales_invoice', 'sales_invoice_item',
    'sales_shipment', 'sales_shipment_item', 'sales_order_status_history', 'inventory_shipment_source', 'inventory_reservation'
    ] as $entity
) {
    $tables[$entity] = $resource->getTableName($entity);
    $before[$entity] = (int)$db->fetchOne($db->select()->from($tables[$entity], new Zend_Db_Expr('COUNT(*)')));
}
$stock = $resource->getTableName('inventory_source_item');
$find = $db->select()->from(['i' => $stock], ['sku', 'quantity'])
    ->joinInner(['p' => $resource->getTableName('catalog_product_entity')], 'p.sku = i.sku', ['entity_id'])
    ->where('i.source_code = ?', 'default')->where('i.status = 1')->where('i.quantity > 1')->where('p.type_id = ?', 'simple')
    ->limit(1);
$product = $db->fetchRow($find);
$check((bool)$product, 'One stocked simple product in the default source is required.');
$store = $om->get(Magento\Store\Model\StoreManagerInterface::class)->getDefaultStoreView();
$storeId = (int)$store->getId();
$number = 'TEST-' . bin2hex(random_bytes(6));
$stockQuery = $db->select()->from($stock, 'quantity')->where('source_code = ?', 'default')->where('sku = ?', $product['sku']);
$job = 0;
$db->beginTransaction();
try {
    $db->insert($tables['sales_order'], [
        'increment_id' => $number, 'store_id' => $storeId, 'state' => 'new', 'status' => 'pending',
        'customer_is_guest' => 1, 'customer_email' => 'test@example.invalid', 'is_virtual' => 0,
        'total_item_count' => 1, 'total_qty_ordered' => 1, 'shipping_method' => 'flatrate_flatrate',
        'base_currency_code' => $store->getBaseCurrencyCode(), 'order_currency_code' => $store->getBaseCurrencyCode(),
        'base_to_order_rate' => 1, 'base_subtotal' => 10, 'subtotal' => 10, 'base_grand_total' => 10,
        'grand_total' => 10, 'total_due' => 10, 'base_total_due' => 10
    ]);
    $order = (int)$db->lastInsertId($tables['sales_order']);
    foreach (['shipping', 'billing'] as $type) {
        $db->insert($tables['sales_order_address'], ['parent_id' => $order, 'address_type' => $type,
            'firstname' => 'Sales', 'lastname' => 'Test', 'country_id' => 'NL', 'city' => 'Amsterdam',
            'street' => 'Example 1', 'postcode' => '1011 AB', 'telephone' => '00000000']);
        $address = (int)$db->lastInsertId($tables['sales_order_address']);
        $db->update($tables['sales_order'], [$type . '_address_id' => $address], ['entity_id = ?' => $order]);
    }
    $db->insert($tables['sales_order_payment'], ['parent_id' => $order, 'method' => 'checkmo',
        'amount_ordered' => 10, 'base_amount_ordered' => 10]);
    $db->insert($tables['sales_order_item'], ['order_id' => $order, 'store_id' => $storeId, 'sku' => $product['sku'],
        'product_id' => $product['entity_id'], 'product_type' => 'simple', 'name' => 'Stock test', 'qty_ordered' => 1,
        'is_virtual' => 0, 'price' => 10, 'base_price' => 10, 'row_total' => 10, 'base_row_total' => 10]);
    $profile = $s->save($om->get(Profile::class)->validate([
        'name' => 'Offline payment test', 'entity' => 'order', 'enabled' => true, 'store_ids' => [$storeId],
        'columns' => [['field' => 'order.increment_id', 'label' => 'Number']],
        'actions' => ['note' => 'Checked offline payment', 'invoice' => true, 'ship' => true, 'source' => 'default']
    ]), 'test');
    $actions = $om->get(SalesActions::class);
    $note = array_replace($profile['actions'], ['invoice' => false, 'ship' => false, 'status' => 'pending']);
    try {
        $actions->apply($order, array_replace($note, ['status' => 'complete']), 1);
        throw new RuntimeException('An incompatible status was accepted.');
    } catch (ActionException $e) {
        $check(str_contains($e->getMessage(), 'status'), 'Unexpected rejection.');
    }
    $actions->apply($order, $note, 1);
    $mapper = $om->get(KramKit\OrderExport\Model\Mapper::class);
    $check($mapper->audit($profile, [$order])['actions'] === ['candidates' => 1, 'already_applied' => 0], 'Action forecast failed.');
    $job = $om->get(Queue::class)->enqueue($profile['id'], 'test', [$order]);
    $worker = $om->get(Worker::class);
    $result = $worker->act($job);
    $check($result['status'] === 'complete', 'Native processing failed. ' . $result['message']);
    $check($mapper->audit($profile, [$order])['actions'] === ['candidates' => 0, 'already_applied' => 1], 'Action receipt not counted.');
    $actions->apply($order, array_replace($profile['actions'], ['note' => '']), $job);
    foreach (['sales_invoice', 'sales_shipment'] as $name) {
        $rows = $db->fetchAll($db->select()->from($tables[$name], ['entity_id', 'email_sent', 'send_email'])->where('order_id = ?', $order));
        $check(count($rows) === 1 && !$rows[0]['email_sent'] && !$rows[0]['send_email'], 'Duplicate document or email flag.');
    }
    $check($db->fetchOne($db->select()->from($tables['inventory_shipment_source'], 'source_code')
        ->where('shipment_id = ?', $rows[0]['entity_id'])) === 'default', 'Incorrect source.');
    $check((float)$db->fetchOne($stockQuery) === (float)$product['quantity'] - 1, 'Incorrect stock deduction.');
    $notes = $db->fetchAll($db->select()->from($tables['sales_order_status_history'])
        ->where('parent_id = ?', $order)->where('comment LIKE ?', '%Checked offline payment%'));
    $check(count($notes) === 2 && !$notes[0]['is_customer_notified'] && !$notes[1]['is_visible_on_front'], 'Note visibility failed.');
} finally {
    while ($db->getTransactionLevel() > 0) {
        $db->rollBack();
    }
    if ($job) {
        $om->get(Archive::class)->remove($job);
    }
}
foreach ($tables as $name => $table) {
    $check((int)$db->fetchOne($db->select()->from($table, new Zend_Db_Expr('COUNT(*)'))) === $before[$name], 'Rollback failed for ' . $name);
}
$check($db->fetchOne($stockQuery) === $product['quantity'] && !$s->profiles() && !$s->history(), 'Stock or export rollback failed.');
echo "Native offline invoice, shipment, source stock, private notes, state checks, duplicate prevention and rollback passed.\n";
