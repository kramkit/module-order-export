<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\Source\ProductData;
use KramKit\OrderExport\Model\Source\ProductVersion;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$root = isset($argv[1]) ? realpath($argv[1]) : false;
if ($root === false || !is_file($root . '/app/bootstrap.php')) {
    fwrite(STDERR, "Run php Test/ProductDataTest.php /path/to/local/magento\n");
    exit(2);
}

chdir($root);
require $root . '/app/bootstrap.php';
require_once __DIR__ . '/../Model/Source/ProductData.php';
require_once __DIR__ . '/../Model/Source/ProductVersion.php';

$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$resource = $objects->get(ResourceConnection::class);
$metadata = $objects->get(MetadataPool::class);
$productData = new ProductData($resource, $metadata, $objects->get(ProductVersion::class));
$connection = $resource->getConnection();

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$options = ['options.custom', 'options.configurable', 'options.bundle', 'options.additional'];
$fields = $productData->fields();
$check(array_diff($options, array_keys($fields)) === [], 'Purchased option sources are missing.');
$check(!isset($fields['product.cost']), 'Internal product cost entered the field catalog.');

$snapshot = json_encode([
    'options' => [
        ['label' => 'Engraving', 'value' => '雪 &lt; ✦', 'print_value' => '雪 < ✦', 'option_type' => 'field'],
        ['label' => 'Finish', 'print_value' => 'Blue &amp; Gold', 'option_type' => 'drop_down'],
        ['label' => 'Amount', 'print_value' => 0, 'option_type' => 'field'],
        ['label' => 'Upload', 'print_value' => 'private.svg', 'option_type' => 'file', 'option_value' => '/tmp/file'],
        ['label' => 'Malformed', 'value' => 'discard me', 'option_type' => ['field']],
        ['label' => 'Metadata', 'value' => ['secret_key' => 'discard me'], 'option_type' => 'field'],
    ],
    'attributes_info' => [['label' => 'Size', 'value' => 'Wide', 'option_id' => 123]],
    'bundle_options' => [7 => ['label' => 'Kit', 'value' => [['title' => 'Pouch', 'qty' => 2, 'price' => '17']]]],
    'additional_options' => [
        ['label' => 'Gift wrap', 'value' => 'Paper'],
        ['label' => 'File', 'value' => 'discard me', 'option_type' => 'file'],
        ['label' => 'Custom view', 'value' => 'discard me', 'custom_view' => true],
    ],
    'info_buyRequest' => ['options' => ['secret_key' => 'discard me']],
], JSON_THROW_ON_ERROR);
$page = [
    ['_id' => 1, '_product_id' => 0, '_options' => $snapshot],
    ['_id' => 2, '_product_id' => 0, '_options' => 'a:1:{s:7:"options";s:10:"discard me";}'],
    ['_id' => 3, '_product_id' => 0, '_options' => '{"options":"invalid"}'],
    ['_id' => 4, '_product_id' => 0, '_options' => null],
];
$enriched = $productData->enrich($page, ['product.name', ...$options]);
$check(array_column($enriched, '_id') === [1, 2, 3, 4], 'Enrichment changed the source rows.');
$check(array_column($enriched, 'product.name') === ['', '', '', ''], 'Missing products should have blank attributes.');
$check($enriched[0]['options.custom'] === "Engraving: 雪 < ✦\nFinish: Blue & Gold\nAmount: 0", 'Custom options changed.');
$check($enriched[0]['options.configurable'] === 'Size: Wide', 'Configurable selections changed.');
$check($enriched[0]['options.bundle'] === 'Kit: 2 × Pouch', 'Bundle selections changed.');
$check($enriched[0]['options.additional'] === 'Gift wrap: Paper', 'Additional options changed.');
foreach (array_slice($enriched, 1) as $row) {
    $check(array_intersect_key($row, array_flip($options)) === array_fill_keys($options, ''), 'Invalid snapshot leaked data.');
}

// Cover scoped EAV cases without having to seed or modify the Magento database.
$resolveStore = new ReflectionMethod(ProductData::class, 'storeValue');
$check($resolveStore->invoke($productData, [0 => 'Default', 2 => '雪'], 2) === '雪', 'Store override was ignored.');
$check($resolveStore->invoke($productData, [0 => 'Default', 2 => '雪'], 3) === 'Default', 'Default fallback failed.');
$check($resolveStore->invoke($productData, [0 => 'Default', 2 => ''], 2) === '', 'An explicit empty override was lost.');
$check($resolveStore->invoke($productData, [0 => 'Default', 2 => null], 2) === null, 'An explicit null override was lost.');
$resolveOption = new ReflectionMethod(ProductData::class, 'productValue');
$labels = [42 => [7 => [0 => 'Blue', 2 => 'Blau'], 8 => [0 => 'Gold']]];
$attribute = ['id' => 42, 'kind' => 'multiselect'];
$check(
    $resolveOption->invoke($productData, '7,9,8', $attribute, $labels, 2) === 'Blau, Gold',
    'Multiselect ignored option label fallback, selection order, or removed options.'
);

$entity = $metadata->getMetadata(ProductInterface::class);
$check($entity->getIdentifierField() === $entity->getLinkField(), 'The read-only fixture test requires an unversioned catalog.');
$storeTable = $resource->getTableName('store');
$storeId = (int) $connection->fetchOne($connection->select()->from($storeTable, ['store_id'])
    ->where('store_id > 0')->order('store_id')->limit(1));
$product = $connection->fetchRow($connection->select()->from($entity->getEntityTable(), ['entity_id', 'sku'])
    ->order('entity_id')->limit(1));
$check(is_array($product), 'The read-only fixture test requires an existing catalog product.');
$productId = (int) $product['entity_id'];
$varchar = $resource->getTableName(['catalog_product_entity', 'varchar']);
$readName = $connection->select()->from(['value' => $varchar], ['store_id', 'value'])
    ->joinInner(
        ['attribute' => $resource->getTableName('eav_attribute')],
        'attribute.attribute_id = value.attribute_id',
        []
    )
    ->where('attribute.attribute_code = ?', 'name')
    ->where('value.entity_id = ?', $productId)
    ->where('value.store_id IN (?)', array_unique([0, $storeId]));
$names = $connection->fetchPairs($readName);
$actual = $productData->enrich([
    ['_product_id' => $productId, '_store_id' => 0],
    ['_product_id' => $productId, '_store_id' => $storeId],
    ['_product_id' => $productId, '_store_id' => PHP_INT_MAX],
], ['product.entity_id', 'product.sku', 'product.name']);
$check(array_column($actual, 'product.entity_id') === array_fill(0, 3, (string) $productId), 'Product ID did not resolve.');
$check(array_column($actual, 'product.sku') === array_fill(0, 3, $product['sku']), 'Product SKU did not resolve.');
$expectedNames = [
    (string) ($names[0] ?? ''),
    array_key_exists($storeId, $names) ? (string) $names[$storeId] : (string) ($names[0] ?? ''),
    (string) ($names[0] ?? ''),
];
$check(array_column($actual, 'product.name') === $expectedNames, 'Product name did not honor store view fallback.');

$absentId = (int) $connection->fetchOne($connection->select()->from($entity->getEntityTable(), ['entity_id'])
    ->order('entity_id DESC')->limit(1)) + 1;
$absent = $productData->enrich([['_product_id' => $absentId, '_store_id' => $storeId, '_options' => $snapshot]], [
    'product.name', 'product.sku', 'options.configurable',
]);
$check($absent[0]['product.name'] === '' && $absent[0]['product.sku'] === '', 'An absent product supplied catalog values.');
$check($absent[0]['options.configurable'] === 'Size: Wide', 'An absent product suppressed its purchase snapshot.');

// Count page-level reads after metadata is warm. A populated store may have different backend types.
$profiler = $connection->getProfiler();
$enabled = $profiler->getEnabled();
$profiler->setEnabled(true);
try {
    $counts = [];
    foreach ([1, 500] as $size) {
        $page = array_fill(0, $size, ['_product_id' => $productId, '_store_id' => $storeId, '_options' => $snapshot]);
        $before = $profiler->getTotalNumQueries();
        $result = $productData->enrich($page, array_keys($fields));
        $counts[$size] = $profiler->getTotalNumQueries() - $before;
        $check(count($result) === $size && $result[0]['product.sku'] === $result[$size - 1]['product.sku'], 'Inconsistent page.');
    }
    $check($counts[1] > 0 && $counts[1] === $counts[500], 'Product query count grew with the number of repeated lines.');
    printf("Product enrichment used %d queries for one line and %d for 500 lines of the same product.\n", $counts[1], $counts[500]);
} finally {
    $profiler->setEnabled($enabled);
}

fwrite(STDOUT, "Product data smoke test passed.\n");
