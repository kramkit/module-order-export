<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\Source\ProductData;
use KramKit\OrderExport\Model\Source\ProductVersion;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$root = isset($argv[1]) ? realpath($argv[1]) : false;
if ($root === false || !is_file($root . '/app/bootstrap.php') || ($argv[2] ?? '') !== '--isolated-test') {
    fwrite(STDERR, "Run php Test/VersionedProductTest.php /path/to/local/magento --isolated-test\n");
    exit(2);
}

chdir($root);
require $root . '/app/bootstrap.php';
require_once __DIR__ . '/../Model/Source/ProductData.php';
require_once __DIR__ . '/../Model/Source/ProductVersion.php';

$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$resource = $objects->get(ResourceConnection::class);
$connection = $resource->getConnection();
$connection->disallowDdlCache();

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$modules = new class () extends Manager {
    public bool $enabled = true;

    public function __construct()
    {
    }

    public function isEnabled($moduleName): bool
    {
        return $this->enabled && $moduleName === 'Magento_Staging';
    }
};
$staging = new class () implements ObjectManagerInterface {
    public mixed $version = '200';
    public int $calls = 0;

    public function create($type, array $arguments = [])
    {
        if ($type !== 'Magento\Staging\Model\Update\VersionHistory' || $this->version instanceof Throwable) {
            throw new RuntimeException('Live version service is unavailable.');
        }
        ++$this->calls;
        return $this;
    }

    public function get($type)
    {
        throw new LogicException('Expected a new version history for the export.');
    }

    public function configure(array $configuration): void
    {
        throw new LogicException('The staging fixture does not accept configuration.');
    }

    public function getCurrentId(): mixed
    {
        return $this->version;
    }
};

$prefix = 'fixture_' . bin2hex(random_bytes(6)) . '_';
$tables = [];
$create = static function (string $logical, string $columns) use ($connection, $resource, $prefix, &$tables): string {
    $name = $prefix . $logical;
    $quoted = $connection->quoteIdentifier($name);
    $connection->query("CREATE TEMPORARY TABLE $quoted ($columns) DEFAULT CHARSET=utf8mb4");
    $tables[] = $quoted;
    $resource->setMappedTableName($logical, $name);
    return $name;
};

try {
    $products = $create(
        'catalog_product_entity',
        "row_id INT PRIMARY KEY, entity_id INT NOT NULL, created_in INT NOT NULL, updated_in INT NOT NULL,
        sku VARCHAR(64) NOT NULL, type_id VARCHAR(32) NOT NULL DEFAULT 'simple',
        attribute_set_id INT NOT NULL DEFAULT 4, UNIQUE KEY (entity_id, created_in)"
    );
    $varchar = $create(
        'catalog_product_entity_varchar',
        'row_id INT NOT NULL, attribute_id INT NOT NULL, store_id INT NOT NULL, value VARCHAR(255) NULL,
        PRIMARY KEY (row_id, attribute_id, store_id)'
    );
    $ints = $create(
        'catalog_product_entity_int',
        'row_id INT NOT NULL, attribute_id INT NOT NULL, store_id INT NOT NULL, value INT NULL,
        PRIMARY KEY (row_id, attribute_id, store_id)'
    );
    $attributes = $create(
        'eav_attribute',
        'attribute_id INT PRIMARY KEY, entity_type_id INT NOT NULL DEFAULT 4, attribute_code VARCHAR(64) NOT NULL,
        backend_type VARCHAR(16) NOT NULL, backend_table VARCHAR(64) NULL, frontend_input VARCHAR(32) NOT NULL,
        frontend_label VARCHAR(64) NOT NULL, source_model VARCHAR(128) NULL, is_user_defined TINYINT NOT NULL DEFAULT 1'
    );
    $types = $create('eav_entity_type', 'entity_type_id INT PRIMARY KEY, entity_type_code VARCHAR(32) NOT NULL');
    $catalog = $create(
        'catalog_eav_attribute',
        'attribute_id INT PRIMARY KEY, is_global TINYINT NOT NULL, is_visible TINYINT NOT NULL DEFAULT 1'
    );
    $options = $create('eav_attribute_option', 'option_id INT PRIMARY KEY, attribute_id INT NOT NULL');
    $labels = $create(
        'eav_attribute_option_value',
        'option_id INT NOT NULL, store_id INT NOT NULL, value VARCHAR(255) NULL, PRIMARY KEY (option_id, store_id)'
    );

    $connection->insert($types, ['entity_type_id' => 4, 'entity_type_code' => 'catalog_product']);
    $connection->insertArray($attributes, ['attribute_id', 'attribute_code', 'backend_type', 'frontend_input', 'frontend_label'], [
        [1, 'name', 'varchar', 'text', 'Name'],
        [2, 'color', 'int', 'select', 'Color'],
        [3, 'catalog_finish', 'varchar', 'text', 'Finish'],
        [4, 'catalog_detail', 'varchar', 'text', 'Detail'],
    ]);
    $connection->insertArray($catalog, ['attribute_id', 'is_global'], [[1, 0], [2, 1], [3, 1], [4, 0]]);
    $connection->insertArray($options, ['option_id', 'attribute_id'], [[5, 2], [6, 2], [7, 2]]);
    $connection->insertArray($labels, ['option_id', 'store_id', 'value'], [
        [5, 0, 'Slate'], [6, 0, 'Blue'], [6, 2, 'Blå'], [7, 0, 'Amber'],
    ]);
    $connection->insertArray($products, ['row_id', 'entity_id', 'created_in', 'updated_in', 'sku'], [
        [21, 100, 1, 200, 'OLD'],
        [22, 100, 200, 300, 'LIVE'],
        [23, 100, 300, 2147483647, 'LATER'],
        [100, 101, 1, 2147483647, 'OTHER'],
        [25, 102, 300, 2147483647, 'FUTURE-ONLY'],
        [26, 103, 1, 200, 'EXPIRED'],
        [27, 105, 1, 300, 'OVERLAP-A'],
        [28, 105, 150, 400, 'OVERLAP-B'],
    ]);
    $connection->insertArray($varchar, ['row_id', 'attribute_id', 'store_id', 'value'], [
        [21, 1, 0, 'Former name'], [21, 4, 0, 'Former detail'],
        [22, 1, 0, 'Current name'], [22, 1, 2, '雪'], [22, 1, 3, ''],
        [22, 3, 0, 'Matte'], [22, 3, 2, 'Wrong scope'],
        [22, 4, 0, 'Current detail'], [22, 4, 3, null],
        [23, 1, 0, 'Scheduled name'], [23, 1, 2, 'Scheduled translation'],
        [100, 1, 0, 'Another product'], [100, 1, 2, 'Another translation'],
        [25, 1, 0, 'Future only'], [26, 1, 0, 'Expired only'],
    ]);
    $connection->insertArray($ints, ['row_id', 'attribute_id', 'store_id', 'value'], [
        [21, 2, 0, 5], [22, 2, 0, 6], [22, 2, 2, 7], [23, 2, 0, 7],
    ]);

    $metadata = $objects->get(MetadataPool::class);
    $entity = $metadata->getMetadata(ProductInterface::class);
    $check($entity->getEntityTable() === $products, 'Product metadata did not use the isolated table.');
    $check($entity->getIdentifierField() === 'entity_id' && $entity->getLinkField() === 'row_id', 'Product identity fixture is invalid.');
    $data = new ProductData($resource, $metadata, new ProductVersion($modules, $staging));
    $snapshot = '{"attributes_info":[{"label":"Color","value":"Slate at purchase"}]}';
    $line = static fn (int $id, int $store): array => [
        '_product_id' => $id,
        '_store_id' => $store,
        '_options' => $snapshot,
        'item.sku' => 'PURCHASED',
    ];
    $catalogFields = [
        'product.entity_id', 'product.sku', 'product.type_id', 'product.attribute_set_id',
        'product.name', 'product.color', 'product.catalog_finish', 'product.catalog_detail',
    ];
    $fields = [...$catalogFields, 'options.configurable'];

    $data->beginRead();
    $data->enrich([$line(100, 2)], ['options.configurable']);
    $data->enrich([$line(0, 2)], $fields);
    $check($staging->calls === 0, 'Version resolved before a catalog lookup was required.');

    $page = $data->enrich([
        $line(100, 0), $line(100, 2), $line(100, 3), $line(100, 4), $line(101, 2),
        $line(102, 0), $line(103, 0), $line(104, 0),
    ], $fields);
    $check($staging->calls === 1, 'Version did not resolve once for the page.');
    $check(array_column($page, 'product.entity_id') === ['100', '100', '100', '100', '101', '', '', ''], 'Export did not retain the public product IDs.');
    $check(array_column($page, 'product.sku') === ['LIVE', 'LIVE', 'LIVE', 'LIVE', 'OTHER', '', '', ''], 'Version bounds or static fields are incorrect.');
    $check($page[1]['product.type_id'] === 'simple' && $page[1]['product.attribute_set_id'] === '4', 'Static product metadata changed.');
    $check(array_column($page, 'product.name') === ['Current name', '雪', '', 'Current name', 'Another translation', '', '', ''], 'Scoped names used the wrong row or fallback.');
    $check(array_column($page, 'product.color') === ['Blue', 'Blå', 'Blue', 'Blue', '', '', '', ''], 'Option labels did not use the active value and the order store.');
    $check($page[1]['product.catalog_finish'] === 'Matte', 'A store override replaced a global attribute.');
    $check($page[2]['product.catalog_detail'] === '', 'An explicit null store override did not remain empty.');
    $check(array_column($page, 'item.sku') === array_fill(0, 8, 'PURCHASED'), 'Catalog enrichment changed the purchased SKU.');
    $check(array_column($page, 'options.configurable') === array_fill(0, 8, 'Color: Slate at purchase'), 'Catalog enrichment changed a purchase snapshot.');

    $staging->version = 300;
    $pinned = $data->enrich([$line(100, 2)], $fields)[0];
    $check($pinned['product.name'] === '雪' && $staging->calls === 1, 'The same export used more than one live version.');
    $data->beginRead();
    $next = $data->enrich([$line(100, 2)], $fields)[0];
    $check($next['product.sku'] === 'LATER' && $next['product.name'] === 'Scheduled translation', 'New export did not select the version beginning at its live boundary.');
    $check($next['product.catalog_detail'] === '', 'New version inherited an attribute from an expired row.');
    $check($staging->calls === 2, 'The new export did not resolve the live version once.');

    $staging->version = 199;
    $data->beginRead();
    $previous = $data->enrich([$line(100, 2)], $fields)[0];
    $check($previous['product.sku'] === 'OLD' && $previous['product.name'] === 'Former name', 'The previous version did not resolve before the boundary.');

    $staging->version = 200;
    $data->beginRead();
    try {
        $data->enrich([$line(105, 0)], $fields);
        throw new LogicException('Overlapping active versions were accepted.');
    } catch (LocalizedException $exception) {
        $check(str_contains($exception->getMessage(), 'product ID 105'), 'Unexpected error for overlapping versions.');
    }

    foreach ([null, 0, 'invalid', true, new RuntimeException('fixture failure')] as $invalid) {
        $staging->version = $invalid;
        $data->beginRead();
        try {
            $data->enrich([$line(100, 2)], $fields);
            throw new LogicException('An unresolved live version did not stop the export.');
        } catch (LocalizedException $exception) {
            $check(str_contains($exception->getMessage(), 'Verify Content Staging'), 'Missing guidance for unresolved staging.');
        }

        $before = $staging->calls;
        $purchased = $data->enrich([$line(100, 2)], ['options.configurable'])[0];
        $check($purchased['options.configurable'] === 'Color: Slate at purchase', 'Unresolved catalog version suppressed the purchase snapshot.');
        $check($staging->calls === $before, 'Snapshot-only export looked up the live catalog version.');
    }

    $modules->enabled = false;
    $before = $staging->calls;
    $data->beginRead();
    try {
        $data->enrich([$line(100, 2)], $fields);
        throw new LogicException('A versioned catalog with disabled staging did not stop the export.');
    } catch (LocalizedException $exception) {
        $check($staging->calls === $before, 'Disabled staging resolved a Commerce-only service.');
    }
} finally {
    foreach (array_reverse($tables) as $table) {
        $connection->query("DROP TEMPORARY TABLE IF EXISTS $table");
    }
}

fwrite(STDOUT, "Versioned product data test passed.\n");
