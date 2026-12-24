<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use KramKit\OrderExport\Model\Output\Writer;
use Magento\Framework\Exception\LocalizedException;

final class Sample
{
    public function __construct(private Mapper $mapper, private Output\FileWriter $writer)
    {
    }

    /** Generate a private, unpartitioned sample with the same serializer as the actual run. */
    public function create(array $profile, array $ids): array
    {
        $rows = [];
        $size = 0;
        $limit = in_array($profile['format'], Output\TemplateOutput::FORMATS, true) && $profile['split']
            ? min(10, $profile['split']) : 10;
        foreach ($this->mapper->mapped($profile, $ids, 0) as $row) {
            if ($row['issues']) {
                throw new LocalizedException(__('Row %1. %2', $row['id'], $row['issues'][0]));
            }
            $size += strlen(json_encode($row['values'], JSON_THROW_ON_ERROR));
            if ($size > 2097152) {
                throw new LocalizedException(__('The sample is too large. Narrow the order selection or use a private export.'));
            }
            $rows[] = $row['values'];
            if (count($rows) === $limit) {
                break;
            }
        }
        if (!$rows) {
            throw new LocalizedException(__('No rows match the current selection.'));
        }
        $dir = sys_get_temp_dir() . '/' . bin2hex(random_bytes(16));
        if (!mkdir($dir, 0700)) {
            throw new LocalizedException(__('Cannot prepare a private sample.'));
        }
        $path = $dir . '/sample';
        try {
            $this->writer->write($path, $profile, $rows);
            if (filesize($path) > 4194304) {
                throw new LocalizedException(__('The sample exceeds 4 MiB. Narrow the selection.'));
            }
            $bytes = file_get_contents($path);
            if ($bytes === false) {
                throw new LocalizedException(__('Could not read the sample.'));
            }
            $ext = Writer::extension($profile);
            return [
                'name' => $profile['prefix'] . '-sample.' . $ext,
                'rows' => count($rows),
                'bytes' => strlen($bytes),
                'data' => base64_encode($bytes)
            ];
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            rmdir($dir);
        }
    }
}
