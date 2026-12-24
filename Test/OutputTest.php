<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\Output\EncoderProcess;
use KramKit\OrderExport\Model\Output\Writer;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

require __DIR__ . '/../Model/Output/Writer.php';
require __DIR__ . '/../Model/Output/EncoderPool.php';
require __DIR__ . '/../Model/Output/EncoderProcess.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
$dir = sys_get_temp_dir() . '/export-test-' . bin2hex(random_bytes(6));
mkdir($dir);
try {
    $writer = new Writer();
    $profile = ['columns' => [['label' => 'code'], ['label' => 'First & last']], 'delimiter' => ',', 'header' => true, 'bom' => false, 'safe_csv' => true];
    foreach (['csv', 'tsv', 'txt', 'xml', 'json', 'jsonl', 'xlsx', 'ods', 'excelxml'] as $format) {
        $path = "$dir/$format";
        $p = $profile + ['format' => $format];
        $count = $writer->write($path, $p, (static function (): Generator {
            yield ['001', '=雪'];
            yield ['002', "A&B\x01"];
        })());
        check($count === 2, "$format count");
        $data = file_get_contents($path);
        if (in_array($format, ['xlsx', 'ods'], true)) {
            $zip = new ZipArchive();
            check($zip->open($path) === true, "$format archive");
            $data = $zip->getFromName($format === 'xlsx' ? 'xl/worksheets/sheet1.xml' : 'content.xml');
            check(is_string($data), "$format data");
            $zip->close();
        }
        if (in_array($format, ['xml', 'xlsx', 'ods', 'excelxml'], true)) {
            check(simplexml_load_string($data) !== false, "$format valid XML");
            check(str_contains($data, '001') && str_contains($data, '雪') && !str_contains($data, "\x01"), "$format values");
        } elseif ($format === 'json') {
            $decoded = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
            check($decoded[0]['code'] === '001' && $decoded[0]['First & last'] === '=雪', 'JSON values');
        } elseif ($format === 'jsonl') {
            $lines = explode("\n", trim($data));
            check(count($lines) === 2 && json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR)['code'] === '001', 'JSONL values');
        } else {
            check(str_contains($data, "'=雪") && str_contains($data, '001'), "$format values");
        }
    }
    $odf = "$dir/whitespace.ods";
    $writer->write($odf, $profile + ['format' => 'ods'], [['a  b', "x\ty\nz"]]);
    $zip = new ZipArchive();
    check($zip->open($odf) === true, 'Open ODS whitespace test');
    $content = $zip->getFromName('content.xml');
    $zip->close();
    check(str_contains($content, '<text:s text:c="2"/>') && str_contains($content, '<text:tab/>') && str_contains($content, '<text:line-break/>'), 'ODS whitespace encoding');
    $blocks = "$dir/blocks.csv";
    $large = str_repeat("Café, \"line\"\n", 100000);
    $fixtures = [['001', 'text'], ['002', $large], ['003', 'last']];
    $writer->write($blocks, array_replace($profile, ['format' => 'csv', 'header' => false, 'bom' => true]), $fixtures);
    $handle = fopen($blocks, 'rb');
    try {
        check(fread($handle, 3) === "\xef\xbb\xbf", 'CSV BOM before first block');
        foreach ($fixtures as $expected) {
            check(fgetcsv($handle, 0, ',', '"', '') === $expected, 'Oversized CSV block changed data');
        }
        check(fgetcsv($handle, 0, ',', '"', '') === false, 'Unexpected data after CSV buffer reuse');
    } finally {
        fclose($handle);
    }
    $csv = "$dir/formula.csv";
    $writer->write($csv, $profile + ['format' => 'csv'], [["\n=1", '＋1']]);
    $csvData = file_get_contents($csv);
    check(str_contains($csvData, "'\n=1") && str_contains($csvData, "'＋1"), 'Formula protection');
    foreach (['xlsx', 'excelxml'] as $format) {
        $tooLong = "$dir/long-$format";
        try {
            $writer->write($tooLong, $profile + ['format' => $format], [[str_repeat('a', 32768), 'x']]);
            throw new RuntimeException('Expected cell limit failure');
        } catch (UnexpectedValueException $e) {
            check(str_contains($e->getMessage(), '32767'), 'Cell limit error');
        }
        check(!file_exists($tooLong), 'Oversized spreadsheet removed');
    }
    $nested = ['columns' => [['label' => 'id']], 'lines' => ['key' => 'items', 'row' => 'item', 'columns' => [['label' => 'SKU & name']]]];
    foreach (['json', 'jsonl', 'xml'] as $format) {
        $path = "$dir/nested-$format";
        $writer->write($path, $nested + ['format' => $format], [['1', [['A&B'], ['雪']]], ['2', []]]);
        $data = file_get_contents($path);
        if ($format === 'xml') {
            check(str_contains($data, '<items><item><field name="SKU &amp; name">A&amp;B</field></item>') && str_contains($data, '<items></items>'), 'Nested XML');
        } else {
            $decoded = $format === 'json' ? json_decode($data, true, 512, JSON_THROW_ON_ERROR) : array_map(static fn ($line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), explode("\n", trim($data)));
            check($decoded[0]['items'][0]['SKU & name'] === 'A&B' && $decoded[1]['items'] === [], 'Nested JSON');
        }
    }
    $hierarchy = ['columns' => [['label' => 'id']], 'lines' => [
        'key' => 'invoices', 'row' => 'invoice', 'columns' => [['label' => 'number']], 'lines' => [
            'key' => 'items', 'row' => 'item', 'columns' => [['label' => 'SKU & name']],
        ],
    ]];
    $invoiceRows = [
        ['01', [['I1', [['A&B']]], ['I2', [['雪'], ['003']]], ['I3', []]]],
        ['02', []],
    ];
    foreach (['json', 'jsonl', 'xml'] as $format) {
        $p = $hierarchy + ['format' => $format];
        $path = "$dir/hierarchy-$format";
        check($writer->write($path, $p, $invoiceRows) === 2, "$format hierarchy count");
        $data = file_get_contents($path);
        if ($format === 'xml') {
            $document = simplexml_load_string($data);
            $orders = $document->xpath('/orders/order');
            $invoices = $orders[0]->invoices->invoice;
            check((string)$invoices[0]->items->item->field === 'A&B'
                && (string)$invoices[1]->items->item[0]->field === '雪'
                && (string)$invoices[1]->items->item[1]->field === '003'
                && (string)$invoices[1]->items->item[1]->field['name'] === 'SKU & name'
                && count($invoices[2]->items->item) === 0 && count($orders[1]->invoices->invoice) === 0, 'XML hierarchy');
        } else {
            $decode = static fn (string $json): array => json_decode($json, true, 16, JSON_THROW_ON_ERROR);
            $orders = $format === 'json' ? $decode($data) : array_map($decode, explode("\n", trim($data)));
            check($orders === [
                ['id' => '01', 'invoices' => [
                    ['number' => 'I1', 'items' => [['SKU & name' => 'A&B']]],
                    ['number' => 'I2', 'items' => [['SKU & name' => '雪'], ['SKU & name' => '003']]],
                    ['number' => 'I3', 'items' => []],
                ]],
                ['id' => '02', 'invoices' => []],
            ], "$format hierarchy");
        }
        if (EncoderProcess::capabilities()['workers'] >= 2) {
            // Cross the row-block limit so the coordinator dispatches projected fragments.
            $rows = array_merge(...array_fill(0, 2049, $invoiceRows));
            $serial = "$path-serial";
            $parallel = "$path-parallel";
            check($writer->write($serial, $p, $rows) === 4098, "$format serial rows");
            check($writer->write($parallel, $p + ['workers' => 2], $rows) === 4098, "$format worker rows");
            check(hash_file('sha256', $parallel) === hash_file('sha256', $serial), "$format worker output");
        }
        $badPath = "$path-bad";
        try {
            $writer->write($badPath, $p, [['01', [['I1', [[42]]]]]]);
            throw new RuntimeException('Expected an invalid detail value to fail.');
        } catch (UnexpectedValueException $error) {
            check(!file_exists($badPath), 'Invalid detail removed partial output');
        }
    }
    $fixed = ['format' => 'fixed', 'header' => true, 'bom' => true, 'columns' => [['label' => 'ID', 'width' => 3, 'align' => 'right'], ['label' => 'Name', 'width' => 5, 'align' => 'left']]];
    $writer->write("$dir/fixed", $fixed, [['1', '雪']]);
    check(file_get_contents("$dir/fixed") === "\xEF\xBB\xBF IDName \r\n  1雪  \r\n", 'Fixed width bytes');
    foreach ([['1234', 'x'], ['1', "a\nb"]] as $i => $row) {
        $path = "$dir/fixed-bad-$i";
        try {
            $writer->write($path, $fixed, [$row]);
            throw new RuntimeException('Expected fixed-width failure');
        } catch (UnexpectedValueException $e) {
            check(!file_exists($path), 'Failed fixed output removed');
        }
    }
    $bad = "$dir/failure";
    try {
        $writer->write($bad, $profile + ['format' => 'csv'], (static function (): Generator {
            yield ['a', 'b'];
            throw new RuntimeException('source failure');
        })());
        throw new RuntimeException('Expected failure');
    } catch (RuntimeException $e) {
        check($e->getMessage() === 'source failure', 'Original error');
    }
    check(!file_exists($bad), 'Failed output removed');
    check(count(glob($dir . '/.export-*')) === 0, 'Temporary files removed');
    echo "Output tests passed\n";
} finally {
    foreach (glob($dir . '/*') as $file) {
        unlink($file);
    }
    rmdir($dir);
}
