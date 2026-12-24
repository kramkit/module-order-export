<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Controller\Adminhtml\Studio;

use KramKit\OrderExport\Model\Queue;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory;
use Magento\Ui\Component\MassAction\Filter;

class Mass extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_OrderExport::run';

    public function __construct(Context $context, private Filter $filter, private CollectionFactory $orders)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $redirect = $this->resultRedirectFactory->create();
        try {
            if ($this->getRequest()->getParam('namespace') !== 'sales_order_grid') {
                throw new LocalizedException(__('Select orders in the order grid.'));
            }
            $orders = $this->orders->create();
            $this->filter->getCollection($orders);
            $ids = Queue::selection($orders->getAllIds(5001));
            if (!$ids) {
                throw new LocalizedException(__('No orders selected.'));
            }
            $scope = bin2hex(random_bytes(16));
            $session = $this->_getSession();
            if (!is_callable([$session, 'setData'])) {
                throw new LocalizedException(__('Cannot save the selection in this admin session.'));
            }
            $session->setData('kkexport_scope', ['token' => $scope, 'ids' => $ids]);
            return $redirect->setPath('kkexport/studio/index', ['scope' => $scope]);
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $redirect->setPath('sales/order/index');
        }
    }
}
