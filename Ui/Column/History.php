<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Ui\Column;

use KramKit\OrderExport\Model\Storage;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;

class History extends Column
{
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private Storage $storage,
        private AuthorizationInterface $access,
        private UrlInterface $urls,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /** A single indexed lookup for the page, including orders exported at line level. */
    public function prepareDataSource(array $dataSource): array
    {
        $items = $dataSource['data']['items'] ?? [];
        if (!$items || !$this->access->isAllowed('KramKit_OrderExport::view')) {
            return $dataSource;
        }
        $ids = array_filter(array_map('intval', array_column($items, 'entity_id')));
        if (!$ids) {
            return $dataSource;
        }
        $db = $this->storage->db();
        $summary = $db->fetchAssoc($db->select()->from(['m' => $this->storage->table('member')], [
            'order_id',
            'profiles' => new \Zend_Db_Expr("COUNT(DISTINCT CASE WHEN j.status IN ('complete', 'actions', 'action_failed') THEN j.profile_id END)"),
            'actions' => new \Zend_Db_Expr("MAX(CASE WHEN j.status = 'action_failed' THEN 1 ELSE 0 END)"),
            'held' => new \Zend_Db_Expr("MAX(CASE WHEN j.status = 'held' THEN 1 ELSE 0 END)")
        ])->joinInner(['j' => $this->storage->table('job')], 'j.job_id = m.job_id', [])
            ->where('m.order_id IN (?)', array_values($ids))
            ->where('j.status IN (?)', ['complete', 'held', 'actions', 'action_failed'])->group('m.order_id'));
        foreach ($dataSource['data']['items'] as &$row) {
            $id = (int)($row['entity_id'] ?? 0);
            if (!isset($summary[$id])) {
                $row[$this->getName()] = '—';
                continue;
            }
            $row[$this->getName()] = (string)match (true) {
                (bool)$summary[$id]['held'] => __('Check receipt'),
                (bool)$summary[$id]['actions'] => __('Review order actions'),
                default => __('Delivered profiles · %1', (int)$summary[$id]['profiles'])
            };
            $row['kramkit_history_url'] = $this->urls->getUrl('kkexport/studio/index', ['_query' => ['history_order' => $id]]);
        }
        return $dataSource;
    }
}
