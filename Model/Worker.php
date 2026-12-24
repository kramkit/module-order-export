<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use KramKit\OrderExport\Model\Delivery\Destinations;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

final class Worker
{
    private const ACTIVE = ['queued', 'building', 'sending', 'held', 'actions', 'action_failed'];

    public function __construct(
        private Storage $storage,
        private Profile $profiles,
        private Archive $archive,
        private Destinations $destinations,
        private LockManagerInterface $locks,
        private LoggerInterface $logger,
        private PostDelivery $postDelivery
    ) {
    }

    /** One candidate per profile per round. An uncertain transfer blocks only its own stream. */
    public function drain(int $limit = 20): int
    {
        $db = $this->storage->db();
        $processed = 0;
        $until = microtime(true) + 45;
        do {
            $progress = false;
            $first = $db->select()->from($this->storage->table('job'), ['first_id' => new \Zend_Db_Expr('MIN(job_id)')])
                ->where('status IN (?)', self::ACTIVE)->group('profile_id');
            $jobs = $db->fetchCol($db->select()->from(['j' => $this->storage->table('job')], ['job_id'])
                ->joinInner(['a' => $first], 'j.job_id = a.first_id', [])
                ->where('j.status NOT IN (?)', ['held', 'action_failed'])->order('j.job_id')->limit($limit + 10));
            foreach ($jobs as $id) {
                try {
                    $this->act((int)$id);
                    $progress = true;
                    ++$processed;
                } catch (LocalizedException $e) {
                    // Another worker already owns this profile or has finished this run.
                }
                if ($processed >= $limit || microtime(true) >= $until) {
                    break 2;
                }
            }
        } while ($progress);
        return $processed;
    }

    public function act(int $id, string $action = 'process', string $actor = ''): array
    {
        $pid = (int)$this->storage->job($id)['profile_id'];
        $lock = 'kk_order_export_' . $pid;
        if (!$this->locks->lock($lock, 0)) {
            throw new LocalizedException(__('Another worker is processing this profile.'));
        }
        try {
            $job = $this->storage->job($id);
            $state = $job['status'];
            if ($state === 'action_failed' && $action === 'skip_actions') {
                $this->postDelivery->forgetCursor($job);
                $this->storage->update($id, ['status' => 'complete',
                    'message' => (string)__('File delivered. Remaining actions skipped by %1 for this run.', $actor)]);
            } elseif ($state === 'action_failed' && $action === 'retry_actions') {
                $this->storage->update($id, ['status' => 'actions',
                    'message' => (string)__('File delivered. Actions resumed by %1.', $actor)]);
            } elseif ($action === 'process' && $state === 'actions') {
                return $this->advance($job);
            } elseif ($action === 'cancel' && in_array($state, ['queued', 'held'], true)) {
                $this->storage->update($id, ['status' => 'cancelled', 'message' => (string)__('Cancelled by %1.', $actor)]);
            } elseif ($action === 'process' && $state === 'building') {
                $this->failed($id, (string)__('File generation was interrupted. Queue a new run.'));
            } elseif ($action === 'process' && $state === 'sending') {
                $this->hold($id);
            } elseif ($action === 'process' && $state === 'queued') {
                $db = $this->storage->db();
                $older = $db->fetchOne($db->select()->from($this->storage->table('job'), ['job_id'])
                    ->where('profile_id = ?', $pid)->where('job_id < ?', $id)->where('status IN (?)', self::ACTIVE)->limit(1));
                if ($older) {
                    throw new LocalizedException(__('Finish or resolve run %1 first.', $older));
                }
                $this->process($job);
            } elseif ($state === 'held' && in_array($action, ['retry', 'confirm'], true)) {
                $profile = $this->storage->profile($pid, (int)$job['revision']);
                if ($action === 'confirm') {
                    $this->complete($id, $profile, (string)__('Receipt confirmed by %1.', $actor));
                } else {
                    $this->archive->verified($job);
                    $this->send($job, $profile, $actor);
                }
            } else {
                throw new LocalizedException(__('This action is unavailable for the current run.'));
            }
            $updated = $this->storage->job($id);
            return $updated['status'] === 'actions' ? $this->advance($updated) : $updated;
        } finally {
            $this->locks->unlock($lock);
        }
    }

    private function advance(array $job): array
    {
        $id = (int)$job['job_id'];
        try {
            $done = $this->postDelivery->advance($job);
            $this->storage->update($id, ['status' => $done ? 'complete' : 'actions']);
        } catch (\Throwable $e) {
            $this->logFailure($id, $e->getPrevious() ?? $e);
            $reason = $e instanceof ActionException ? $e->getMessage() : (string)__('Review Sales settings.');
            $this->storage->update($id, ['status' => 'action_failed',
                'message' => mb_substr((string)__('File delivered. Actions paused. %1', $reason), 0, 255)]);
            $this->notify($id, 'action_failed');
        }
        return $this->storage->job($id);
    }

    private function process(array $job): void
    {
        $id = (int)$job['job_id'];
        $this->storage->update($id, ['status' => 'building']);
        try {
            $p = $this->profiles->validate($this->storage->profile((int)$job['profile_id'], (int)$job['revision']), false);
            // An event may have joined the batch before the worker claimed the job.
            $claimed = $p['event_batch'] && str_starts_with($job['actor'], 'event/') ? $this->storage->job($id) : $job;
            [$selection, $repeat] = Queue::readSelection($claimed['selection']);
            if ($repeat) {
                $p['mode'] = 'all';
            }
            $built = $this->archive->build($id, $p, $selection);
            if (!$built) {
                $this->storage->update($id, ['status' => 'empty', 'message' => (string)__('No matching rows.')]);
                return;
            }
            $this->storage->update($id, $built);
        } catch (\Throwable $e) {
            $this->logFailure($id, $e);
            $this->failed($id, $e instanceof LocalizedException ? $e->getMessage() : (string)__('File generation failed.'));
            return;
        }
        $this->send($this->storage->job($id), $p);
    }

    private function failed(int $id, string $message): void
    {
        $this->archive->remove($id);
        $this->storage->db()->delete($this->storage->table('member'), ['job_id = ?' => $id]);
        $this->storage->update($id, ['status' => 'failed', 'message' => mb_substr($message, 0, 255),
            'filename' => null, 'sha256' => null, 'expires_at' => null]);
        $this->notify($id, 'failed');
    }

    private function send(array $job, array $p, string $actor = ''): void
    {
        $id = (int)$job['job_id'];
        $this->storage->update($id, ['status' => 'sending', 'attempts' => (int)$job['attempts'] + 1]);
        try {
            $this->destinations->send($p['destination'], $this->archive->verified($job), $job['filename'], $id);
            $this->complete($id, $p, $actor ? (string)__('Retried by %1.', $actor) : null);
        } catch (\Throwable $e) {
            $this->logFailure($id, $e);
            $this->hold($id);
        }
    }

    private function hold(int $id): void
    {
        $this->storage->update($id, ['status' => 'held',
            'message' => (string)__('Delivery unconfirmed. Verify receipt before retrying. Later runs for this profile are paused.')]);
        $this->notify($id, 'held');
    }

    private function notify(int $id, string $status): void
    {
        try {
            if (!$this->storage->db()->getTransactionLevel()) {
                $this->destinations->alert($id, $status);
            }
        } catch (\Throwable) {
            $this->logger->warning('Order Export alert for run {id} could not be sent.', ['id' => $id]);
        }
    }

    private function complete(int $id, array $p, ?string $message): void
    {
        $this->storage->transaction(function () use ($id, $p, $message) {
            $db = $this->storage->db();
            $receipts = $db->select()->from($this->storage->table('member'), [
                new \Zend_Db_Expr((string)(int)$p['id']), new \Zend_Db_Expr($db->quote($p['entity'])), 'source_id', 'job_id', 'fingerprint'
            ])->where('job_id = ?', $id);
            $db->query($db->insertFromSelect(
                $receipts,
                $this->storage->table('mark'),
                ['profile_id', 'entity', 'source_id', 'job_id', 'fingerprint'],
                AdapterInterface::INSERT_ON_DUPLICATE
            ));
            $this->storage->update($id, [
                'status' => Profile::hasActions($p) ? 'actions' : 'complete', 'message' => $message
            ]);
        });
    }

    public function purge(): int
    {
        $db = $this->storage->db();
        $jobs = $db->fetchAll($db->select()->from($this->storage->table('job'), ['job_id', 'profile_id'])
            ->where('expires_at <= ?', gmdate('Y-m-d H:i:s'))->order('expires_at')->limit(100));
        $count = 0;
        foreach ($jobs as $job) {
            $name = 'kk_order_export_' . $job['profile_id'];
            if (!$this->locks->lock($name, 0)) {
                continue;
            }
            try {
                $id = (int)$job['job_id'];
                $this->archive->remove($id);
                $this->storage->update($id, ['filename' => null, 'expires_at' => null]);
                ++$count;
            } finally {
                $this->locks->unlock($name);
            }
        }
        // Keep unresolved transfers and the separate deduplication index.
        $db->delete($this->storage->table('job'), [
            'updated_at < ?' => gmdate('Y-m-d H:i:s', time() - 90 * 86400), 'filename IS NULL',
            'status IN (?)' => ['complete', 'cancelled', 'failed', 'empty']
        ]);
        return $count;
    }

    private function logFailure(int $id, \Throwable $e): void
    {
        $this->logger->error('Order Export run {id} failed in {class} at {file}:{line}', [
            'id' => $id, 'class' => get_class($e), 'file' => basename($e->getFile()), 'line' => $e->getLine()
        ]);
    }
}
