<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Api\Data;

/** @api */
interface RunInterface
{
    /** @return int */
    public function getJobId(): int;

    /** @return int */
    public function getProfileId(): int;

    /** @return int */
    public function getRevision(): int;

    /** @return string */
    public function getStatus(): string;

    /** @return int */
    public function getRowCount(): int;

    /** @return int */
    public function getBytes(): int;

    /** @return string */
    public function getSha256(): string;

    /** @return string */
    public function getUpdatedAt(): string;
}
