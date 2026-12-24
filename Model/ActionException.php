<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use Magento\Framework\Exception\LocalizedException;

/** Only errors written here by the module may be shown in run history. */
final class ActionException extends LocalizedException
{
}
