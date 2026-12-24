<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Source;

use KramKit\OrderExport\Model\Pattern;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;

final class Reader
{
    private const PAGE_SIZE = 500;
    private const TABLES = [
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
    private const PARENT_DOCUMENT = [
        'invoice_item' => 'invoice',
        'shipment_item' => 'shipment',
        'creditmemo_item' => 'creditmemo',
        'track' => 'shipment',
    ];
    private const COMPARISONS = [
        'eq' => '=',
        'neq' => '<>',
        'gt' => '>',
        'gte' => '>=',
        'lt' => '<',
        'lte' => '<=',
    ];

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Catalog $catalog,
        private readonly ProductData $products
    ) {
    }

    public function beginRead(): void
    {
        $this->products->beginRead();
    }

    /**
     * Read a validated profile in source ID order.
     *
     * @param array $profile Validated export profile
     * @param int[] $orderIds Optional order entity IDs
     * @param int $maxId Inclusive source ID bound, or zero for an unbounded export
     * @param int[] $parentIds Optional invoice, shipment or credit memo IDs for related lines
     * @return \Generator<int, array<string, int|float|string|null>>
     */
    public function rows(array $profile, array $orderIds = [], int $maxId = 0, array $parentIds = []): \Generator
    {
        $entity = $profile['entity'];
        $table = $this->table($entity);
        $available = $this->catalog->fields($entity);
        $connection = $this->resource->getConnection();
        $select = $connection->select()->from([$entity => $table], []);
        $sourceId = $this->fieldSql($entity . '.' . $this->idColumn($entity));
        $order = $this->fieldSql('order.entity_id');
        $orderId = $order;

        $columns = ['_id' => new \Zend_Db_Expr($sourceId)];
        $needed = $computed = $checks = [];
        $publicKeys = [];
        foreach ($profile['columns'] as $column) {
            $field = $column['field'];
            if ($field === '@constant') {
                continue;
            }
            $fields = $field === '@template' ? Pattern::references($column['template']) : [$field];
            foreach ($fields as $key) {
                $publicKeys[$key] = true;
            }
        }
        foreach ($publicKeys as $field => $_) {
            if ($this->extra($field, $available, $computed)) {
                continue;
            }
            $columns[$field] = new \Zend_Db_Expr($this->requireField($field, $available, $needed));
        }
        $bind = ['last_id' => 0];
        $groups = [['match' => $profile['match'], 'filters' => $profile['filters']], ...($profile['groups'] ?? [])];
        foreach ($groups as $i => $group) {
            $sql = $after = [];
            $any = $group['match'] === 'any';
            foreach ($group['filters'] as $filter) {
                if ($this->extra($filter['field'], $available, $computed)) {
                    $after[] = $filter;
                    continue;
                }
                $field = $this->requireField($filter['field'], $available, $needed);
                $sql[] = $this->filterSql($field, $filter['operator'], (string) $filter['value'], $bind);
            }
            $expression = implode($any ? ' OR ' : ' AND ', $sql);
            if ($sql && $after && $any) {
                // In a mixed OR group, a catalog match can still qualify a row rejected by SQL.
                $columns['_match' . $i] = new \Zend_Db_Expr('(' . $expression . ')');
            } elseif ($sql) {
                $select->where($expression);
            }
            if ($after) {
                $checks[$i] = [$any, $after];
            }
        }
        if ($computed) {
            $needed['item'] = true;
            if (in_array('product', $computed, true)) {
                $needed['order'] = true;
                $columns['_product_id'] = new \Zend_Db_Expr($this->fieldSql('item.product_id'));
                $columns['_store_id'] = new \Zend_Db_Expr($this->fieldSql('order.store_id'));
            }
            if (in_array('options', $computed, true)) {
                $columns['_options'] = new \Zend_Db_Expr($this->fieldSql('item.product_options'));
            }
        }
        if (!empty($profile['store_ids'])) {
            $needed['order'] = true;
            $select->where($this->fieldSql('order.store_id') . ' IN (?)', array_map('intval', $profile['store_ids']));
        }
        if ($parentIds) {
            if (!isset(self::PARENT_DOCUMENT[$entity])) {
                throw new \InvalidArgumentException('This source cannot be scoped by document ID.');
            }
            $parentKey = $this->fieldSql($entity . '.parent_id');
            $columns['_parent_id'] = new \Zend_Db_Expr($parentKey);
            $select->where($parentKey . ' IN (?)', array_map('intval', $parentIds));
        }
        $days = (int) $profile['days'];
        $itemScope = in_array($entity, ['item', 'invoice_item', 'shipment_item', 'creditmemo_item'], true)
            ? $profile['items']
            : 'all';
        $needsOrder = $days > 0 || $orderIds !== [] || array_intersect_key(
            $needed,
            array_flip(['order', 'shipping', 'billing', 'payment', 'store'])
        ) !== [];
        if ($entity !== 'order') {
            $parent = self::PARENT_DOCUMENT[$entity] ?? $entity;
            if ($parent !== $entity) {
                $select->joinInner(
                    [$parent => $this->table($parent)],
                    $this->fieldSql($parent . '.entity_id') . ' = ' . $this->fieldSql($entity . '.parent_id'),
                    []
                );
            }
            $orderId = $this->fieldSql($parent . '.order_id');
            if ($needsOrder) {
                $select->joinInner(['order' => $this->table('order')], "$order = $orderId", []);
                $orderId = $order;
            }
        }
        if ($entity !== 'item' && (isset($needed['item']) || $itemScope !== 'all')) {
            $select->joinLeft(
                ['item' => $this->table('item')],
                sprintf(
                    '%s = %s AND %s = %s',
                    $this->fieldSql('item.item_id'),
                    $this->fieldSql($entity . '.order_item_id'),
                    $this->fieldSql('item.order_id'),
                    $orderId
                ),
                []
            );
        }
        $this->joinOrderDetails($select, $needed);
        $this->applyItemScope($select, $itemScope, $orderId);

        if ($orderIds !== []) {
            $select->where("$orderId IN (?)", array_values(array_unique(array_map('intval', $orderIds))));
        }
        if ($days > 0) {
            $bind['created_since'] = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                ->sub(new \DateInterval('P' . $days . 'D'))
                ->format('Y-m-d H:i:s');
            $select->where($this->fieldSql('order.created_at') . ' >= :created_since');
        }
        if ($maxId > 0) {
            $bind['max_id'] = $maxId;
            $select->where("$sourceId <= :max_id");
        }
        if (in_array($profile['mode'], ['new', 'changed'], true) && (int) ($profile['id'] ?? 0) > 0) {
            $bind['profile_id'] = (int) $profile['id'];
            $bind['mark_entity'] = $entity;
            $select->joinLeft(
                ['mark' => $this->resource->getTableName('kramkit_export_mark')],
                "mark.profile_id = :profile_id AND mark.entity = :mark_entity AND mark.source_id = $sourceId",
                []
            );
            if ($profile['mode'] === 'new') {
                $select->where('mark.source_id IS NULL');
            } else {
                $columns['_previous'] = new \Zend_Db_Expr('mark.fingerprint');
            }
        }

        $batch = max(1, min(2000, (int)($profile['batch_size'] ?? self::PAGE_SIZE)));
        $columns['_order_id'] = new \Zend_Db_Expr($orderId);
        $select->columns($columns)
            ->where("$sourceId > :last_id")
            ->order(new \Zend_Db_Expr("$sourceId ASC"))
            ->limit($batch);

        do {
            $page = $connection->fetchAll($select, $bind);
            if ($computed && $page) {
                $page = $this->products->enrich($page, array_keys($computed));
            }
            foreach ($page as $row) {
                // Advance even if every record on the page fails a computed condition.
                $bind['last_id'] = $row['_id'] = (int) $row['_id'];
                $row['_order_id'] = (int) $row['_order_id'];
                if ($computed) {
                    if (!$this->matches($checks, $row)) {
                        continue;
                    }
                    $public = ['_id' => $row['_id']];
                    foreach ($publicKeys as $key => $_) {
                        $public[$key] = $row[$key] ?? '';
                    }
                    foreach (['_order_id', '_parent_id', '_previous'] as $key) {
                        if (array_key_exists($key, $row)) {
                            $public[$key] = $row[$key];
                        }
                    }
                    $row = $public;
                }
                yield $row;
            }
        } while (count($page) === $batch);
    }

    private function extra(string $field, array $available, array &$computed): bool
    {
        if (!str_starts_with($field, 'product.') && !str_starts_with($field, 'options.')) {
            return false;
        }
        if (!isset($available[$field])) {
            throw new \InvalidArgumentException('Unknown catalog or option field.');
        }
        $computed[$field] = explode('.', $field, 2)[0];
        return true;
    }

    private function matches(array $checks, array $row): bool
    {
        foreach ($checks as $index => [$any, $rules]) {
            if ($any && !empty($row['_match' . $index])) {
                continue;
            }
            foreach ($rules as $rule) {
                $match = $this->compare((string)($row[$rule['field']] ?? ''), $rule['operator'], $rule['value']);
                if ($any && $match) {
                    continue 2;
                }
                if (!$any && !$match) {
                    return false;
                }
            }
            if ($any) {
                return false;
            }
        }
        return true;
    }

    private function compare(string $actual, string $op, string $expected): bool
    {
        $a = mb_strtolower($actual);
        $b = mb_strtolower($expected);
        $cmp = preg_match('/^-?\d+(?:\.\d+)?$/D', $a) && preg_match('/^-?\d+(?:\.\d+)?$/D', $b)
            ? bccomp($a, $b, 12) : strcmp($a, $b);
        return match ($op) {
            'eq' => $a === $b, 'neq' => $a !== $b,
            'empty' => $a === '', 'notempty' => $a !== '',
            'in', 'nin' => in_array($a, array_map('trim', explode(',', $b)), true) === ($op === 'in'),
            'contains' => str_contains($a, $b), 'starts' => str_starts_with($a, $b),
            'gt' => $a !== '' && $cmp > 0, 'gte' => $a !== '' && $cmp >= 0,
            'lt' => $a !== '' && $cmp < 0, 'lte' => $a !== '' && $cmp <= 0,
            default => throw new \InvalidArgumentException('Unsupported product comparison.')
        };
    }

    public function maxId(string $entity): int
    {
        $connection = $this->resource->getConnection();
        $table = $this->table($entity);
        $column = $connection->quoteIdentifier($this->idColumn($entity));
        $select = $connection->select()->from($table, [new \Zend_Db_Expr("MAX($column)")]);

        return (int) $connection->fetchOne($select);
    }

    private function joinOrderDetails(Select $select, array $needed): void
    {
        foreach (['shipping', 'billing'] as $type) {
            if (isset($needed[$type])) {
                $select->joinLeft(
                    [$type => $this->resource->getTableName('sales_order_address')],
                    $this->fieldSql($type . '.entity_id') . ' = ' . $this->fieldSql('order.' . $type . '_address_id')
                        . ' AND ' . $this->fieldSql($type . '.parent_id') . ' = ' . $this->fieldSql('order.entity_id'),
                    []
                );
            }
        }
        if (isset($needed['store'])) {
            $select->joinLeft(
                ['store' => $this->resource->getTableName('store')],
                $this->fieldSql('store.store_id') . ' = ' . $this->fieldSql('order.store_id'),
                []
            );
        }
        if (isset($needed['payment'])) {
            $table = $this->resource->getTableName('sales_order_payment');
            // Some orders contain multiple payment rows. Select the first one by its primary key.
            $firstPayment = $select->getConnection()->select()
                ->from(['candidate' => $table], ['entity_id'])
                ->where('candidate.parent_id = ' . $this->fieldSql('order.entity_id'))
                ->order('candidate.entity_id ASC')
                ->limit(1);
            $select->joinLeft(['payment' => $table], 'payment.entity_id = (' . $firstPayment . ')', []);
        }
    }

    private function applyItemScope(Select $select, string $scope, string $orderId): void
    {
        if ($scope === 'parents') {
            $select->where($this->fieldSql('item.parent_item_id') . ' IS NULL');
        }
        if ($scope === 'children') {
            $children = $select->getConnection()->select()
                ->from(['child' => $this->table('item')], [new \Zend_Db_Expr('1')])
                ->where("child.order_id = $orderId")
                ->where('child.parent_item_id = ' . $this->fieldSql('item.item_id'));
            $select->where('NOT EXISTS (' . $children . ')');
        }
    }

    private function filterSql(string $field, string $operator, string $value, array &$bind): string
    {
        if ($operator === 'empty' || $operator === 'notempty') {
            $empty = "($field IS NULL OR CHAR_LENGTH($field) = 0)";
            return $operator === 'empty' ? $empty : 'NOT ' . $empty;
        }
        if ($operator === 'in' || $operator === 'nin') {
            $values = array_map('trim', explode(',', $value));
            $placeholders = [];
            foreach ($values as $entry) {
                $placeholders[] = $this->bindValue($bind, $entry);
            }
            $comparison = $operator === 'in' ? 'IN' : 'NOT IN';
            return "$field $comparison (" . implode(', ', $placeholders) . ')';
        }
        if ($operator === 'contains' || $operator === 'starts') {
            $literal = strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $pattern = ($operator === 'contains' ? '%' : '') . $literal . '%';
            return "$field LIKE " . $this->bindValue($bind, $pattern) . " ESCAPE '!'";
        }
        if (!isset(self::COMPARISONS[$operator])) {
            throw new \InvalidArgumentException('Unsupported export filter operator.');
        }
        return $field . ' ' . self::COMPARISONS[$operator] . ' ' . $this->bindValue($bind, $value);
    }

    private function bindValue(array &$bind, string $value): string
    {
        $parameter = 'filter_' . count($bind);
        $bind[$parameter] = $value;
        return ':' . $parameter;
    }

    private function requireField(string $field, array $available, array &$needed): string
    {
        if (!isset($available[$field])) {
            throw new \InvalidArgumentException('Unsupported export field.');
        }
        [$namespace] = explode('.', $field, 2);
        $needed[$namespace] = true;
        return $this->fieldSql($field);
    }

    private function fieldSql(string $field): string
    {
        return $this->resource->getConnection()->quoteIdentifier($field);
    }

    private function table(string $entity): string
    {
        if (!isset(self::TABLES[$entity])) {
            throw new \InvalidArgumentException('Unsupported export entity.');
        }
        return $this->resource->getTableName(self::TABLES[$entity]);
    }

    private function idColumn(string $entity): string
    {
        return $entity === 'item' ? 'item_id' : 'entity_id';
    }
}
