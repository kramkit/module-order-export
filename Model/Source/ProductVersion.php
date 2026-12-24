<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Source;

use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManagerInterface;

final class ProductVersion
{
    private const VERSION_HISTORY = 'Magento\Staging\Model\Update\VersionHistory';

    public function __construct(
        private readonly Manager $modules,
        private readonly ObjectManagerInterface $objects
    ) {
    }

    public function getLiveVersionId(): ?int
    {
        if (!$this->modules->isEnabled('Magento_Staging')) {
            return null;
        }

        try {
            // VersionManager uses this service for the applied version outside a staging preview.
            $version = $this->objects->create(self::VERSION_HISTORY)->getCurrentId();
        } catch (\Throwable) {
            return null;
        }

        if (!is_int($version) && !is_string($version)) {
            return null;
        }

        $id = filter_var($version, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id === false ? null : $id;
    }
}
