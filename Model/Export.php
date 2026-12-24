<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use KramKit\OrderExport\Api\Data\RunInterface;
use KramKit\OrderExport\Api\ExportInterface;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Exception\InputException;

class Export implements ExportInterface
{
    public function __construct(private Queue $queue, private Storage $storage, private UserContextInterface $user)
    {
    }

    public function enqueue(int $profileId, int $revision, string $scope, array $orderIds = []): int
    {
        if ($profileId < 1 || $revision < 1 || $scope !== ($orderIds ? 'selected' : 'all')) {
            throw new InputException(__('Specify a profile revision and either all matches or a nonempty selection.'));
        }
        if (Profile::hasActions($this->storage->profile($profileId, $revision))) {
            throw new InputException(__('Use the authorized Admin workspace for profiles with order actions.'));
        }
        $actor = 'api/' . (int)$this->user->getUserType() . '/' . (int)$this->user->getUserId();
        return $this->queue->enqueue($profileId, $actor, $orderIds, $revision);
    }

    public function status(int $jobId): RunInterface
    {
        return new Run($this->storage->job($jobId));
    }
}
