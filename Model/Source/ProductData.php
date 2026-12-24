<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Source;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Eav\Model\Entity\Attribute\Source\Boolean;
use Magento\Eav\Model\Entity\Attribute\Source\Table;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Exception\LocalizedException;

final class ProductData
{
    private const PRODUCT_TABLE = 'catalog_product_entity';
    private const STATIC_FIELDS = [
        'product.entity_id' => ['entity_id', 'Current product ID'],
        'product.sku' => ['sku', 'Current product SKU'],
        'product.type_id' => ['type_id', 'Current product type'],
        'product.attribute_set_id' => ['attribute_set_id', 'Current product attribute set ID'],
    ];
    private const CATALOG_ATTRIBUTES = [
        'name', 'description', 'short_description', 'weight', 'price', 'special_price', 'url_key', 'color',
        'manufacturer',
    ];
    private const SCALAR_INPUTS = ['text', 'textarea', 'date', 'datetime', 'price', 'weight'];
    private const BACKENDS = ['int', 'varchar', 'text', 'decimal', 'datetime'];
    private const OPTION_FIELDS = [
        'options.custom' => ['options', 'Purchased custom options'],
        'options.configurable' => ['attributes_info', 'Purchased configurable selections'],
        'options.bundle' => ['bundle_options', 'Purchased bundle selections'],
        'options.additional' => ['additional_options', 'Purchased additional options'],
    ];
    private const CUSTOM_TYPES = ['field', 'area', 'drop_down', 'radio', 'checkbox', 'multiple', 'date', 'date_time', 'time'];
    private const SELECT_TYPES = ['drop_down', 'radio', 'checkbox', 'multiple'];

    private ?array $attributes = null;
    private ?array $productIdentity = null;
    private ?int $liveVersion = null;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly MetadataPool $metadata,
        private readonly ProductVersion $version
    ) {
    }

    public function beginRead(): void
    {
        $this->liveVersion = null;
    }

    /** @return array<string, string> */
    public function fields(): array
    {
        $fields = [];
        foreach (self::STATIC_FIELDS as $key => [, $label]) {
            $fields[$key] = $label;
        }
        foreach ($this->attributes() as $key => $attribute) {
            $fields[$key] = 'Current product ' . $attribute['label'];
        }
        foreach (self::OPTION_FIELDS as $key => [, $label]) {
            $fields[$key] = $label;
        }
        return $fields;
    }

    /** @param string[] $keys Qualified fields required for the current page. */
    public function enrich(array $page, array $keys): array
    {
        if ($page === [] || $keys === []) {
            return $page;
        }

        $wanted = array_fill_keys($keys, true);
        $options = array_intersect_key(self::OPTION_FIELDS, $wanted);
        $productKeys = array_filter($keys, static fn (string $key): bool => str_starts_with($key, 'product.'));
        if ($productKeys !== []) {
            $page = $this->enrichProducts($page, array_fill_keys($productKeys, true));
        }
        if ($options !== []) {
            foreach ($page as &$row) {
                $raw = $row['_options'] ?? null;
                $snapshot = is_string($raw) ? json_decode($raw, true, 64) : null;
                foreach ($options as $key => [$section]) {
                    $entries = is_array($snapshot) ? ($snapshot[$section] ?? []) : [];
                    $row[$key] = is_array($entries) ? $this->describeOptions($entries, $section) : '';
                }
            }
        }

        return $page;
    }

    private function attributes(): array
    {
        if ($this->attributes !== null) {
            return $this->attributes;
        }
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['attribute' => $this->resource->getTableName('eav_attribute')], [
                'attribute_id', 'attribute_code', 'backend_type', 'backend_table', 'frontend_input',
                'frontend_label', 'source_model',
            ])
            ->joinInner(
                ['type' => $this->resource->getTableName('eav_entity_type')],
                'type.entity_type_id = attribute.entity_type_id',
                []
            )
            ->joinInner(
                ['catalog' => $this->resource->getTableName('catalog_eav_attribute')],
                'catalog.attribute_id = attribute.attribute_id',
                ['is_global']
            )
            ->where('type.entity_type_code = ?', 'catalog_product')
            ->where(
                '(' . $connection->quoteInto('attribute.attribute_code IN (?)', self::CATALOG_ATTRIBUTES)
                . ' OR (attribute.is_user_defined = 1 AND catalog.is_visible = 1))'
            )
            ->order('attribute.attribute_code');

        $attributes = [];
        foreach ($connection->fetchAll($select) as $attribute) {
            $code = $attribute['attribute_code'];
            $input = $attribute['frontend_input'];
            $source = ltrim((string) $attribute['source_model'], '\\');
            if (
                !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code)
                || preg_match('/password|secret|token|cc_number|card_number|encrypted|^cost$/', $code)
                || !in_array($attribute['backend_type'], self::BACKENDS, true)
                || trim((string) $attribute['backend_table']) !== ''
            ) {
                continue;
            }
            $kind = match (true) {
                in_array($input, self::SCALAR_INPUTS, true) && $source === '' => 'scalar',
                $input === 'boolean' && in_array($source, ['', Boolean::class], true) => 'boolean',
                in_array($input, ['select', 'multiselect'], true) && in_array($source, ['', Table::class], true) => $input,
                default => null,
            };
            if ($kind === null) {
                continue;
            }
            $label = trim((string) $attribute['frontend_label']);
            $attributes['product.' . $code] = [
                'id' => (int) $attribute['attribute_id'],
                'backend' => $attribute['backend_type'],
                'global' => (int) $attribute['is_global'] === 1,
                'kind' => $kind,
                'label' => $code === 'name' ? 'name' : ($label !== '' ? $label : $code),
            ];
        }

        return $this->attributes = $attributes;
    }

    private function enrichProducts(array $page, array $wanted): array
    {
        $static = array_intersect_key(self::STATIC_FIELDS, $wanted);
        $attributes = array_intersect_key($this->attributes(), $wanted);
        $productStores = [];
        $stores = [0 => true];
        foreach ($page as $row) {
            $productId = (int) ($row['_product_id'] ?? 0);
            if ($productId > 0) {
                $storeId = max(0, (int) ($row['_store_id'] ?? 0));
                $productStores[$storeId][$productId] = true;
                $stores[$storeId] = true;
            }
        }

        $products = $productStores === [] ? [] : $this->loadProducts($productStores, $static);
        $values = [];
        $labels = [];
        if ($products !== [] && $attributes !== []) {
            $productLinks = array_column($products, '_link_id', '_catalog_id');
            $values = $this->loadValues($this->productIdentity['link'], $productLinks, $productStores, $attributes);
            $labels = $this->loadLabels($values, array_keys($stores), $attributes);
        }

        foreach ($page as &$row) {
            $productId = (int) ($row['_product_id'] ?? 0);
            $storeId = max(0, (int) ($row['_store_id'] ?? 0));
            foreach ($static as $key => [$column]) {
                $row[$key] = (string) ($products[$productId][$column] ?? '');
            }
            foreach ($attributes as $key => $attribute) {
                $attributeValues = $values[$productId][$attribute['id']] ?? [];
                $value = $this->storeValue($attributeValues, $attribute['global'] ? 0 : $storeId);
                $row[$key] = $this->productValue($value, $attribute, $labels, $storeId);
            }
        }

        return $page;
    }

    private function loadProducts(array $productStores, array $static): array
    {
        $identity = $this->productIdentity ??= $this->resolveProductIdentity();
        $version = null;
        if ($identity['identifier'] !== $identity['link']) {
            $version = $identity['versioned'] ? ($this->liveVersion ??= $this->version->getLiveVersionId()) : null;
            if ($version === null) {
                throw new LocalizedException(__('The live catalog version could not be resolved. Verify Content Staging before retrying.'));
            }
        }

        $columns = ['_catalog_id' => $identity['identifier'], '_link_id' => $identity['link']];
        foreach ($static as [$column]) {
            $columns[] = $column;
        }
        $productIds = [];
        foreach ($productStores as $storeProducts) {
            $productIds += $storeProducts;
        }
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from($identity['table'], $columns)
            ->where($connection->quoteIdentifier($identity['identifier']) . ' IN (?)', array_keys($productIds));
        if ($version !== null) {
            $select->where('created_in <= ?', $version)->where('updated_in > ?', $version);
        }

        $products = [];
        foreach ($connection->fetchAll($select) as $product) {
            $productId = (int) $product['_catalog_id'];
            if (isset($products[$productId])) {
                throw new LocalizedException(__('Multiple active catalog rows for product ID %1.', $productId));
            }
            $products[$productId] = $product;
        }
        return $products;
    }

    private function resolveProductIdentity(): array
    {
        $metadata = $this->metadata->getMetadata(ProductInterface::class);
        $table = $metadata->getEntityTable();
        $identifier = $metadata->getIdentifierField();
        $link = $metadata->getLinkField();
        $columns = $link !== $identifier ? $this->resource->getConnection()->describeTable($table) : [];
        return [
            'table' => $table,
            'identifier' => $identifier,
            'link' => $link,
            'versioned' => isset($columns['created_in'], $columns['updated_in']),
        ];
    }

    private function loadValues(string $link, array $productLinks, array $productStores, array $attributes): array
    {
        $connection = $this->resource->getConnection();
        $linkColumn = $connection->quoteIdentifier($link);
        $productIdsByLink = array_flip($productLinks);
        $storeConditions = ['store_id = 0'];
        foreach ($productStores as $storeId => $storeProducts) {
            $ids = array_values(array_intersect_key($productLinks, $storeProducts));
            if ($storeId > 0 && $ids !== []) {
                $storeConditions[] = '(' . $connection->quoteInto('store_id = ?', $storeId)
                    . ' AND ' . $connection->quoteInto("$linkColumn IN (?)", $ids) . ')';
            }
        }
        $backends = [];
        foreach ($attributes as $attribute) {
            $backends[$attribute['backend']][] = $attribute['id'];
        }
        $values = [];
        foreach ($backends as $type => $attributeIds) {
            $select = $connection->select()
                ->from($this->resource->getTableName([self::PRODUCT_TABLE, $type]), [
                    '_link_id' => $link, 'attribute_id', 'store_id', 'value',
                ])
                ->where("$linkColumn IN (?)", array_keys($productIdsByLink))
                ->where('attribute_id IN (?)', $attributeIds)
                ->where(implode(' OR ', $storeConditions));
            foreach ($connection->fetchAll($select) as $value) {
                $productId = $productIdsByLink[(int) $value['_link_id']];
                $values[$productId][(int) $value['attribute_id']][(int) $value['store_id']]
                    = $value['value'] === null ? null : (string) $value['value'];
            }
        }
        return $values;
    }

    private function loadLabels(array $values, array $stores, array $attributes): array
    {
        $selectAttributes = [];
        foreach ($attributes as $attribute) {
            if (in_array($attribute['kind'], ['select', 'multiselect'], true)) {
                $selectAttributes[$attribute['id']] = true;
            }
        }
        $optionIds = [];
        foreach ($values as $productValues) {
            foreach (array_intersect_key($productValues, $selectAttributes) as $scopedValues) {
                foreach ($scopedValues as $value) {
                    foreach (explode(',', $value ?? '') as $id) {
                        if ($id !== '' && ctype_digit($id)) {
                            $optionIds[(int) $id] = true;
                        }
                    }
                }
            }
        }
        if ($optionIds === []) {
            return [];
        }

        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from(['attribute_option' => $this->resource->getTableName('eav_attribute_option')], [
                'attribute_id', 'option_id',
            ])
            ->joinInner(
                ['label' => $this->resource->getTableName('eav_attribute_option_value')],
                'label.option_id = attribute_option.option_id',
                ['store_id', 'value']
            )
            ->where('attribute_option.option_id IN (?)', array_keys($optionIds))
            ->where('label.store_id IN (?)', $stores);
        $labels = [];
        foreach ($connection->fetchAll($select) as $label) {
            $labels[(int) $label['attribute_id']][(int) $label['option_id']][(int) $label['store_id']] = $label['value'];
        }
        return $labels;
    }

    private function storeValue(array $values, int $storeId): ?string
    {
        return array_key_exists($storeId, $values) ? $values[$storeId] : ($values[0] ?? null);
    }

    private function productValue(?string $value, array $attribute, array $labels, int $storeId): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if ($attribute['kind'] === 'scalar') {
            return $value;
        }
        if ($attribute['kind'] === 'boolean') {
            return match ($value) {
                '0' => (string) __('No'),
                '1' => (string) __('Yes'),
                default => '',
            };
        }

        $ids = $attribute['kind'] === 'select' ? [$value] : explode(',', $value);
        $display = [];
        foreach ($ids as $id) {
            $title = $this->storeValue($labels[$attribute['id']][(int) $id] ?? [], $storeId);
            if (ctype_digit($id) && $title !== null && $title !== '') {
                $display[] = $title;
            }
        }
        return implode(', ', $display);
    }

    private function describeOptions(array $entries, string $section): string
    {
        $display = [];
        foreach ($entries as $entry) {
            $type = is_array($entry) ? ($entry['option_type'] ?? '') : '';
            if (
                !is_array($entry) || !is_string($entry['label'] ?? null) || trim($entry['label']) === ''
                || !is_string($type) || strtolower($type) === 'file'
                || !empty($entry['custom_view'])
            ) {
                continue;
            }
            if ($section === 'options' && !in_array($type, self::CUSTOM_TYPES, true)) {
                continue;
            }
            $value = $entry['print_value'] ?? $entry['value'] ?? null;
            if ($section === 'bundle_options') {
                $value = is_array($entry['value'] ?? null) ? $this->describeBundle($entry['value']) : '';
            }
            if (!is_string($value) && !is_int($value) && !is_float($value)) {
                continue;
            }
            $value = (string) $value;
            if ($section === 'options' && in_array($type, self::SELECT_TYPES, true)) {
                $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            if ($value !== '') {
                $display[] = $entry['label'] . ': ' . $value;
            }
        }
        return implode("\n", $display);
    }

    private function describeBundle(array $selections): string
    {
        $display = [];
        foreach ($selections as $selection) {
            if (!is_array($selection) || !is_string($selection['title'] ?? null) || $selection['title'] === '') {
                continue;
            }
            $qty = $selection['qty'] ?? null;
            $display[] = is_numeric($qty) ? $qty . ' × ' . $selection['title'] : $selection['title'];
        }
        return implode(', ', $display);
    }
}
