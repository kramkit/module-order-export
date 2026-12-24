<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Controller\Adminhtml\Studio;

use KramKit\OrderExport\Model\{Mapper, Profile, Queue, Recipes, Sample, Selection, Storage, Worker};
use KramKit\OrderExport\Model\Delivery\Destinations;
use KramKit\OrderExport\Model\Source\Catalog;
use Magento\Backend\App\Action as BackendAction;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order\Config;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class Action extends BackendAction implements HttpPostActionInterface
{
    private const SALES = ['invoice' => 'invoice', 'ship' => 'ship', 'status' => 'actions_edit', 'note' => 'comment'];
    public const ADMIN_RESOURCE = 'KramKit_OrderExport::view';

    public function __construct(
        Context $context,
        private Session $auth,
        private Catalog $catalog,
        private Profile $profiles,
        private Storage $storage,
        private Recipes $recipes,
        private Destinations $destinations,
        private Mapper $mapper,
        private Sample $sample,
        private Selection $selection,
        private Queue $queue,
        private Worker $worker,
        private Config $sales,
        private StoreManagerInterface $stores,
        private LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        /** @var \Magento\Framework\Controller\Result\Json $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        $result->setHeader('Cache-Control', 'no-store, private', true);
        try {
            $input = json_decode((string)$this->getRequest()->getParam('payload'), true, 16, JSON_THROW_ON_ERROR);
            $data = $this->handle($input);
            return $result->setData(['ok' => true, 'data' => $data]);
        } catch (LocalizedException $e) {
            return $result->setData(['ok' => false, 'error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->logger->error('Order Export workspace request failed.', [
                'type' => get_class($e), 'file' => basename($e->getFile()), 'line' => $e->getLine()
            ]);
            return $result->setData(['ok' => false, 'error' => (string)__('Could not complete the export request.')]);
        }
    }

    private function handle(array $input): array
    {
        $action = $input['action'] ?? '';
        $permission = match ($action) {
            'load', 'health', 'history', 'versions', 'revision' => 'view',
            'preview', 'audit', 'sample' => 'data',
            'save', 'draft' => 'manage',
            'queue', 'process', 'cancel', 'retry', 'confirm', 'retry_actions', 'skip_actions' => 'run',
            default => throw new LocalizedException(__('Unknown export action.'))
        };
        if (!$this->allowed($permission)) {
            throw new LocalizedException(__('Your role does not allow this action.'));
        }
        $ids = [];
        if (($input['scope'] ?? '') !== '') {
            $scope = $this->_getSession()->getData('kkexport_scope');
            if (!$scope || !hash_equals($scope['token'], $input['scope']) || !$scope['ids']) {
                throw new LocalizedException(__('This order selection has expired. Select the orders again in Sales.'));
            }
            $ids = $scope['ids'];
        }
        $actor = 'admin/' . (int)$this->auth->getUser()->getId();
        $id = (int)($input['id'] ?? 0);
        $rev = (int)($input['revision'] ?? 0);
        if ($action === 'draft') {
            return $this->profiles->validate(array_replace($input['profile'], [
                'id' => 0, 'revision' => 0, 'enabled' => false, 'destination' => 'local', 'actions' => []
            ]));
        }
        if ($action === 'save') {
            $p = $this->profiles->validate($input['profile']);
            if ($p['enabled'] && !$this->allowed('run')) {
                throw new LocalizedException(__('Run permission is required to enable profiles.'));
            }
            $this->authorizeActions($p);
            if ($p['id']) {
                $this->authorizeActions($this->storage->profile($p['id'], $p['revision']));
            }
            if ($p['actions']['status'] !== '' && !isset($this->sales->getStatuses()[$p['actions']['status']])) {
                throw new LocalizedException(__('Choose a status configured in Sales.'));
            }
            return $this->storage->save($p, $actor);
        }
        if ($action === 'queue' && ($id < 1 || $rev < 1)) {
            throw new LocalizedException(__('Save a profile before running it.'));
        }
        if (in_array($action, ['preview', 'audit', 'sample', 'queue'], true)) {
            $p = $action === 'queue'
                ? $this->profiles->validate($this->storage->profile($id, $rev))
                : $this->profiles->validate($input['profile']);
            if ($action === 'queue') {
                $this->authorizeActions($p);
            }
            $numbers = $input['numbers'] ?? '';
            if ($numbers !== '') {
                if ($ids || !is_string($numbers)) {
                    throw new LocalizedException(__('Use one order selection at a time.'));
                }
                $ids = $this->selection->resolve($numbers, $p['store_ids']);
            }
            $repeat = ($input['repeat'] ?? false) === true;
            if ($repeat && !$ids) {
                throw new LocalizedException(__('Choose specific orders to include delivered records.'));
            }
            if ($repeat) {
                $p['mode'] = 'all';
            }
            return match ($action) {
                'audit' => $this->mapper->audit($p, $ids),
                'preview' => $this->mapper->preview($p, $ids),
                'sample' => $this->sample->create($p, $ids),
                'queue' => ['id' => $this->queue->enqueue($id, $actor, $ids, $rev, $repeat)]
            };
        }
        if ($permission === 'run') {
            $job = $this->storage->job($id);
            $this->authorizeActions($this->storage->profile((int)$job['profile_id'], (int)$job['revision']));
        }
        return match ($action) {
            'load' => $this->initial(count($ids)),
            'health' => $this->storage->health(),
            'history' => $this->storage->history(
                $id,
                (int)($input['order'] ?? 0),
                (int)($input['before'] ?? 0),
                ($input['issues'] ?? false) === true
            ),
            'versions' => $this->storage->versions($id),
            'revision' => $this->storage->profile($id, $rev),
            default => ['status' => $this->worker->act($id, $action, $actor)['status']]
        };
    }

    private function authorizeActions(array $profile): void
    {
        if (!Profile::hasActions($profile)) {
            return;
        }
        if (!$this->allowed('actions')) {
            throw new LocalizedException(__('Order action permission is required for this profile.'));
        }
        foreach (self::SALES as $key => $resource) {
            if (
                !in_array($profile['actions'][$key] ?? false, [false, ''], true)
                && !$this->_authorization->isAllowed('Magento_Sales::' . $resource)
            ) {
                throw new LocalizedException(__('Your Sales permissions do not cover the configured order actions.'));
            }
        }
    }

    private function allowed(string $resource): bool
    {
        return $this->_authorization->isAllowed('KramKit_OrderExport::' . $resource);
    }

    private function initial(int $selected): array
    {
        $fields = $stores = [];
        foreach ($this->catalog->entities() as $entity => $label) {
            $fields[$entity] = $this->catalog->fields($entity);
        }
        foreach ($this->stores->getStores() as $store) {
            $stores[$store->getId()] = $store->getCode() . ' · ' . $store->getName();
        }
        return [
            'health' => $this->storage->health(), 'profiles' => $this->storage->profiles(), 'recipes' => $this->recipes->all(),
            'entities' => $this->catalog->entities(), 'related' => Profile::RELATED, 'fields' => $fields, 'stores' => $stores,
            'statuses' => array_map('strval', $this->sales->getStatuses()),
            'capabilities' => \KramKit\OrderExport\Model\Output\EncoderProcess::capabilities(),
            'encodings' => \KramKit\OrderExport\Model\Output\Encoding::OPTIONS,
            'formats' => Profile::FORMATS, 'destinations' => $this->destinations->options(),
            'zones' => \DateTimeZone::listIdentifiers(), 'selected' => $selected,
            'can' => ['sales' => array_map(fn ($name) => $this->_authorization->isAllowed('Magento_Sales::' . $name), self::SALES),
                'actions' => $this->allowed('actions'), 'manage' => $this->allowed('manage'), 'run' => $this->allowed('run'), 'data' => $this->allowed('data')]
        ];
    }
}
