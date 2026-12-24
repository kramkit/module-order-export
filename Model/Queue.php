<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use Magento\Framework\Exception\LocalizedException;

final class Queue
{
    private int $actingProfile = 0;

    /** Keep other profiles subscribed while suppressing this profile's own commit events. */
    public function duringActions(int $profile, callable $work): void
    {
        $previous = $this->actingProfile;
        $this->actingProfile = $profile;
        try {
            $work();
        } finally {
            $this->actingProfile = $previous;
        }
    }

    public function __construct(private Storage $storage)
    {
    }

    public function enqueue(int $profile, string $actor, array $orderIds = [], int $expectedRevision = 0, bool $repeat = false): int
    {
        if ($repeat && !$orderIds) {
            throw new LocalizedException(__('Select specific orders before including previously delivered rows.'));
        }
        return $this->storage->transaction(function () use ($profile, $actor, $orderIds, $expectedRevision, $repeat) {
            $head = $this->storage->head($profile, true);
            if ($expectedRevision && $expectedRevision !== (int)$head['revision']) {
                throw new LocalizedException(__('Reload this profile before running the new revision.'));
            }
            if (!$head['enabled']) {
                throw new LocalizedException(__('Enable and save this profile before running it.'));
            }
            return $this->insert($head, $actor, self::selection($orderIds), $repeat);
        });
    }

    public static function selection(array $ids): array
    {
        if (count($ids) > 5000) {
            throw new LocalizedException(__('Select up to 5,000 orders or use profile filters.'));
        }
        foreach ($ids as $id) {
            if ((!is_int($id) && !is_string($id)) || !ctype_digit((string)$id) || (int)$id < 1 || (int)$id > 4294967295) {
                throw new LocalizedException(__('Select valid order IDs.'));
            }
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** Original runs store a plain list. Explicit repeats carry an extra, immutable scope flag. */
    public static function readSelection(string $selection): array
    {
        $value = json_decode($selection, true, 4, JSON_THROW_ON_ERROR);
        if (array_is_list($value)) {
            return [self::selection($value), false];
        }
        if (($value['repeat'] ?? false) !== true || empty($value['orders'])) {
            throw new LocalizedException(__('Invalid order selection.'));
        }
        return [self::selection($value['orders']), true];
    }

    public function changed(string $event, int $orderId): void
    {
        $db = $this->storage->db();
        $profiles = $db->fetchAll($db->select()->from($this->storage->table('profile'))
            ->where('enabled = 1')->where('event_code IN (?)', [$event, $event . '-batch']));
        foreach ($profiles as $head) {
            if ((int)$head['profile_id'] === $this->actingProfile) {
                continue;
            }
            $actor = 'event/' . $event;
            if ($head['event_code'] === $event) {
                $this->insert($head, $actor, [$orderId]);
                continue;
            }
            $this->storage->transaction(function () use ($head, $actor, $orderId, $db) {
                $current = $this->storage->head((int)$head['profile_id'], true);
                if (!$current['enabled'] || $current['event_code'] !== $head['event_code']) {
                    return;
                }
                $job = $db->fetchRow($db->select()->from($this->storage->table('job'))
                    ->where('profile_id = ?', $current['profile_id'])->where('status = ?', 'queued')
                    ->where('revision = ?', $current['revision'])->where('actor = ?', $actor)
                    ->order('job_id DESC')->limit(1)->forUpdate(true));
                if ($job) {
                    [$orders] = self::readSelection($job['selection']);
                    if (in_array($orderId, $orders, true)) {
                        return;
                    }
                    if (count($orders) < 250) {
                        $orders[] = $orderId;
                        $this->storage->update((int)$job['job_id'], ['selection' => json_encode($orders, JSON_THROW_ON_ERROR)]);
                        return;
                    }
                }
                $this->insert($current, $actor, [$orderId]);
            });
        }
    }

    public function schedule(\DateTimeImmutable $now): void
    {
        $db = $this->storage->db();
        $table = $this->storage->table('profile');
        $ids = $db->fetchCol($db->select()->from($table, 'profile_id')->where('enabled = 1')->where('schedule <> ?', 'manual'));
        foreach ($ids as $id) {
            $this->storage->transaction(function () use ($id, $now, $db, $table) {
                $head = $this->storage->head((int)$id, true);
                if (!$head['enabled'] || $head['schedule'] === 'manual') {
                    return;
                }
                $slot = self::slot($this->storage->profile((int)$id), $now);
                if ($slot && $slot !== $head['last_slot']) {
                    $this->insert($head, 'schedule', []);
                    $db->update($table, ['last_slot' => $slot], ['profile_id = ?' => $id]);
                }
            });
        }
    }

    public static function slot(array $profile, \DateTimeImmutable $now): ?string
    {
        $local = $now->setTimezone(new \DateTimeZone($profile['timezone']));
        $schedule = $profile['schedule'];
        $seconds = ['5min' => 300, '15min' => 900, 'hourly' => 3600][$schedule] ?? 0;
        if ($seconds) {
            return $schedule . '-' . intdiv($now->getTimestamp(), $seconds);
        }
        if (
            $schedule === 'manual' || $local->format('H:i') < $profile['time']
            || ($schedule === 'weekly' && (int)$local->format('N') !== $profile['weekday'])
        ) {
            return null;
        }
        return $schedule . '-' . $local->format('Y-m-d');
    }

    private function insert(array $head, string $actor, array $ids, bool $repeat = false): int
    {
        $db = $this->storage->db();
        $table = $this->storage->table('job');
        $now = gmdate('Y-m-d H:i:s');
        $db->insert($table, [
            'profile_id' => $head['profile_id'], 'revision' => $head['revision'], 'actor' => $actor,
            'selection' => json_encode($repeat ? ['orders' => $ids, 'repeat' => true] : $ids, JSON_THROW_ON_ERROR), 'status' => 'queued',
            'created_at' => $now, 'updated_at' => $now
        ]);
        return (int)$db->lastInsertId($table);
    }
}
