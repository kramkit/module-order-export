<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use Magento\InventoryApi\Api\GetSourcesAssignedToStockOrderedByPriorityInterface;
use Magento\InventorySalesApi\Api\StockResolverInterface;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsExtensionFactory;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsInterface;
use Magento\Sales\Api\Data\ShipmentCreationArgumentsInterfaceFactory;
use Magento\Sales\Model\Order;

/** Created only when automatic shipments are enabled. */
final class ShipmentSource
{
    public function __construct(
        private StockResolverInterface $stocks,
        private GetSourcesAssignedToStockOrderedByPriorityInterface $sources,
        private ShipmentCreationArgumentsInterfaceFactory $arguments,
        private ShipmentCreationArgumentsExtensionFactory $extensions
    ) {
    }

    public function arguments(Order $order, string $code): ShipmentCreationArgumentsInterface
    {
        $website = $order->getStore()->getWebsite();
        $stock = $this->stocks->execute('website', (string)$website->getCode());
        foreach ($this->sources->execute((int)$stock->getStockId()) as $source) {
            if ($source->isEnabled() && $source->getSourceCode() === $code) {
                $extension = $this->extensions->create();
                if (!method_exists($extension, 'setSourceCode')) {
                    throw new ActionException(__('Enable Magento Inventory Shipping to specify the source.'));
                }
                $extension->setSourceCode($code);
                return $this->arguments->create()->setExtensionAttributes($extension);
            }
        }
        throw new ActionException(__('Choose an enabled source assigned to the order website stock.'));
    }
}
