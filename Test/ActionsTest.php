<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\{Archive, Export, PostDelivery, Profile, Queue, SalesActions, SalesActionsFactory, Storage, Worker};
use KramKit\OrderExport\Model\Delivery\Destinations;
use Magento\Framework\App\{Bootstrap, DeploymentConfig, ResourceConnection};
use Magento\Framework\Exception\LocalizedException;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
if (($argv[2] ?? '') !== '--isolated-test' || !isset($argv[1]) || !is_file($argv[1] . '/app/bootstrap.php')) {
    exit(2);
}
chdir($argv[1]);
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$s = $om->get(Storage::class);
$db = $s->db();
$queue = $om->get(Queue::class);
$archive = $om->get(Archive::class);
$check = static function (bool $ok, string $test): void {
    if (!$ok) {
        throw new RuntimeException($test);
    }
};
$reject = static function (callable $call): void {
    try {
        $call();
    } catch (LocalizedException) {
        return;
    }
    throw new RuntimeException('An unsafe operation was permitted.');
};
$workspace = BP . '/var/kramkit_order_export';
$check(!$s->profiles() && !$s->history() && !$db->getTransactionLevel() && !is_link($workspace)
    && (!is_dir($workspace) || count(scandir($workspace)) === 2), 'Use a disposable, empty workspace.');
$config = $om->create(DeploymentConfig::class, ['overrideData' => [
    'kramkit_order_export' => ['destinations' => [
        'offline' => ['label' => 'No network', 'type' => 'https', 'url' => 'invalid']
    ], 'alerts' => []]
]]);
$destinations = $om->create(Destinations::class, ['deploymentConfig' => $config]);
$profile = $om->create(Profile::class, ['destinations' => $destinations]);
$base = ['name' => 'Order test', 'entity' => 'order', 'enabled' => true, 'store_ids' => [1],
    'columns' => [['field' => 'order.increment_id', 'label' => 'Number']],
    'actions' => ['note' => 'Receipt checked'], 'event' => 'order', 'destination' => 'offline'];
foreach (
    [
    ['entity' => 'item'], ['store_ids' => []], ['store_ids' => [0]],
    ['actions' => ['invoice' => 'true']], ['actions' => ['ship' => true]],
    ['actions' => ['note' => '<a>']], ['actions' => ['cancel' => true]]
    ] as $patch
) {
    $reject(fn () => $profile->validate(array_replace($base, $patch)));
}
$definition = $profile->validate($base);
$orders = $om->get(ResourceConnection::class)->getTableName('sales_order');
$tables = $jobs = [];
$mock = new class ($s, $orders, $queue) extends SalesActions {
    public int $failure = 4;
    public function __construct(private Storage $storage, private string $table, private Queue $queue)
    {
    }

    public function apply(int $orderId, array $actions, int $jobId): void
    {
        $this->storage->db()->update($this->table, ['test_count' => new Zend_Db_Expr('test_count + 1')], ['entity_id = ?' => $orderId]);
        $this->queue->changed('order', $orderId);
        if ($orderId === $this->failure) {
            throw new RuntimeException('Private failure details');
        }
    }
};
$factory = new class ($mock) extends SalesActionsFactory {
    public function __construct(private SalesActions $service)
    {
    }

    public function create(array $data = []): SalesActions
    {
        return $this->service;
    }
};
$post = $om->create(PostDelivery::class, ['actions' => $factory]);
$worker = $om->create(Worker::class, [
    'profiles' => $profile, 'postDelivery' => $post, 'destinations' => $destinations, 'logger' => new Psr\Log\NullLogger()
]);
try {
    // Real commits and rollbacks on session-local tables only.
    foreach (['profile', 'revision', 'job', 'member', 'mark'] as $name) {
        $table = $db->quoteIdentifier($s->table($name));
        $schema = $db->fetchRow("SHOW CREATE TABLE $table")['Create Table'];
        $schema = preg_replace('/,\s*CONSTRAINT [^\r\n]+/', '', $schema);
        $check(str_starts_with($schema, 'CREATE TABLE ') && !str_contains($schema, 'FOREIGN KEY'), 'Unexpected table definition.');
        $db->query('CREATE TEMPORARY TABLE ' . substr($schema, strlen('CREATE TABLE ')));
        $tables[] = $table;
    }
    $quoted = $db->quoteIdentifier($orders);
    $db->query("CREATE TEMPORARY TABLE $quoted (entity_id INT PRIMARY KEY, store_id INT, increment_id VARCHAR(40),
        test_count INT DEFAULT 0) ENGINE=InnoDB");
    $tables[] = $quoted;
    foreach (range(1, 35) as $n) {
        $db->insert($orders, ['entity_id' => $n, 'store_id' => 1, 'increment_id' => 'R' . $n]);
    }
    $p = $s->save($definition, 'test');
    $reject(fn () => $om->get(Export::class)->enqueue($p['id'], 1, 'all'));
    $jobs[] = $job = $queue->enqueue($p['id'], 'test');
    $jobs[] = $next = $queue->enqueue($p['id'], 'test', [1, 4], 1, true);
    $attempt = $worker->act($job);
    $check($attempt['status'] === 'held' && !(int)$db->fetchOne("SELECT SUM(test_count) FROM $quoted"), 'Actions ran before delivery.');
    $failed = $worker->act($job, 'confirm', 'test');
    $check($failed['status'] === 'action_failed' && !str_contains($failed['message'], 'Private')
        && str_contains($failed['message'], 'ID 4') && $s->health()['action_failed'] === 1, 'Unsafe failure state.');
    $check(
        (int)$db->fetchOne("SELECT SUM(test_count) FROM $quoted") === 3 && count($s->history()) === 2,
        'Failed order did not roll back or the profile scheduled itself.'
    );
    $check($s->history($p['id'], 0, 0, true)[0]['has_actions'], 'Missing action flag.');
    $reject(fn () => $worker->act($next));
    $reject(fn () => $worker->act($job, 'retry'));
    $mock->failure = 0;
    $check($worker->act($job, 'retry_actions', 'test')['status'] === 'actions', 'Expected bounded action batch.');
    $final = $worker->act($job);
    $check($final['status'] === 'complete' && (int)$final['attempts'] === 1 && $final['sha256'] === $attempt['sha256']
        && (int)$db->fetchOne("SELECT COUNT(*) FROM $quoted WHERE test_count = 1") === 35, 'Retry changed the file or repeated an action.');
    $worker->act($next);
    $check($worker->act($next, 'confirm', 'test')['status'] === 'complete'
        && (int)$db->fetchOne("SELECT SUM(test_count) FROM $quoted") === 35, 'Repeat applied actions twice.');
    $other = $s->save($definition, 'test');
    $jobs[] = $changed = $queue->enqueue($other['id'], 'test', [1]);
    $worker->act($changed);
    $db->update($orders, ['increment_id' => 'changed'], ['entity_id = ?' => 1]);
    $result = $worker->act($changed, 'confirm', 'test');
    $check($result['status'] === 'action_failed' && str_contains($result['message'], 'changed'), 'Stale sale accepted.');
    $check($worker->act($changed, 'skip_actions', 'test')['status'] === 'complete'
        && (int)$db->fetchOne("SELECT SUM(test_count) FROM $quoted") === 35, 'Skip caused a mutation.');
} finally {
    foreach ($jobs as $id) {
        $archive->remove($id);
    }
    foreach (array_reverse($tables) as $table) {
        $db->query("DROP TEMPORARY TABLE $table");
    }
}
$check(!$s->profiles() && !$s->history() && !$db->getTransactionLevel(), 'Unexpected persistent test data.');
echo "Delivery separation, rollback, event suppression, batch resume, repeats and stale order rejection passed.\n";
