<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * The delivery mark, action receipt and scan cursor are separate namespaces.
 * No cursor can suppress a delivery or replace a committed action receipt.
 */
final class PostDelivery
{
    private const BATCH = 25;
    public const RECEIPT = 'post_export';
    private const CURSOR = 'post_cursor';

    public function __construct(
        private Storage $storage,
        private ResourceConnection $resource,
        private Queue $queue,
        private Mapper $mapper,
        private SalesActionsFactory $actions
    ) {
    }

    /** The worker already owns the profile lock. A retry reads the frozen delivery revision. */
    public function advance(array $job): bool
    {
        $db = $this->storage->db();
        $id = (int)$job['job_id'];
        $pid = (int)$job['profile_id'];
        $profile = $this->storage->profile($pid, (int)$job['revision']);
        if (
            $profile['entity'] !== 'order' || !$profile['store_ids'] || !Profile::hasActions($profile)
            || $this->resource->getConnection('sales') !== $db
        ) {
            throw new ActionException(__('Check the order profile, store views and shared Sales database connection.'));
        }
        $head = $this->storage->head($pid);
        if (!$head['enabled'] || (int)$head['revision'] !== (int)$job['revision']) {
            throw new ActionException(__('The profile changed or was disabled. Review this run and skip the remaining actions.'));
        }
        $marks = $this->storage->table('mark');
        $cursor = (int)$db->fetchOne($db->select()->from($marks, 'fingerprint')
            ->where('profile_id = ?', $pid)->where('entity = ?', self::CURSOR)->where('source_id = ?', $id));
        $rows = $db->fetchAll($db->select()->from(['m' => $this->storage->table('member')], ['source_id', 'fingerprint'])
            ->joinLeft(['r' => $marks], 'm.source_id = r.source_id AND r.profile_id = ' . $pid
                . ' AND r.entity = ' . $db->quote(self::RECEIPT), [])
            ->where('m.job_id = ?', $id)->where('m.source_id > ?', $cursor)->where('r.source_id IS NULL')
            ->order('m.source_id')->limit(self::BATCH + 1));
        $profile['mode'] = 'all';
        $deadline = microtime(true) + 10;
        $service = null;
        foreach ($rows as $offset => $row) {
            if ($offset === self::BATCH || ($offset && microtime(true) >= $deadline)) {
                $db->insertOnDuplicate($marks, ['profile_id' => $pid, 'entity' => self::CURSOR,
                    'source_id' => $id, 'job_id' => $id, 'fingerprint' => (string)$cursor], ['fingerprint']);
                return false;
            }
            $cursor = (int)$row['source_id'];
            try {
                $service ??= $this->actions->create();
                $this->queue->duringActions($pid, function () use ($profile, $row, $service, $id) {
                    $this->apply($profile, $row, $service, $id);
                });
            } catch (\Throwable $e) {
                $reason = $e instanceof ActionException ? $e->getMessage() : (string)__('Check Sales and inventory settings.');
                throw new ActionException(__('Order ID %1. %2', $cursor, $reason), $e instanceof \Exception ? $e : null);
            }
        }
        $this->forgetCursor($job);
        return true;
    }

    public function forgetCursor(array $job): void
    {
        $this->storage->db()->delete($this->storage->table('mark'), [
            'profile_id = ?' => (int)$job['profile_id'], 'entity = ?' => self::CURSOR, 'source_id = ?' => (int)$job['job_id']
        ]);
    }

    private function apply(array $profile, array $row, SalesActions $service, int $jobId): void
    {
        $this->storage->transaction(function () use ($profile, $row, $service, $jobId) {
            $db = $this->storage->db();
            $orderId = (int)$row['source_id'];
            $store = $db->fetchOne($db->select()->from($this->resource->getTableName('sales_order'), 'store_id')
                ->where('entity_id = ?', $orderId)->forUpdate(true));
            if (!$store || !in_array((int)$store, $profile['store_ids'], true)) {
                throw new ActionException(__('The order is no longer in scope.'));
            }
            $fresh = $this->mapper->mapped($profile, [$orderId], 0)->current();
            if (!$fresh || $fresh['issues'] || !hash_equals($fresh['fingerprint'], (string)$row['fingerprint'])) {
                throw new ActionException(__('The order changed since export. Review the file and order before continuing.'));
            }
            $db->insert($this->storage->table('mark'), [
                'profile_id' => $profile['id'], 'entity' => self::RECEIPT,
                'source_id' => $orderId, 'job_id' => $jobId, 'fingerprint' => $fresh['fingerprint']
            ]);
            $service->apply($orderId, $profile['actions'], $jobId);
        });
    }
}
