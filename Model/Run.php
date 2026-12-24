<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use KramKit\OrderExport\Api\Data\RunInterface;

final class Run implements RunInterface
{
    public function __construct(private array $job)
    {
    }

    public function getJobId(): int
    {
        return (int)$this->job['job_id'];
    }

    public function getProfileId(): int
    {
        return (int)$this->job['profile_id'];
    }

    public function getRevision(): int
    {
        return (int)$this->job['revision'];
    }

    public function getStatus(): string
    {
        return (string)$this->job['status'];
    }

    public function getRowCount(): int
    {
        return (int)$this->job['row_count'];
    }

    public function getBytes(): int
    {
        return (int)$this->job['bytes'];
    }

    public function getSha256(): string
    {
        return (string)$this->job['sha256'];
    }

    public function getUpdatedAt(): string
    {
        return (string)$this->job['updated_at'];
    }
}
