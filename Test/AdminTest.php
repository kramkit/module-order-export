<?php

declare(strict_types=1);

use KramKit\OrderExport\Controller\Adminhtml\Studio\{Action, Download, Index, Mass};
use KramKit\OrderExport\Model\{Archive, Storage};
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\Response\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\DataObject;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
if (($argv[2] ?? '') !== '--isolated-test' || !is_file($argv[1] . '/app/bootstrap.php')) {
    fwrite(STDERR, "Use a disposable Magento installation with test orders.\n");
    exit(2);
}
chdir($argv[1]);
require 'app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(Magento\Framework\App\State::class)->setAreaCode('adminhtml');
$om->configure($om->get(Magento\Framework\ObjectManager\ConfigLoaderInterface::class)->load('adminhtml'));
$om->get(Magento\Framework\View\DesignInterface::class)->setDesignTheme('Magento/backend', 'adminhtml');
$check = static function (bool $ok, string $test) {
    if (!$ok) {
        throw new RuntimeException($test);
    }
};
$menu = $om->get(Magento\Backend\Model\Menu\Config::class)->getMenu();
$check((string)$menu->get('KramKit_OrderExport::studio')->getTitle() === 'KramKit Order Export', 'Missing menu.');
$acl = $om->get(Magento\Framework\Acl\Builder::class)->getAcl();
foreach ([Index::ADMIN_RESOURCE, Action::ADMIN_RESOURCE, Download::ADMIN_RESOURCE, Mass::ADMIN_RESOURCE, 'KramKit_OrderExport::actions'] as $permission) {
    $check($acl->hasResource($permission), 'Missing ACL.');
}
$grid = $om->get(Magento\Framework\View\Element\UiComponentFactory::class)->create('sales_order_grid');
$historyColumn = $grid->getComponent('sales_order_columns')->getComponent('kramkit_export_history');
$check($historyColumn instanceof KramKit\OrderExport\Ui\Column\History
    && $historyColumn->getData('config/link') === 'kramkit_history_url'
    && $historyColumn->getData('config/visible') === false, 'Orders grid integration failed.');
$layout = $om->get(Magento\Framework\View\LayoutInterface::class);
$html = $layout->createBlock(Magento\Backend\Block\Template::class)->setTemplate('KramKit_OrderExport::studio.phtml')->toHtml();
$check(str_contains($html, 'KramKit_OrderExport/js/studio') && str_contains($html, 'kkexport/studio/download'), 'Render failed.');

// Per-test doubles are injected into one controller instance. No Magento user or session is changed.
$role = new class () implements AuthorizationInterface {
    public array $grants = ['view'];
    public function isAllowed($resource, $privilege = null)
    {
        return in_array($resource, $this->grants, true) || in_array($resource, array_map(static fn ($v) => 'KramKit_OrderExport::' . $v, $this->grants), true);
    }
};
$identity = new class () extends Session {
    public function __construct()
    {
    }

    public function getUser(): DataObject
    {
        return new DataObject(['id' => 99999]);
    }
};
$context = $om->create(Context::class, ['authorization' => $role]);
$controller = $om->create(Action::class, ['context' => $context, 'auth' => $identity]);
$request = $controller->getRequest();
$request->setMethod('POST');
$call = static function (string $action, array $data = [], bool $allowed = true) use ($controller, $request, $om, $check) {
    $request->setParam('payload', json_encode(compact('action') + $data, JSON_THROW_ON_ERROR));
    $response = $om->create(Http::class);
    $controller->execute()->renderResult($response);
    $result = json_decode($response->getBody(), true, 32, JSON_THROW_ON_ERROR);
    $check($result['ok'] === $allowed, 'Unexpected result for ' . $action . '. ' . ($result['error'] ?? ''));
    return $result['data'] ?? [];
};
$store = $om->get(Storage::class);
$db = $store->db();
$check(!$store->profiles() && !$store->history(), 'Use a fresh export workspace.');
$job = 0;
$db->beginTransaction();
try {
    $state = $call('load');
    $check(!$state['health']['attention'] && $call('health') === $state['health'], 'Unexpected queue health.');
    $check(count($state['recipes']) === 20 && $state['capabilities']['workers'] === 4 && !$state['can']['data'], 'Incorrect workspace.');
    $profile = $state['recipes'][0];
    $call('preview', compact('profile'), false);
    $call('sample', compact('profile'), false);
    $call('save', compact('profile'), false);
    $call('queue', ['id' => 99999, 'revision' => 1], false);
    $role->grants = ['view', 'data', 'manage', 'run'];
    $call('load', ['scope' => 'expired'], false);
    $draft = $call('draft', ['profile' => array_replace($profile, ['id' => 11, 'enabled' => true, 'destination' => 'missing'])]);
    $check(!$draft['id'] && !$draft['enabled'] && $draft['destination'] === 'local', 'Unsafe import.');
    $check(count($state['encodings']) === 8 && !$state['can']['actions'], 'Missing encoding options or invalid action grant.');
    $protected = array_replace($profile, ['enabled' => true, 'store_ids' => [1], 'actions' => ['note' => 'Internal note']]);
    $check(!KramKit\OrderExport\Model\Profile::hasActions($call('draft', ['profile' => $protected])), 'Import retained actions.');
    $call('save', ['profile' => $protected], false);
    $role->grants[] = 'actions';
    $call('save', ['profile' => $protected], false);
    $role->grants[] = 'Magento_Sales::comment';
    foreach (
        ['invoice' => ['invoice' => true], 'ship' => ['ship' => true, 'source' => 'default'],
        'status' => ['status' => 'pending']] as $setting
    ) {
        $call('save', ['profile' => array_replace($protected, ['actions' => $setting])], false);
    }
    $savedAction = $call('save', ['profile' => $protected]);
    $ref = ['id' => $savedAction['id'], 'revision' => $savedAction['revision']];
    $restrictedJob = $call('queue', $ref)['id'];
    $role->grants = ['view', 'data', 'manage', 'run'];
    $call('queue', $ref, false);
    $call('save', ['profile' => array_replace($savedAction, ['actions' => []])], false);
    foreach (['process', 'cancel', 'confirm', 'retry', 'retry_actions', 'skip_actions'] as $command) {
        $call($command, ['id' => $restrictedJob], false);
    }
    $check($store->job($restrictedJob)['status'] === 'queued', 'A restricted run was changed.');
    $profile['enabled'] = true;
    $check(count($call('preview', compact('profile'))['rows']) > 0, 'No sample.');
    $check($call('audit', compact('profile'))['scanned'] > 0, 'No controls.');
    $nested = $state['recipes'][11];
    $sample = $call('preview', ['profile' => $nested]);
    $numbers = (string)$sample['rows'][0]['values'][0];
    $selected = ['profile' => $nested, 'numbers' => $numbers . ",\n" . $numbers, 'repeat' => true];
    $single = $call('preview', $selected)['rows'];
    $check(count($single) === 1 && isset($single[0]['lines']), 'Unexpected preview selection.');
    $fileData = $call('sample', $selected);
    $bytes = base64_decode($fileData['data'], true);
    $json = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
    $check($fileData['rows'] === 1 && strlen($bytes) === $fileData['bytes']
        && $json[0]['order_increment_id'] === $numbers
        && count($json[0]['items']) === $single[0]['line_count'], 'Nested sample differs from preview.');
    $check($call('audit', $selected)['related'] === $single[0]['line_count'], 'Related count mismatch.');
    foreach (array_slice($state['recipes'], 16, 2) as $recipe) {
        $recipe['split'] = 1;
        $recipe['workers'] = 2;
        $valid = $call('draft', ['profile' => $recipe]);
        $file = $call('sample', ['profile' => $valid]);
        $check($file['rows'] === 1 && str_ends_with($file['name'], '.' . $valid['template_extension']), 'Template part mismatch.');
        $rendered = base64_decode($file['data'], true);
        $check(
            $recipe['format'] === 'twig' ? str_contains($rendered, 'ORDER ') : isset(simplexml_load_string($rendered)->order),
            'Template sample did not match the requested format.'
        );
        $recipe['document_template'] = 'broken {{';
        if ($recipe['format'] === 'xslt') {
            $recipe['document_template'] = '<invalid>';
        }
        $call('save', ['profile' => $recipe], false);
    }
    $fixed = $state['recipes'][15];
    $fixedFile = $call('sample', ['profile' => $fixed]);
    $lines = preg_split('/\r?\n/', rtrim(base64_decode($fixedFile['data'], true), "\r\n"));
    $check(array_unique(array_map('strlen', $lines)) === [112], 'Fixed sample length mismatch.');
    $fixed['columns'][0]['width'] = 1;
    $fixed['header'] = true;
    $call('preview', ['profile' => $fixed], false);
    $call('sample', ['profile' => $nested, 'numbers' => ' , '], false);
    $call('preview', ['profile' => $nested, 'numbers' => $numbers . ',absent-' . bin2hex(random_bytes(6))], false);
    $call('audit', ['profile' => $nested, 'repeat' => true], false);
    $nested['lines']['key'] = 'order_increment_id';
    $call('preview', ['profile' => $nested], false);
    $saved = $call('save', compact('profile'));
    $args = ['id' => $saved['id'], 'revision' => 1];
    $check($call('revision', $args)['name'] === $profile['name'], 'Revision mismatch.');
    $call('queue', $args + ['repeat' => true], false);
    $job = $call('queue', $args + ['numbers' => $numbers, 'repeat' => true])['id'];
    $check($call('process', ['id' => $job])['status'] === 'complete', 'Processing failed.');
    $history = $call('history', $args);
    $check(count($history) === 1 && $history[0]['repeat'] && $history[0]['selected'] === 1, 'History mismatch.');
    $orderId = (int)$db->fetchOne($db->select()->from($store->table('member'), 'order_id')->where('job_id = ?', $job));
    $column = $om->create(KramKit\OrderExport\Ui\Column\History::class, [
        'access' => $role,
        'data' => ['name' => 'kramkit_export_history'],
        'context' => $om->create(Magento\Framework\View\Element\UiComponent\ContextInterface::class)
    ]);
    $page = ['data' => ['items' => [['entity_id' => $orderId], ['entity_id' => 0]]]];
    $rows = $column->prepareDataSource($page)['data']['items'];
    $check(str_contains($rows[0]['kramkit_history_url'], 'history_order=' . $orderId)
        && str_contains($rows[0]['kramkit_export_history'], '1') && !isset($rows[1]['kramkit_history_url']), 'Grid history mismatch.');
    $store->update($job, ['status' => 'action_failed']);
    $check($column->prepareDataSource($page)['data']['items'][0]['kramkit_export_history'] === 'Review order actions', 'Action warning missing.');
    $store->update($job, ['status' => 'held']);
    $check($column->prepareDataSource($page)['data']['items'][0]['kramkit_export_history'] === 'Check receipt', 'Grid missed a hold.');
    $store->update($job, ['status' => 'complete']);
    $role->grants = [];
    $check($column->prepareDataSource($page) === $page, 'Grid exposed unauthorized history.');
    $role->grants = ['view', 'data', 'manage', 'run'];
    $request->setParam('id', $job);
    $file = $om->create(Download::class, ['context' => $context])->execute();
    $check($file instanceof Magento\Framework\App\Response\File, 'Expected file response.');
} finally {
    try {
        if ($job) {
            $om->get(Archive::class)->remove($job);
        }
    } finally {
        $db->rollBack();
    }
}
$check(!$store->profiles() && !$store->history(), 'Unexpected persistent test data.');
echo "Admin wiring, template, action permission checks, grid history, selection, preview, samples, audit, revision, repeat and file response passed.\n";
