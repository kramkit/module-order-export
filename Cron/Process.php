<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Cron;

use KramKit\OrderExport\Model\Queue;
use KramKit\OrderExport\Model\Worker;

final class Process
{
    public function __construct(private Queue $queue, private Worker $worker)
    {
    }

    public function execute(): void
    {
        $this->queue->schedule(new \DateTimeImmutable('now'));
        $this->worker->drain();
        $this->worker->purge();
    }
}
