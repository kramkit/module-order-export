<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Controller\Adminhtml\Studio;

use KramKit\OrderExport\Model\Archive;
use KramKit\OrderExport\Model\Storage;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\Response\Http\FileFactory;
use Magento\Framework\Exception\LocalizedException;

class Download extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_OrderExport::data';

    public function __construct(
        Context $context,
        private Storage $storage,
        private Archive $archive,
        private FileFactory $files
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $id = (int)$this->getRequest()->getParam('id');
            $job = $this->storage->job($id);
            if (!in_array($job['status'], ['complete', 'held', 'actions', 'action_failed'], true) || !$job['filename']) {
                throw new LocalizedException(__('The file is unavailable.'));
            }
            $this->archive->verified($job);
            return $this->files->create($job['filename'], [
                'type' => 'filename', 'value' => $this->archive->relative($id), 'rm' => false
            ], DirectoryList::VAR_DIR, 'application/octet-stream');
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $this->resultRedirectFactory->create()->setPath('kkexport/studio/index');
        }
    }
}
