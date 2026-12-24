<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\{Archive, Profile, Queue, Sample, Storage, Worker};
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
if (($argv[2] ?? '') !== '--isolated-test' || !isset($argv[1]) || !is_file($argv[1] . '/app/bootstrap.php')) {
    fwrite(STDERR, "Run with a disposable installation and an empty export workspace.\n");
    exit(2);
}
chdir($argv[1]);
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$storage = $om->get(Storage::class);
$db = $storage->db();
$resource = $om->get(ResourceConnection::class);
$profile = $om->get(Profile::class);
$sample = $om->get(Sample::class);
$queue = $om->get(Queue::class);
$worker = $om->create(Worker::class, ['logger' => new Psr\Log\NullLogger()]);
$archive = $om->get(Archive::class);
$check = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$reject = static function (callable $call): void {
    try {
        $call();
    } catch (LocalizedException $error) {
        return;
    }
    throw new RuntimeException('Invalid profile accepted.');
};
$workspace = BP . '/var/kramkit_order_export';
$check(
    !$storage->profiles() && !$storage->history() && !$db->getTransactionLevel()
    && !is_link($workspace) && (!is_dir($workspace) || count(scandir($workspace)) === 2),
    'Use a disposable installation with an empty export workspace.'
);
foreach (['profile', 'revision', 'job', 'member', 'mark'] as $name) {
    $engine = $db->fetchOne('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :name', ['name' => $storage->table($name)]);
    $check(strtoupper((string)$engine) === 'INNODB', 'Transactional export tables are required.');
}
$ids = array_map('intval', $db->fetchCol($db->select()->from($resource->getTableName('sales_order'), 'entity_id')->order('entity_id')->limit(3)));
$check(count($ids) === 3, 'At least three orders are required.');
$base = ['name' => 'Encoding test', 'entity' => 'order', 'format' => 'csv', 'enabled' => true,
    'mode' => 'all', 'split' => 2, 'zip' => true, 'columns' => [
        ['field' => '@constant', 'label' => 'Value', 'fallback' => 'Café'],
        ['field' => '@constant', 'label' => 'Formula', 'fallback' => '=1+1'],
    ]];
$reject(fn () => $profile->validate(array_replace($base, ['encoding' => 'unsupported'])));
$reject(fn () => $profile->validate(array_replace($base, ['encoding' => 'windows-1252', 'bom' => true])));
foreach (['json', 'jsonl', 'xml', 'xlsx', 'fixed'] as $format) {
    $reject(fn () => $profile->validate(array_replace($base, ['format' => $format, 'encoding' => 'utf-16le'])));
}
$jobs = [];
$db->beginTransaction();
try {
    foreach ([['utf-16le', true], ['windows-1252', false]] as [$encoding, $bom]) {
        $p = $storage->save($profile->validate(array_replace($base, ['encoding' => $encoding, 'bom' => $bom])), 'test');
        $result = $sample->create($p, $ids);
        $bytes = base64_decode($result['data'], true);
        $check(is_string($bytes) && $result['rows'] === 3 && $result['bytes'] === strlen($bytes), 'Sample metadata mismatch.');
        $marker = "\xFF\xFE";
        $check(str_starts_with($bytes, $marker) === $bom, 'Sample BOM mismatch.');
        $decoded = iconv($encoding, 'UTF-8', $bom ? substr($bytes, 2) : $bytes);
        $check(is_string($decoded) && str_contains($decoded, 'Café') && str_contains($decoded, "'=1+1"), 'Sample content mismatch.');
        $job = $queue->enqueue($p['id'], 'test', $ids);
        $jobs[] = $job;
        $run = $worker->act($job);
        $check($run['status'] === 'complete' && (int)$run['row_count'] === 3, 'Encoded job failed.');
        $zip = new ZipArchive();
        $check($zip->open($archive->verified($run)) === true, 'Cannot open encoded archive.');
        try {
            $manifest = json_decode($zip->getFromName('manifest.json'), true, 16, JSON_THROW_ON_ERROR);
            $check($manifest['encoding'] === $encoding && $manifest['bom'] === $bom && count($manifest['parts']) === 2, 'Manifest encoding mismatch.');
            foreach ($manifest['parts'] as $part) {
                $data = $zip->getFromName($part['file']);
                $check(is_string($data) && hash('sha256', $data) === $part['sha256'], 'Part checksum mismatch.');
                $check(str_starts_with($data, $marker) === $bom, 'Part BOM mismatch.');
                $text = iconv($encoding, 'UTF-8', $bom ? substr($data, 2) : $data);
                $check(is_string($text) && str_contains($text, 'Café') && str_contains($text, "'=1+1"), 'Part content mismatch.');
            }
        } finally {
            $zip->close();
        }
    }
    $bad = $base;
    $bad['columns'][0]['fallback'] = '😀';
    $bad = $storage->save($profile->validate(array_replace($bad, ['encoding' => 'windows-1252'])), 'test');
    try {
        $sample->create($bad, $ids);
        throw new LogicException('Unrepresentable sample accepted.');
    } catch (LocalizedException $error) {
        $check(!str_contains($error->getMessage(), '😀'), 'Error disclosed source data.');
    }
    $job = $queue->enqueue($bad['id'], 'test', $ids);
    $jobs[] = $job;
    $failed = $worker->act($job);
    $check($failed['status'] === 'failed' && empty($failed['filename']) && empty($failed['sha256'])
        && !file_exists($workspace . '/' . $job), 'Unrepresentable job was published or left artifacts.');
} finally {
    try {
        foreach ($jobs as $job) {
            $archive->remove((int)$job);
        }
    } finally {
        $db->rollBack();
    }
}
$check(!$storage->profiles() && !$storage->history() && (!is_dir($workspace) || count(scandir($workspace)) === 2), 'Test cleanup failed.');
echo "Encoding workflow checks passed.\n";
