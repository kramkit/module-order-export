<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;

final class Storage
{
    public function __construct(private ResourceConnection $resource)
    {
    }

    /** @return AdapterInterface&\Zend_Db_Adapter_Abstract */
    public function db(): AdapterInterface
    {
        /** @var AdapterInterface&\Zend_Db_Adapter_Abstract $connection */
        $connection = $this->resource->getConnection();
        return $connection;
    }

    public function table(string $suffix): string
    {
        return $this->resource->getTableName('kramkit_export_' . $suffix);
    }

    public function transaction(callable $task): mixed
    {
        $db = $this->db();
        $db->beginTransaction();
        try {
            $result = $task();
            $db->commit();
            return $result;
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    public function head(int $id, bool $lock = false): array
    {
        $db = $this->db();
        $row = $db->fetchRow($db->select()->from($this->table('profile'))->where('profile_id = ?', $id)->forUpdate($lock));
        if (!$row) {
            throw new LocalizedException(__('Profile not found.'));
        }
        return $row;
    }

    public function profile(int $id, int $rev = 0): array
    {
        $rev = $rev ?: (int)$this->head($id)['revision'];
        $db = $this->db();
        $json = $db->fetchOne($db->select()->from($this->table('revision'), 'definition')
            ->where('profile_id = ?', $id)->where('revision = ?', $rev));
        if (!$json) {
            throw new LocalizedException(__('Revision not found.'));
        }
        return json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    }

    public function profiles(): array
    {
        $db = $this->db();
        $select = $db->select()->from(['p' => $this->table('profile')], [])
            ->join(['r' => $this->table('revision')], 'r.profile_id = p.profile_id AND r.revision = p.revision', ['definition'])
            ->order('p.profile_id DESC');
        return array_map(static fn ($v) => json_decode($v, true, 16, JSON_THROW_ON_ERROR), $db->fetchCol($select));
    }

    public function versions(int $id): array
    {
        $db = $this->db();
        return $db->fetchAll($db->select()->from($this->table('revision'), ['revision', 'actor', 'created_at'])
            ->where('profile_id = ?', $id)->order('revision DESC'));
    }

    /** Call with a validated definition. The submitted revision must still be the head. */
    public function save(array $profile, string $actor): array
    {
        return $this->transaction(function () use ($profile, $actor) {
            $db = $this->db();
            $id = $profile['id'];
            $table = $this->table('profile');
            if ($id && (int)$this->head($id, true)['revision'] !== $profile['revision']) {
                throw new LocalizedException(__('This profile has changed. Reload it before saving your edits.'));
            }
            $profile['revision'] = $id ? $profile['revision'] + 1 : 1;
            $values = ['revision' => $profile['revision'], 'enabled' => (int)$profile['enabled'],
                'event_code' => $profile['event'] . (!empty($profile['event_batch']) ? '-batch' : ''), 'schedule' => $profile['schedule']];
            if ($id) {
                $db->update($table, $values, ['profile_id = ?' => $id]);
            } else {
                $db->insert($table, $values);
                $profile['id'] = (int)$db->lastInsertId($table);
            }
            $db->insert($this->table('revision'), [
                'profile_id' => $profile['id'], 'revision' => $profile['revision'],
                'definition' => json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'actor' => $actor, 'created_at' => gmdate('Y-m-d H:i:s')
            ]);
            return $profile;
        });
    }

    public function job(int $id): array
    {
        $db = $this->db();
        $job = $db->fetchRow($db->select()->from($this->table('job'))->where('job_id = ?', $id));
        if (!$job) {
            throw new LocalizedException(__('Export run not found.'));
        }
        return $job;
    }

    public function update(int $id, array $changes): void
    {
        $this->db()->update($this->table('job'), $changes + ['updated_at' => gmdate('Y-m-d H:i:s')], ['job_id = ?' => $id]);
    }

    public function health(): array
    {
        $db = $this->db();
        $now = time();
        $query = $db->select()->from($this->table('job'), [
            'status', 'total' => new \Zend_Db_Expr('COUNT(*)'), 'oldest' => new \Zend_Db_Expr('MIN(created_at)')
        ])->where('status IN (?)', ['held', 'building', 'sending', 'queued', 'actions', 'action_failed'])
            ->orWhere("status = 'failed' AND updated_at >= ?", gmdate('Y-m-d H:i:s', $now - 86400))
            ->group('status');
        $health = ['queued' => 0, 'oldest_seconds' => 0, 'processing' => 0, 'held' => 0, 'action_failed' => 0, 'failed_24h' => 0];
        foreach ($db->fetchAll($query) as $group) {
            $key = match ($group['status']) {
                'building', 'sending', 'actions' => 'processing',
                'failed' => 'failed_24h',
                default => $group['status']
            };
            $health[$key] += (int)$group['total'];
            if ($key === 'queued') {
                $health['oldest_seconds'] = max(0, $now - strtotime($group['oldest'] . ' UTC'));
            }
        }
        $health['attention'] = $health['held'] > 0 || $health['action_failed'] > 0 || $health['failed_24h'] > 0 || $health['oldest_seconds'] >= 900;
        return $health;
    }

    public function history(int $profile = 0, int $order = 0, int $before = 0, bool $issues = false): array
    {
        $db = $this->db();
        $q = $db->select()->from(['j' => $this->table('job')])
            ->joinLeft(
                ['r' => $this->table('revision')],
                'j.profile_id = r.profile_id AND j.revision = r.revision',
                [
                    'profile_name' => new \Zend_Db_Expr("JSON_UNQUOTE(JSON_EXTRACT(r.definition, '$.name'))"),
                    'destination' => new \Zend_Db_Expr("JSON_UNQUOTE(JSON_EXTRACT(r.definition, '$.destination'))"),
                    'actions' => new \Zend_Db_Expr("JSON_EXTRACT(r.definition, '$.actions')"),
                    'format' => new \Zend_Db_Expr("JSON_UNQUOTE(JSON_EXTRACT(r.definition, '$.format'))")
                ]
            )->order('j.job_id DESC')->limit(50);
        if ($issues) {
            $q->where('j.status IN (?)', ['held', 'failed', 'action_failed']);
        }
        if ($profile) {
            $q->where('j.profile_id = ?', $profile);
        }
        if ($order) {
            $q->where('j.job_id IN (?)', $db->select()->from($this->table('member'), 'job_id')->where('order_id = ?', $order));
        }
        if ($before) {
            $q->where('j.job_id < ?', $before);
        }
        $jobs = $db->fetchAll($q);
        foreach ($jobs as &$job) {
            [$orders, $repeat] = Queue::readSelection($job['selection']);
            $job['selected'] = count($orders);
            $job['repeat'] = $repeat;
            $settings = json_decode($job['actions'] ?? '[]', true);
            $job['has_actions'] = Profile::hasActions(['actions' => $settings]);
            $job['action_types'] = array_keys(array_filter(
                array_intersect_key($settings, array_flip(['invoice', 'ship', 'status', 'note'])),
                static fn ($value) => $value !== false && $value !== ''
            ));
            unset($job['selection'], $job['actions']);
        }
        return $jobs;
    }
}
