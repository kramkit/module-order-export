<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Observer;

use KramKit\OrderExport\Model\Queue;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

final class SalesChange implements ObserverInterface
{
    public function __construct(private Queue $queue, private LoggerInterface $logger)
    {
    }

    public function execute(Observer $observer): void
    {
        try {
            $event = $observer->getEvent();
            $code = match ($event->getName()) {
                'sales_order_save_commit_after' => 'order',
                'sales_order_invoice_save_commit_after' => 'invoice',
                'sales_order_shipment_save_commit_after' => 'shipment',
                'sales_order_creditmemo_save_commit_after' => 'creditmemo'
            };
            $model = $event->getData($code);
            $id = (int)($code === 'order' ? $model->getId() : $model->getOrderId());
            if ($id > 0) {
                $this->queue->changed($code, $id);
            }
        } catch (\Throwable $e) {
            // A committed sale must never depend on an export destination or queue.
            $this->logger->error('Could not enqueue an Order Export event.', ['type' => get_class($e)]);
        }
    }
}
