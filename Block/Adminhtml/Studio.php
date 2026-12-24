<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Framework\App\Config\ScopeConfigInterface;

class Studio extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly ScopeConfigInterface $config,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function startsWithRecipes(): bool
    {
        return $this->config->isSetFlag('kramkit_order_export/studio/recipes_first');
    }
}
