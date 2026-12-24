<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Output;

use Magento\Framework\Exception\LocalizedException;

/** Finish each delimited part before calculating its checksum or delivering a sample. */
final class FileWriter
{
    public function __construct(private Writer $writer)
    {
    }

    public function write(string $path, array $profile, iterable $rows): int
    {
        $encoding = $profile['encoding'] ?? 'utf-8';
        if ($encoding === 'utf-8') {
            return $this->writer->write($path, $profile, $rows);
        }
        $bom = $profile['bom'];
        $profile['bom'] = false;
        $count = $this->writer->write($path, $profile, $rows);
        try {
            Encoding::convert($path, $encoding, $bom);
        } catch (\RuntimeException $error) {
            throw new LocalizedException(
                __('Could not write %1 without data loss. Check disk space and try UTF-8.', $encoding),
                $error
            );
        }
        return $count;
    }
}
