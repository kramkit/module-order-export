<?php

declare(strict_types=1);

use KramKit\OrderExport\Api\ExportInterface;
use KramKit\OrderExport\Model\{Archive, Mapper, Profile, Queue, Recipes, Storage, Worker};
use KramKit\OrderExport\Model\Delivery\Destinations;
use KramKit\OrderExport\Observer\SalesChange;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Webapi\ServiceOutputProcessor;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
if (($argv[2] ?? '') !== '--isolated-test' || !is_file($argv[1] . '/app/bootstrap.php')) {
    fwrite(STDERR, "Run with a disposable installation and an empty export workspace.\n");
    exit(2);
}
chdir($argv[1]);
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(Magento\Framework\App\State::class)->setAreaCode('webapi_rest');
$om->configure($om->get(Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load('webapi_rest'));
$s = $om->get(Storage::class);
$db = $s->db();
$worker = $om->create(Worker::class, ['logger' => new Psr\Log\NullLogger()]);
$queue = $om->get(Queue::class);
$archive = $om->get(Archive::class);
$mapper = $om->get(Mapper::class);
$validator = $om->get(Profile::class);
$api = $om->get(ExportInterface::class);
$recipes = $om->get(Recipes::class)->all();
$check = static function ($value, $label) {
    if (!$value) {
        throw new RuntimeException($label);
    }
};
$reject = static function (callable $fn) {
    try {
        $fn();
    } catch (LocalizedException $error) {
        return;
    }
    throw new RuntimeException('Invalid input was accepted.');
};
$check(!$s->profiles() && !$s->history() && !$db->getTransactionLevel(), 'Use a fresh export workspace.');
$resource = $om->get(Magento\Framework\App\ResourceConnection::class);
$orderIds = $db->fetchCol($db->select()->from($resource->getTableName('sales_order'), 'entity_id')->order('entity_id')->limit(3));
$check(count($orderIds) === 3, 'At least three orders are required.');
$base = $recipes[0];
$check(count($recipes) === 20, 'Recipe validation failed.');
$reject(fn () => $validator->validate(array_replace($base, ['prefix' => '../escape'])));
foreach (['../{run}', 'missing-run', '{run}_{unknown}', '{run}' . str_repeat('x', 135)] as $bad) {
    $reject(fn () => $validator->validate(array_replace($base, ['naming' => $bad])));
}
foreach (['{{payment.cc_number}}', '{{order.increment_id + 1}}', '{{unknown}}', str_repeat('{{order.status}}', 17)] as $bad) {
    $reject(fn () => $validator->validate(array_replace($base, [
        'columns' => [['field' => '@template', 'template' => $bad, 'label' => 'Composite']]
    ])));
}
$reject(fn () => $validator->validate(array_replace($base, ['columns' => [['field' => 'payment.cc_number', 'label' => 'Unsafe']]])));
$reject(fn () => $validator->validate(array_replace($base, ['columns' => [$base['columns'][0], $base['columns'][0]]])));
$deep = $recipes[18];
$deep['lines']['lines']['key'] = $deep['lines']['columns'][0]['label'];
$reject(fn () => $validator->validate($deep));
$deep = $recipes[18];
$deep['lines']['lines']['lines'] = $deep['lines']['lines'];
$reject(fn () => $validator->validate($deep));
$reject(fn () => Queue::selection(['1', '']));
$reject(fn () => $api->enqueue(1, 1, 'selected', []));
$check(Queue::slot(
    ['schedule' => 'daily', 'timezone' => 'Europe/Paris', 'time' => '06:00'],
    new DateTimeImmutable('2026-03-16 04:59 UTC')
) === null, 'Daily start time ignored.');
$check(Queue::slot(
    ['schedule' => 'daily', 'timezone' => 'Europe/Paris', 'time' => '06:00'],
    new DateTimeImmutable('2026-03-16 05:00 UTC')
) === 'daily-2026-03-16', 'Time zone ignored.');
$db->beginTransaction();
try {
    $base = array_replace($base, ['mode' => 'new', 'enabled' => true, 'split' => 2, 'zip' => true]);
    $base = $s->save($validator->validate($base), 'test');
    $audit = $mapper->audit($base, $orderIds, 2);
    $check($audit['partial'] && $audit['scanned'] === 2 && !$audit['invalid'] && $audit['totals'], 'Audit controls failed.');
    $id = $base['id'];
    $run = $api->enqueue($id, 1, 'selected', $orderIds);
    $edit = $s->save(array_replace($base, ['format' => 'jsonl']), 'test');
    $check($edit['revision'] === 2 && count($s->versions($id)) === 2, 'Wrong revision.');
    $result = $worker->act($run);
    $check($result['status'] === 'complete' && (int)$result['row_count'] === 3, 'Selected run failed.');
    $metadata = $om->get(ServiceOutputProcessor::class)->process($api->status($run), ExportInterface::class, 'status');
    $check($metadata['status'] === 'complete' && $metadata['row_count'] === 3 && !isset($metadata['selection']), 'REST contract.');
    $zip = new ZipArchive();
    $check($zip->open($archive->verified($result)) === true, 'ZIP open failed.');
    $manifest = json_decode($zip->getFromName('manifest.json'), true, 16, JSON_THROW_ON_ERROR);
    $check(count($manifest['parts']) === 2 && $manifest['revision'] === 1, 'Split or snapshot mismatch.');
    foreach ($manifest['parts'] as $entry) {
        $check(str_ends_with($entry['file'], '.xlsx') &&
            hash('sha256', $zip->getFromName($entry['file'])) === $entry['sha256'], 'Part checksum failed.');
    }
    $zip->close();
    $check(count($s->history($id, (int)$orderIds[0])) === 1, 'Missing order trace.');
    $check(!$mapper->preview($edit, $orderIds)['rows'], 'Delivered rows still visible in new mode.');
    $changes = array_replace($edit, ['mode' => 'changed']);
    $check(!$mapper->preview($changes, $orderIds)['rows'], 'A format-only change triggered a resend.');
    $check(!$mapper->audit($changes, $orderIds)['scanned'], 'Audit controls affected the comparison.');
    $changes['columns'][0]['prefix'] = 'WEB-';
    $check($mapper->audit($changes, $orderIds)['scanned'] === 3, 'Mapped changes were skipped.');
    $next = $queue->enqueue($id, 'test', $orderIds, 2);
    $check($worker->act($next)['status'] === 'empty', 'Repeat export was not empty.');
    $changes = $s->save($changes, 'test');
    $changedJob = $worker->act($queue->enqueue($id, 'test', [$orderIds[0]]));
    $check($changedJob['status'] === 'complete' && $mapper->audit($changes, $orderIds)['scanned'] === 2, 'Change baseline mismatch.');
    $all = array_replace($changes, ['mode' => 'all', 'event' => 'shipment', 'schedule' => '15min']);
    $all = $s->save($all, 'test');
    $instant = new DateTimeImmutable('2026-05-01 03:00 UTC');
    $queue->schedule($instant);
    $queue->schedule($instant->modify('+12 minutes'));
    $check(count($s->history($id)) === 4, 'Schedule duplicated.');
    $scheduled = (int)$s->history($id)[0]['job_id'];
    $worker->act($scheduled, 'cancel', 'test');
    $event = new Magento\Framework\Event(['shipment' => new Magento\Framework\DataObject(['order_id' => $orderIds[0]])]);
    $event->setName('sales_order_shipment_save_commit_after');
    $om->get(SalesChange::class)->execute(new Magento\Framework\Event\Observer(['event' => $event]));
    $eventJob = $s->history($id)[0];
    $check($eventJob['actor'] === 'event/shipment' && $eventJob['selected'] === 1, 'Event routing failed.');
    $check($worker->drain() === 1 && $s->job((int)$eventJob['job_id'])['status'] === 'complete', 'Event processing failed.');
    $bad = $recipes[0];
    $bad['enabled'] = true;
    $bad['columns'] = [['field' => '@constant', 'label' => 'External ID', 'required' => true]];
    $bad = $s->save($validator->validate($bad), 'test');
    $check($mapper->audit($bad, $orderIds)['invalid'] === 3, 'Missing values not detected.');
    $failed = $worker->act($queue->enqueue($bad['id'], 'test', $orderIds));
    $check($failed['status'] === 'failed' && !$failed['filename'] && !$s->history($bad['id'], (int)$orderIds[0]), 'Invalid file published.');
    $config = $om->create(DeploymentConfig::class, ['overrideData' => [
        'kramkit_order_export' => ['destinations' => [
            'offline' => ['label' => 'Offline test', 'type' => 'https', 'url' => 'invalid']
        ]]
    ]]);
    $destinations = $om->create(Destinations::class, ['deploymentConfig' => $config]);
    $remoteValidator = $om->create(Profile::class, ['destinations' => $destinations]);
    $offline = $om->create(Worker::class, ['profiles' => $remoteValidator, 'destinations' => $destinations, 'logger' => new Psr\Log\NullLogger()]);
    $remote = $remoteValidator->validate(array_replace($recipes[0], ['enabled' => true, 'destination' => 'offline', 'mode' => 'new']));
    $remote = $s->save($remote, 'test');
    $held = $queue->enqueue($remote['id'], 'test', $orderIds);
    $waiting = $queue->enqueue($remote['id'], 'test', $orderIds);
    $before = $offline->act($held);
    $check($before['status'] === 'held' && $offline->drain() === 0, 'Unconfirmed delivery must pause processing.');
    $attention = $s->history($remote['id'], 0, 0, true);
    $check(count($attention) === 1 && $attention[0]['destination'] === 'offline', 'Delivery context missing.');
    $retry = $offline->act($held, 'retry', 'test');
    $check((int)$retry['attempts'] === 2 && $retry['sha256'] === $before['sha256'], 'Retry rebuilt the file.');
    $check(count($mapper->preview($remote, $orderIds)['rows']) === 3, 'Pending rows marked early.');
    $offline->act($held, 'confirm', 'test');
    $check($offline->act($waiting)['status'] === 'empty', 'Receipt did not release queue correctly.');
    file_put_contents($archive->verified($result), 'tamper');
    $reject(fn () => $archive->verified($result));
    $s->update($run, ['expires_at' => '2000-01-01 00:00:00']);
    $check($worker->purge() === 1 && !$s->job($run)['filename'], 'Expired export still available.');
    $reject(fn () => $s->save($base, 'test'));
} finally {
    try {
        foreach ($s->history() as $job) {
            if (in_array($job['actor'], ['test', 'schedule', 'event/shipment'], true) || str_starts_with($job['actor'], 'api/')) {
                $archive->remove((int)$job['job_id']);
            }
        }
    } finally {
        $db->rollBack();
    }
}
$check(!$s->profiles() && !$s->history(), 'Unexpected persistent test data.');
echo "Workflow, revision, archive, scheduling, event, new-only, recovery and REST service checks passed.\n";
