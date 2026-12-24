<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\Mapper;
use KramKit\OrderExport\Model\Profile;
use KramKit\OrderExport\Model\Source\Catalog;
use KramKit\OrderExport\Model\Source\Reader;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;

// Run with php Test/DocumentsTest.php /path/to/local/magento --isolated-test.
// This test needs a disposable database with an existing order item and InnoDB sales tables.
// The transaction rolls back every fixture row. Auto-increment allocations can leave gaps.
if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$root = isset($argv[1]) ? realpath($argv[1]) : false;
if ($root === false || !is_file($root . '/app/bootstrap.php') || ($argv[2] ?? '') !== '--isolated-test') {
    fwrite(STDERR, "Usage: php Test/DocumentsTest.php /path/to/local/magento --isolated-test\n");
    exit(2);
}

chdir($root);
require $root . '/app/bootstrap.php';
require_once __DIR__ . '/../Model/Mapper.php';
require_once __DIR__ . '/../Model/Profile.php';
require_once __DIR__ . '/../Model/Source/Catalog.php';
require_once __DIR__ . '/../Model/Source/Reader.php';

$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$resource = $objects->get(ResourceConnection::class);
$db = $resource->getConnection();
$catalog = $objects->get(Catalog::class);
$reader = $objects->get(Reader::class);
$validator = $objects->get(Profile::class);
$mapper = $objects->get(Mapper::class);

$expect = static function (bool $result, string $message): void {
    if (!$result) {
        throw new RuntimeException($message);
    }
};

$tables = [
    'invoice' => 'sales_invoice',
    'shipment' => 'sales_shipment',
    'creditmemo' => 'sales_creditmemo',
    'invoice_item' => 'sales_invoice_item',
    'shipment_item' => 'sales_shipment_item',
    'creditmemo_item' => 'sales_creditmemo_item',
    'track' => 'sales_shipment_track',
];
foreach ($tables as $entity => $name) {
    $tables[$entity] = $resource->getTableName($name);
}
$profiles = $resource->getTableName('kramkit_export_profile');
$marks = $resource->getTableName('kramkit_export_mark');
foreach ([...array_values($tables), $profiles, $marks] as $name) {
    $engine = $db->fetchOne(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name',
        ['table_name' => $name]
    );
    $expect($engine === 'InnoDB', "The $name table must use InnoDB for rollback.");
}

$fixtureOrder = $db->fetchRow($db->select()
    ->from(['sale' => $resource->getTableName('sales_order')], ['entity_id', 'increment_id', 'store_id'])
    ->joinInner(
        ['line' => $resource->getTableName('sales_order_item')],
        'line.order_id = sale.entity_id',
        ['item_id', 'product_id', 'sku']
    )
    ->order('line.item_id ASC')
    ->limit(1));
$expect(is_array($fixtureOrder), 'The isolated database must contain an order item.');
$expect($db->getTransactionLevel() === 0, 'The fixture test requires an idle database transaction.');

$orderId = (int) $fixtureOrder['entity_id'];
$itemId = (int) $fixtureOrder['item_id'];
$number = 'TEST-' . bin2hex(random_bytes(6));
$ids = [];
$testProfileId = null;

$insert = static function (string $entity, array $data) use ($db, $tables, $expect, &$ids): int {
    $db->insert($tables[$entity], $data);
    $id = (int) $db->lastInsertId();
    $expect($id > 0, "Could not identify the $entity fixture.");
    $ids[$entity][] = $id;
    return $id;
};

$db->beginTransaction();
try {
    $sharedDocument = ['order_id' => $orderId, 'store_id' => $fixtureOrder['store_id']];
    $invoice = $insert('invoice', [
        'increment_id' => $number . '-I',
        'grand_total' => '24.1200',
        'tax_amount' => '4.1200',
        'total_qty' => '2.0000',
    ] + $sharedDocument);
    $shipment = $insert('shipment', [
        'increment_id' => $number . '-S',
        'total_qty' => '2.0000',
        'total_weight' => '0.7500',
    ] + $sharedDocument);
    $creditmemo = $insert('creditmemo', [
        'invoice_id' => $invoice,
        'increment_id' => $number . '-C',
        'grand_total' => '12.0600',
        'tax_amount' => '2.0600',
    ] + $sharedDocument);

    $sharedItem = ['order_item_id' => $itemId, 'product_id' => $fixtureOrder['product_id']];
    $insert('invoice_item', [
        'parent_id' => $invoice,
        'sku' => $number . '-INV',
        'name' => 'Café cup',
        'qty' => '2.0000',
        'row_total' => '20.0000',
    ] + $sharedItem);
    $insert('shipment_item', [
        'parent_id' => $shipment,
        'sku' => $number . '-SHIP',
        'name' => 'Café cup',
        'qty' => '2.0000',
        'weight' => '0.3750',
    ] + $sharedItem);
    $insert('creditmemo_item', [
        'parent_id' => $creditmemo,
        'sku' => $number . '-REF',
        'name' => 'Café cup',
        'qty' => '1.0000',
        'row_total' => '10.0000',
    ] + $sharedItem);
    $insert('track', [
        'parent_id' => $shipment,
        'order_id' => $orderId,
        'carrier_code' => 'custom',
        'title' => 'Parcel Service',
        'track_number' => $number . '-TRACK',
    ]);

    $orderFields = ['order.entity_id' => $orderId, 'order.increment_id' => $fixtureOrder['increment_id']];
    $itemFields = ['item.item_id' => $itemId, 'item.sku' => $fixtureOrder['sku']];
    $expectedRows = [
        'invoice' => [
            'invoice.increment_id' => $number . '-I',
            'invoice.grand_total' => '24.1200',
        ],
        'shipment' => [
            'shipment.increment_id' => $number . '-S',
            'shipment.total_qty' => '2.0000',
        ],
        'creditmemo' => [
            'creditmemo.increment_id' => $number . '-C',
            'creditmemo.invoice_id' => $invoice,
            'creditmemo.grand_total' => '12.0600',
        ],
        'invoice_item' => [
            'invoice_item.parent_id' => $invoice,
            'invoice.increment_id' => $number . '-I',
            'invoice_item.name' => 'Café cup',
            'invoice_item.sku' => $number . '-INV',
            'invoice_item.row_total' => '20.0000',
        ] + $itemFields,
        'shipment_item' => [
            'shipment_item.parent_id' => $shipment,
            'shipment.increment_id' => $number . '-S',
            'shipment_item.name' => 'Café cup',
            'shipment_item.sku' => $number . '-SHIP',
            'shipment_item.weight' => '0.3750',
        ] + $itemFields,
        'creditmemo_item' => [
            'creditmemo_item.parent_id' => $creditmemo,
            'creditmemo.increment_id' => $number . '-C',
            'creditmemo_item.name' => 'Café cup',
            'creditmemo_item.sku' => $number . '-REF',
            'creditmemo_item.qty' => '1.0000',
        ] + $itemFields,
        'track' => [
            'track.parent_id' => $shipment,
            'shipment.increment_id' => $number . '-S',
            'track.carrier_code' => 'custom',
            'track.title' => 'Parcel Service',
            'track.track_number' => $number . '-TRACK',
        ],
    ];
    foreach ($expectedRows as $entity => $fields) {
        $fixtureId = $ids[$entity][0];
        $columns = array_keys($catalog->fields($entity));
        $profile = [
            'entity' => $entity,
            'columns' => array_map(static fn (string $field): array => ['field' => $field], $columns),
            'filters' => [['field' => "$entity.entity_id", 'operator' => 'eq', 'value' => (string) $fixtureId]],
            'match' => 'all',
            'days' => 0,
            'items' => 'all',
            'mode' => 'all',
        ];
        $expect($reader->maxId($entity) >= $fixtureId, "The $entity upper bound omitted the fixture.");
        $rows = iterator_to_array($reader->rows($profile, [$orderId], $fixtureId));
        $expect(count($rows) === 1, "Expected one $entity fixture row.");
        $row = $rows[0];
        $expect($row['_id'] === $fixtureId && $row['_order_id'] === $orderId, "Wrong $entity identity.");
        foreach ($fields + $orderFields as $field => $value) {
            $actual = is_int($value) && isset($row[$field]) ? (int) $row[$field] : $row[$field];
            $expect($actual === $value, "Wrong value for $field.");
        }
        $expect(iterator_to_array($reader->rows($profile, [0])) === [], "The $entity order scope failed.");
    }

    // Both invoices and both shipments use the same order and original order item.
    $secondInvoice = $insert('invoice', ['increment_id' => $number . '-I2'] + $sharedDocument);
    $insert('invoice_item', ['parent_id' => $secondInvoice, 'sku' => $number . '-INV2'] + $sharedItem);
    $secondShipment = $insert('shipment', ['increment_id' => $number . '-S2'] + $sharedDocument);
    $insert('shipment_item', ['parent_id' => $secondShipment, 'sku' => $number . '-SHIP2'] + $sharedItem);
    $insert('track', [
        'parent_id' => $secondShipment,
        'order_id' => $orderId,
        'track_number' => $number . '-TRACK2',
    ]);

    $nestedCases = [
        ['invoice', 'invoice_item', 'invoice_item.sku', [
            $invoice => [$number . '-I', [[$number . '-INV']]],
            $secondInvoice => [$number . '-I2', [[$number . '-INV2']]],
        ]],
        ['shipment', 'track', 'track.track_number', [
            $shipment => [$number . '-S', [[$number . '-TRACK']]],
            $secondShipment => [$number . '-S2', [[$number . '-TRACK2']]],
        ]],
        ['shipment', 'shipment_item', 'shipment_item.sku', [
            $shipment => [$number . '-S', [[$number . '-SHIP']]],
            $secondShipment => [$number . '-S2', [[$number . '-SHIP2']]],
        ]],
        ['creditmemo', 'creditmemo_item', 'creditmemo_item.sku', [
            $creditmemo => [$number . '-C', [[$number . '-REF']]],
        ]],
        ['order', 'invoice', 'invoice.increment_id', [
            $orderId => [
                (string) $fixtureOrder['increment_id'],
                [[$number . '-I'], [$number . '-I2']],
            ],
        ]],
    ];
    foreach ($nestedCases as [$parent, $child, $childField, $expected]) {
        $parentIds = array_keys($expected);
        $childFilters = $parent === 'order'
            ? [['field' => 'invoice.increment_id', 'operator' => 'starts', 'value' => $number . '-I']]
            : [];
        $profile = $validator->validate([
            'name' => "Nested $parent with $child",
            'entity' => $parent,
            'format' => 'json',
            'columns' => [['field' => "$parent.increment_id", 'label' => 'parent_number']],
            'filters' => [['field' => "$parent.entity_id", 'operator' => 'in', 'value' => implode(',', $parentIds)]],
            'lines' => [
                'entity' => $child,
                'key' => 'related_records',
                'row' => 'record',
                'columns' => [['field' => $childField, 'label' => 'value', 'required' => true]],
                'filters' => $childFilters,
            ],
        ]);
        $actual = [];
        foreach ($mapper->mapped($profile, [$orderId], max($parentIds)) as $row) {
            $expect($row['order'] === $orderId && $row['issues'] === [], "Invalid nested $parent row.");
            $expect(!isset($actual[$row['id']]), "Duplicate nested $parent row.");
            $legacyShape = ['parent_number', ['related_records', 'record', ['value']]];
            $legacyFingerprint = hash('sha256', json_encode($legacyShape) . json_encode($expected[$row['id']]));
            $expect($row['fingerprint'] === $legacyFingerprint, 'A one-level fingerprint changed.');
            $actual[$row['id']] = $row['values'];
        }
        $expect($actual === $expected, "Wrong nested $child rows for $parent.");
    }

    $buildHierarchy = static function (string $document, string $detail, string $field) use ($number, $validator): array {
        return $validator->validate([
            'name' => "Order hierarchy with $document and $detail",
            'entity' => 'order',
            'format' => 'json',
            'columns' => [['field' => 'order.increment_id', 'label' => 'number']],
            'lines' => [
                'entity' => $document,
                'key' => 'documents',
                'row' => 'document',
                'columns' => [['field' => "$document.increment_id", 'label' => 'number']],
                'filters' => [['field' => "$document.increment_id", 'operator' => 'starts', 'value' => $number]],
                'lines' => [
                    'entity' => $detail,
                    'key' => 'details',
                    'row' => 'detail',
                    'columns' => [['field' => $field, 'label' => 'code', 'required' => true]],
                ],
            ],
        ]);
    };
    $orderNumber = (string) $fixtureOrder['increment_id'];
    $hierarchies = [
        ['invoice', 'invoice_item', 'invoice_item.sku', [['-I', '-INV'], ['-I2', '-INV2']]],
        ['shipment', 'track', 'track.track_number', [['-S', '-TRACK'], ['-S2', '-TRACK2']]],
        ['shipment', 'shipment_item', 'shipment_item.sku', [['-S', '-SHIP'], ['-S2', '-SHIP2']]],
        ['creditmemo', 'creditmemo_item', 'creditmemo_item.sku', [['-C', '-REF']]],
    ];
    foreach ($hierarchies as [$document, $detail, $field, $pairs]) {
        $profile = $buildHierarchy($document, $detail, $field);
        $expected = array_map(static fn (array $pair): array => [$number . $pair[0], [[$number . $pair[1]]]], $pairs);
        $rows = iterator_to_array($mapper->mapped($profile, [$orderId], $orderId));
        $expect(count($rows) === 1 && $rows[0]['issues'] === []
            && $rows[0]['values'] === [$orderNumber, $expected], "Incorrect $document hierarchy.");
        $preview = $mapper->preview($profile, [$orderId])['rows'][0];
        $expect($preview['line_count'] === count($pairs) && $preview['lines'] === $expected
            && $preview['detail_counts'] === array_fill(0, count($pairs), 1), "Incorrect $document preview.");
        $audit = $mapper->audit($profile, [$orderId]);
        $expect($audit['scanned'] === 1 && $audit['related'] === count($pairs)
            && $audit['details'] === count($pairs), "Incorrect $document audit.");
    }

    $profile = $buildHierarchy('invoice', 'invoice_item', 'invoice_item.sku');
    $filtered = $profile;
    $filtered['lines']['lines']['filters'] = [
        ['field' => 'invoice_item.sku', 'operator' => 'starts', 'value' => $number . '-INV'],
    ];
    $filtered['lines']['lines']['groups'] = [
        ['match' => 'any', 'filters' => [
            ['field' => 'invoice_item.sku', 'operator' => 'eq', 'value' => $number . '-unmatched'],
            ['field' => 'invoice.increment_id', 'operator' => 'eq', 'value' => $number . '-I2'],
        ]],
    ];
    $projectOrder = static fn (array $config): array => array_column(
        iterator_to_array($mapper->mapped($config, [$orderId], $orderId)),
        'values'
    );
    $second = [$number . '-I2', [[$number . '-INV2']]];
    $expect(
        $projectOrder($filtered) === [[$orderNumber, [[$number . '-I', []], $second]]],
        'Detail filters should leave empty collections by default.'
    );
    $filtered['lines']['lines']['require_match'] = true;
    $expect(
        $projectOrder($filtered) === [[$orderNumber, [$second]]],
        'Requiring details should keep only the matching document.'
    );
    $filtered['lines']['filters'][0] = ['field' => 'invoice.increment_id', 'operator' => 'eq', 'value' => $number . '-I'];
    $expect($projectOrder($filtered) === [[$orderNumber, []]], 'The order should survive an empty optional document collection.');
    $filtered['lines']['require_match'] = true;
    $expect($projectOrder($filtered) === [], 'Requiring documents should filter the order after detail matching.');

    $db->insert($profiles, ['revision' => 1, 'enabled' => 0, 'event_code' => 'none', 'schedule' => 'manual']);
    $testProfileId = (int) $db->lastInsertId();
    $expect($testProfileId > 0, 'Could not identify the changed-only fixture profile.');
    $profile['id'] = $testProfileId;
    $profile['mode'] = 'changed';
    $baseline = iterator_to_array($mapper->mapped($profile, [$orderId], $orderId))[0]['fingerprint'];
    $db->insert($marks, [
        'profile_id' => $testProfileId, 'entity' => 'order', 'source_id' => $orderId,
        'fingerprint' => $baseline, 'job_id' => 0,
    ]);
    $expect($projectOrder($profile) === [], 'An unchanged hierarchy was exported.');
    $detailId = $ids['invoice_item'][1];
    $db->update($tables['invoice_item'], ['sku' => $number . '-UPDATED'], ['entity_id = ?' => $detailId]);
    $expect($projectOrder($profile) === [[$orderNumber, [
        [$number . '-I', [[$number . '-INV']]],
        [$number . '-I2', [[$number . '-UPDATED']]],
    ]]], 'A detail-only change should re-export its order and retain document associations.');
} finally {
    $db->rollBack();
    $expect($db->getTransactionLevel() === 0, 'The fixture transaction did not close.');
    foreach ($ids as $entity => $fixtureIds) {
        $remaining = $db->fetchOne($db->select()->from($tables[$entity], ['entity_id'])
            ->where('entity_id IN (?)', $fixtureIds));
        $expect($remaining === false, "The $entity fixture survived rollback.");
    }
    if ($testProfileId !== null) {
        foreach ([$profiles, $marks] as $table) {
            $remaining = $db->fetchOne($db->select()->from($table, ['profile_id'])->where('profile_id = ?', $testProfileId));
            $expect($remaining === false, "The $table fixture survived rollback.");
        }
    }
}

fwrite(STDOUT, "Document sources, related records and order hierarchies passed. Every fixture row was rolled back.\n");
