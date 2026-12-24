<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use KramKit\OrderExport\Model\Output\Writer;
use KramKit\OrderExport\Model\Source\Reader;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\LocalizedException;

final class Archive
{
    private const ROOT = 'kramkit_order_export';

    public function __construct(
        private DirectoryList $paths,
        private Mapper $mapper,
        private Storage $storage,
        private Output\FileWriter $writer,
        private Reader $reader
    ) {
    }

    private function directory(int $id): string
    {
        $base = $this->paths->getPath(DirectoryList::VAR_DIR) . '/' . self::ROOT;
        $dir = $base . '/' . $id;
        if ($id < 1 || is_link($base) || is_link($dir)) {
            throw new \RuntimeException('Invalid archive directory.');
        }
        return $dir;
    }

    public function verified(array $job): string
    {
        $path = $this->directory((int)$job['job_id']) . '/artifact';
        if (
            !$job['sha256'] || !$job['expires_at'] || $job['expires_at'] <= gmdate('Y-m-d H:i:s')
            || is_link($path) || !is_file($path) || !hash_equals($job['sha256'], (string)hash_file('sha256', $path))
        ) {
            throw new LocalizedException(__('This file is missing, expired or changed. Check the archive.'));
        }
        return $path;
    }

    public function relative(int $id): string
    {
        return self::ROOT . '/' . $id . '/artifact';
    }

    public function remove(int $id): void
    {
        $dir = $this->directory($id);
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \FilesystemIterator($dir) as $file) {
            if (!$file->isDir() && !unlink($file->getPathname())) {
                throw new \RuntimeException('Archive cleanup failed.');
            }
        }
        if (!rmdir($dir)) {
            throw new \RuntimeException('Archive cleanup failed.');
        }
    }

    public function build(int $id, array $p, array $selection): array
    {
        $bound = $this->reader->maxId($p['entity']);
        if (!$bound) {
            return [];
        }
        $rows = $this->mapper->mapped($p, $selection, $bound);
        if ($rows->current() === null) {
            return [];
        }
        $dir = $this->directory($id);
        if (!mkdir($dir, 0700, true)) {
            throw new \RuntimeException('Cannot create archive directory.');
        }
        $stem = Pattern::stem($p, $id, time());
        $ext = Writer::extension($p);
        $manifest = ['profile' => $p['id'], 'revision' => $p['revision'], 'run' => $id,
            'entity' => $p['entity'], 'max_source_id' => $bound, 'columns' => array_column($p['columns'], 'label'),
            'parts' => []];
        if (in_array($p['format'], ['csv', 'tsv', 'txt'], true)) {
            $manifest['encoding'] = $p['encoding'] ?? 'utf-8';
            $manifest['bom'] = $p['bom'];
        }
        if (isset($p['lines'])) {
            $manifest['lines'] = $this->schema($p['lines']);
        }
        $total = 0;
        $i = 0;
        $pool = in_array($p['format'], Output\TemplateOutput::FORMATS, true)
            ? new Output\EncoderPool($p['format'], $p['workers']) : null;
        try {
            do {
                ++$i;
                if ($i > 10000) {
                    throw new LocalizedException(__('More than 10,000 parts. Increase the rows per file.'));
                }
                $name = $stem . ($p['split'] ? sprintf('-%04d', $i) : '') . '.' . $ext;
                $file = $dir . '/' . $name;
                $part = $this->part($id, $rows, $p['split']);
                $count = $pool
                    ? Output\TemplateOutput::submit($pool, $file, $p, $part)
                    : $this->writer->write($file, $p, $part);
                $total += $count;
                if ($p['zip']) {
                    $manifest['parts'][] = ['file' => $name, 'rows' => $count];
                }
            } while ($p['split'] && $rows->valid());
            $pool?->finish();
        } finally {
            $pool?->close();
        }
        foreach ($manifest['parts'] as $index => $entry) {
            $manifest['parts'][$index]['sha256'] = hash_file('sha256', $dir . '/' . $entry['file']);
        }
        $manifest['rows'] = $total;
        $artifact = $dir . '/artifact';
        if ($p['zip']) {
            $name = $stem . '.zip';
            $this->pack($dir, $manifest);
            $file = $dir . '/packed';
        }
        if (!rename($file, $artifact) || !chmod($artifact, 0600)) {
            throw new \RuntimeException('Cannot finalize archive.');
        }
        return ['filename' => $name, 'bytes' => filesize($artifact), 'row_count' => $total,
            'sha256' => hash_file('sha256', $artifact), 'expires_at' => gmdate('Y-m-d H:i:s', time() + $p['retention'] * 86400)];
    }

    private function schema(array $mapping): array
    {
        $result = ['key' => $mapping['key'], 'entity' => $mapping['entity'],
            'row' => $mapping['row'], 'columns' => array_column($mapping['columns'], 'label')];
        if (isset($mapping['lines'])) {
            $result['lines'] = $this->schema($mapping['lines']);
        }
        return $result;
    }

    private function part(int $id, \Generator $rows, int $limit): \Generator
    {
        $batch = [];
        for ($i = 0; $rows->valid() && (!$limit || $i < $limit); $i++, $rows->next()) {
            $row = $rows->current();
            if ($row['issues']) {
                throw new LocalizedException(__('Source row %1. %2', $row['id'], $row['issues'][0]));
            }
            $batch[] = ['job_id' => $id, 'source_id' => $row['id'], 'order_id' => $row['order'],
                'fingerprint' => $row['fingerprint']];
            if (count($batch) === 500) {
                $this->storage->db()->insertMultiple($this->storage->table('member'), $batch);
                $batch = [];
            }
            yield $row['values'];
        }
        if ($batch) {
            $this->storage->db()->insertMultiple($this->storage->table('member'), $batch);
        }
    }

    private function pack(string $dir, array $manifest): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($dir . '/packed', \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new \RuntimeException('Cannot create ZIP.');
        }
        try {
            foreach ($manifest['parts'] as $entry) {
                if (!$zip->addFile($dir . '/' . $entry['file'], $entry['file'])) {
                    throw new \RuntimeException('Cannot add export part.');
                }
            }
            if (!$zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR))) {
                throw new \RuntimeException('Cannot add manifest.');
            }
        } catch (\Throwable $e) {
            $zip->close();
            throw $e;
        }
        if (!$zip->close()) {
            throw new \RuntimeException('Cannot finish ZIP.');
        }
        foreach ($manifest['parts'] as $entry) {
            unlink($dir . '/' . $entry['file']);
        }
    }
}
