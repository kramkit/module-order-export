<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\{Archive, Mapper, Profile, Queue, Storage, Worker};
use KramKit\OrderExport\Model\Output\TemplateOutput;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
if (($argv[2] ?? '') !== '--isolated-test' || !is_file($argv[1] . '/app/bootstrap.php')) {
    throw new RuntimeException('Run on a disposable Magento installation with --isolated-test.');
}
chdir($argv[1]);
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$s = $om->get(Storage::class);
$db = $s->db();
$queue = $om->get(Queue::class);
$worker = $om->create(Worker::class, ['logger' => new Psr\Log\NullLogger()]);
$archive = $om->get(Archive::class);
$validator = $om->get(Profile::class);
$mapper = $om->get(Mapper::class);
$check = static function (bool $ok, string $reason): void {
    if (!$ok) {
        throw new RuntimeException($reason);
    }
};
$workspace = BP . '/var/kramkit_order_export';
$check(!$s->profiles() && !$s->history() && !$db->getTransactionLevel()
    && !is_link($workspace) && (!is_dir($workspace) || count(scandir($workspace)) === 2), 'Expected an empty export workspace.');
foreach (['profile', 'revision', 'job', 'member', 'mark'] as $name) {
    $engine = $db->fetchOne(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :name',
        ['name' => $s->table($name)]
    );
    $check(strtoupper((string)$engine) === 'INNODB', 'Transactional tables are required.');
}
$table = $om->get(ResourceConnection::class)->getTableName('sales_order');
$orders = $db->fetchPairs($db->select()->from($table, ['entity_id', 'increment_id'])->order('entity_id')->limit(7));
$ids = array_keys($orders);
$check(count($ids) === 7, 'Seven test orders are required.');
$base = ['name' => 'Template integration', 'columns' => [['field' => 'order.increment_id', 'label' => 'Number']],
    'entity' => 'order', 'format' => 'twig', 'mode' => 'changed', 'enabled' => true, 'template_extension' => 'txt',
    'document_template' => '{% for row in records %}{{ row.Number }};{% endfor %}'];
$reject = static function (callable $work, string $match = '') use ($check): void {
    try {
        $work();
    } catch (LocalizedException $error) {
        $check(
            !str_contains($error->getMessage(), 'private-sample') && str_contains($error->getMessage(), $match),
            'Template diagnostic mismatch.'
        );
        return;
    }
    throw new RuntimeException('Invalid template settings were accepted.');
};
foreach (
    [
    ['workers' => 0], ['workers' => 5], ['workers' => 2], ['template_extension' => 'php'],
    ['split' => 5001], ['document_template' => ' '], ['document_template' => str_repeat('é', 32769)],
    ['document_template' => "{% include 'private-sample' %}"], ['document_template' => '{{ records[0].Missing }}'],
    ['format' => 'xslt', 'document_template' => '<!DOCTYPE x><x/>']
    ] as $patch
) {
    $reject(fn () => $validator->validate(array_replace($base, $patch)));
}
$reject(fn () => $validator->validate(array_replace($base, ['document_template' => "private-sample\n{{ broken"])), 'line 2');
$check(
    $validator->validate(array_replace($base, ['document_template' => str_repeat('é', 32768)]))['workers'] === 1,
    'Valid template size boundary failed.'
);
$temporary = sys_get_temp_dir() . '/' . bin2hex(random_bytes(16));
try {
    $reject(fn () => TemplateOutput::write($temporary, $base, array_fill(0, 5001, ['abc'])), '5,000');
    $reject(fn () => TemplateOutput::write($temporary, $base, array_fill(0, 4096, [str_repeat('x', 2048)])), '8 MiB');
    $wide = array_replace($base, ['columns' => array_map(static fn ($n) => ['label' => 'F' . $n], range(1, 200))]);
    $reject(fn () => TemplateOutput::write($temporary, $wide, array_fill(0, 501, array_fill(0, 200, 'a'))), '100,000');
    $expanded = array_replace($base, [
        'document_template' => '{% for row in records %}{{ row.Number }}{{ row.Number }}{{ row.Number }}{% endfor %}'
    ]);
    $reject(fn () => TemplateOutput::write($temporary, $expanded, array_fill(0, 3000, [str_repeat('z', 2048)])), '16 MiB');
    $empty = array_replace($base, ['document_template' => '{% if false %}never{% endif %}']);
    $reject(fn () => TemplateOutput::write($temporary, $empty, [['abc']]), 'empty document');
    $check(!file_exists($temporary), 'Failed template left a partial file.');
} finally {
    if (is_file($temporary)) {
        unlink($temporary);
    }
}
$jobs = [];
$run = static function (array $profile) use (&$jobs, $queue, $worker, $ids): array {
    $id = $queue->enqueue($profile['id'], 'test', $ids, $profile['revision']);
    $jobs[] = $id;
    return $worker->act($id);
};
$db->beginTransaction();
try {
    foreach (['twig', 'xslt'] as $format) {
        $input = array_replace($base, ['workers' => 3, 'split' => 2, 'format' => $format]);
        if ($format === 'xslt') {
            $input['template_extension'] = 'xml';
            $input['document_template'] = <<<'XML'
                <xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
                  <xsl:template match="/">
                    <feed><xsl:for-each select="records/record"><id><xsl:value-of select="field[@name='Number']"/></id></xsl:for-each></feed>
                  </xsl:template>
                </xsl:stylesheet>
                XML;
        }
        $profile = $s->save($validator->validate($input), 'test');
        $job = $run($profile);
        $check($job['status'] === 'complete' && (int)$job['row_count'] === 7, 'Split template failed.');
        $zip = new ZipArchive();
        $check($zip->open($archive->verified($job)) === true, 'Could not open split output.');
        try {
            $manifest = json_decode($zip->getFromName('manifest.json'), true, 16, JSON_THROW_ON_ERROR);
            $check(array_column($manifest['parts'], 'rows') === [2, 2, 2, 1], 'Unexpected part sizes.');
            $received = [];
            foreach ($manifest['parts'] as $part) {
                $bytes = $zip->getFromName($part['file']);
                $check(str_ends_with($part['file'], '.' . $profile['template_extension'])
                    && hash_equals($part['sha256'], hash('sha256', $bytes)), 'Part checksum or extension mismatch.');
                if ($format === 'xslt') {
                    foreach (simplexml_load_string($bytes)->id as $number) {
                        $received[] = (string)$number;
                    }
                } else {
                    array_push($received, ...explode(';', rtrim($bytes, ';')));
                }
            }
            $check($received === array_values($orders), 'Parallel template output changed order or repeated rows.');
        } finally {
            $zip->close();
        }
        $check($run($profile)['status'] === 'empty', 'Unchanged template was exported again.');
        $profile['document_template'] .= "\n";
        $check($mapper->audit($profile, $ids)['scanned'] === 7, 'Template changes did not invalidate the delivery baseline.');
    }
    // A data-dependent failure happens after earlier parts and membership writes have succeeded.
    $problem = array_replace($base, ['workers' => 2, 'split' => 1,
        'document_template' => '{% if records[0].Number == ' . json_encode((string)end($orders), JSON_THROW_ON_ERROR)
            . ' %}{{ records[0].Missing }}{% else %}OK{% endif %}']);
    $profile = $s->save($validator->validate($problem), 'test');
    $failed = $run($profile);
    $check($failed['status'] === 'failed' && !$failed['filename']
        && !file_exists($workspace . '/' . $failed['job_id']), 'Partial template run was published.');
    foreach (['mark', 'member'] as $type) {
        $check(!$db->fetchOne($db->select()->from($s->table($type), ['job_id'])
            ->where('job_id = ?', $failed['job_id'])->limit(1)), 'Failed run retained a delivery mark or member.');
    }
} finally {
    try {
        foreach ($jobs as $id) {
            $archive->remove($id);
        }
    } finally {
        $db->rollBack();
    }
}
$check(!$s->profiles() && !$s->history() && count(scandir($workspace)) === 2, 'Template workspace was not cleaned.');
echo "Template limits, line diagnostics, parallel parts, checksums, delivery history and failure rollback verified.\n";
