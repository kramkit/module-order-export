<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Api;

/** @api */
interface ExportInterface
{
    /**
     * Queue a saved, enabled revision for all matches or for selected order IDs.
     *
     * @param int $profileId
     * @param int $revision
     * @param string $scope
     * @param int[] $orderIds
     * @return int
     */
    public function enqueue(int $profileId, int $revision, string $scope, array $orderIds = []): int;

    /**
     * Return run metadata without file contents or customer fields.
     *
     * @param int $jobId
     * @return \KramKit\OrderExport\Api\Data\RunInterface
     */
    public function status(int $jobId): \KramKit\OrderExport\Api\Data\RunInterface;
}
