<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use Magento\Sales\Api\InvoiceOrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\ShipOrderInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config;

class SalesActions
{
    public function __construct(
        private OrderRepositoryInterface $orders,
        private Config $config,
        private InvoiceOrderInterface $invoices,
        private ShipOrderInterface $shipments,
        private ShipmentSourceFactory $sources
    ) {
    }

    /** Called with an exclusive sales order lock and a verified delivery fingerprint. */
    public function apply(int $orderId, array $actions, int $jobId): void
    {
        $order = $this->load($orderId);
        if (
            ($actions['invoice'] || $actions['ship']) && !in_array($order->getState(), [
                Order::STATE_NEW, Order::STATE_PROCESSING, Order::STATE_COMPLETE
            ], true)
        ) {
            throw new ActionException(__('The order state prevents fulfillment.'));
        }
        if ($actions['invoice'] && $order->canInvoice()) {
            $payment = $order->getPayment();
            if (
                !$payment instanceof Order\Payment || $payment->getIsTransactionPending() || !$payment->getMethodInstance()->isOffline()
                || $payment->getMethodInstance()->isGateway()
            ) {
                throw new ActionException(__('Automatic invoicing requires an offline payment method.'));
            }
            $this->invoices->execute($orderId, false, [], false);
            $order = $this->load($orderId);
        }
        if ($actions['invoice']) {
            foreach ($order->getAllItems() as $item) {
                if ($item->getQtyToInvoice() > 0) {
                    throw new ActionException(__('Some invoice quantities are still pending. Check the order.'));
                }
            }
        }
        if ($actions['ship'] && !$order->getIsVirtual()) {
            if ($order->canShip()) {
                $arguments = $this->sources->create()->arguments($order, $actions['source']);
                $this->shipments->execute($orderId, [], false, false, null, [], [], $arguments);
                $order = $this->load($orderId);
            }
            foreach ($order->getAllItems() as $item) {
                if (!$item->getIsVirtual() && $item->getQtyToShip() > 0) {
                    throw new ActionException(__('Some shipment quantities are still pending. Check the order.'));
                }
            }
        }
        $status = $actions['status'];
        if ($status !== '' && !in_array($status, $this->config->getStateStatuses($order->getState(), false), true)) {
            throw new ActionException(__('The selected status is unavailable in the current order state.'));
        }
        if ($actions['note'] !== '' || $status !== '') {
            $note = trim((string)__('Order export run #%1.', $jobId) . ' ' . $actions['note']);
            $order->addCommentToStatusHistory($note, $status === '' ? false : $status, false)->setIsCustomerNotified(false);
            $this->orders->save($order);
        }
    }

    /** Long-running consumers must not reuse an order loaded before this transaction. */
    private function load(int $orderId): Order
    {
        if (!is_callable([$this->orders, '_resetState'])) {
            throw new ActionException(__('Order actions require a resettable Magento order repository.'));
        }
        $this->orders->_resetState();
        $order = $this->orders->get($orderId);
        if (!$order instanceof Order) {
            throw new ActionException(__('Order actions require the native Magento order model.'));
        }
        return $order;
    }
}
