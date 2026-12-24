<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Controller\Adminhtml\Studio;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\ResultFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_OrderExport::view';

    public function execute()
    {
        /** @var \Magento\Backend\Model\View\Result\Page $page */
        $page = $this->resultFactory->create(ResultFactory::TYPE_PAGE);
        $page->setActiveMenu('KramKit_OrderExport::studio');
        $page->getConfig()->getTitle()->prepend(__('Order Export'));
        return $page;
    }
}
