<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

final class Selection
{
    public function __construct(private ResourceConnection $resource)
    {
    }

    /** Resolve explicit order numbers without ever falling back to an unrestricted run. */
    public function resolve(string $text, array $storeIds): array
    {
        $numbers = array_values(array_unique(preg_split('/[,\r\n]+/', $text, -1, PREG_SPLIT_NO_EMPTY)));
        $numbers = array_values(array_unique(array_filter(array_map('trim', $numbers), 'strlen')));
        if (!$numbers || count($numbers) > 250 || max(array_map('strlen', $numbers)) > 150) {
            throw new LocalizedException(__('Enter 1 to 250 order numbers separated by commas or new lines.'));
        }
        $db = $this->resource->getConnection();
        $q = $db->select()->from($this->resource->getTableName('sales_order'), ['entity_id', 'increment_id'])
            ->where('increment_id IN (?)', $numbers);
        if ($storeIds) {
            $q->where('store_id IN (?)', $storeIds);
        }
        $matches = [];
        foreach ($db->fetchAll($q) as $row) {
            $matches[$row['increment_id']][] = (int)$row['entity_id'];
        }
        $ids = [];
        foreach ($numbers as $number) {
            if (count($matches[$number] ?? []) !== 1) {
                throw new LocalizedException(__('Order %1 is missing or ambiguous. Check the number and store scope.', $number));
            }
            $ids[] = $matches[$number][0];
        }
        return $ids;
    }
}
