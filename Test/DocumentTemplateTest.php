<?php

declare(strict_types=1);

use KramKit\OrderExport\Model\Output\DocumentTemplate;
use KramKit\OrderExport\Model\Output\EncoderPool;
use KramKit\OrderExport\Model\Output\TemplateOutput;

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$autoload = $argv[1] ?? '';
if (!is_file($autoload)) {
    fwrite(STDERR, "Usage: php Test/DocumentTemplateTest.php /path/to/vendor/autoload.php\n");
    exit(2);
}
require $autoload;
require_once __DIR__ . '/../Model/Output/DocumentTemplate.php';
require_once __DIR__ . '/../Model/Output/EncoderPool.php';
require_once __DIR__ . '/../Model/Output/EncoderProcess.php';
require_once __DIR__ . '/../Model/Output/TemplateOutput.php';

$expect = static function (bool $result, string $message): void {
    if (!$result) {
        throw new RuntimeException($message);
    }
};
$renderer = new DocumentTemplate();
$records = [
    ['Order ID' => '002', 'Company & name' => 'Café <雪> & Co.', 'Items' => [['SKU' => 'A&1'], ['SKU' => 'Z9']]],
    ['Order ID' => '001', 'Company & name' => '', 'Items' => []],
];

$twig = <<<'TWIG'
{% for record in records %}{{ record['Order ID'] }}:{% if record['Company & name'] %} {{ record['Company & name']|e }} {% endif %}
{% for item in record.Items %}[{{ item.SKU|lower }}]{% else %}[none]{% endfor %};
{% endfor %}
TWIG;
$twigOutput = $renderer->render('twig', $twig, $records);
$expect($twigOutput === "002: Café &lt;雪&gt; &amp; Co. [a&1][z9];\n001:[none];\n", 'Twig loops, conditions and escaping');
$expect($renderer->render('twig', '{{ records[0]["Company & name"] }}', $records) === 'Café <雪> & Co.', 'Twig raw text');
$expect($renderer->render('twig', '{{ records|length }}', []) === '0', 'Twig empty export');

$xslt = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
  <xsl:output method="xml" encoding="UTF-8" omit-xml-declaration="yes"/>
  <xsl:template match="/">
    <orders count="{count(records/record)}" note="{{literal}}">
      <xsl:for-each select="records/record">
        <xsl:sort select="field[@name='Order ID']"/>
        <order id="{field[@name='Order ID']}">
          <name><xsl:value-of select="field[@name='Company &amp; name']"/></name>
          <xsl:for-each select="child::collection[@name='Items']/record/field[@name='SKU']">
            <sku><xsl:value-of select="."/></sku>
          </xsl:for-each>
        </order>
      </xsl:for-each>
    </orders>
  </xsl:template>
</xsl:stylesheet>
XML;
$result = simplexml_load_string($renderer->render('xslt', $xslt, $records));
$expect($result !== false && (string)$result['count'] === '2' && (string)$result['note'] === '{literal}', 'XSLT root');
$expect((string)$result->order[0]['id'] === '001' && count($result->order[0]->sku) === 0, 'XSLT sorted empty collection');
$expect((string)$result->order[1]->name === 'Café <雪> & Co.', 'XSLT UTF-8 and safe scalar copying');
$expect((string)$result->order[1]->sku[0] === 'A&1' && (string)$result->order[1]->sku[1] === 'Z9', 'XSLT nested rows');

$style = static fn (string $body, string $top = '', string $attributes = ''): string =>
    '<xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform" ' . $attributes . '>'
    . $top . '<xsl:template match="/">' . $body . '</xsl:template></xsl:stylesheet>';
$textOutput = '<xsl:output method="text"/>';
$expect($renderer->render('xslt', $style('<xsl:value-of select="count(records/record)"/>', $textOutput), []) === '0', 'XSLT text output');
$expect($renderer->render('xslt', $style('', $textOutput), []) === '', 'XSLT empty output');

$profile = ['columns' => [['label' => 'ID']], 'lines' => [
    'key' => 'Invoices', 'row' => 'Invoice', 'columns' => [['label' => 'Number']], 'lines' => [
        'key' => 'Items', 'row' => 'Item', 'columns' => [['label' => 'SKU']],
    ],
]];
$parts = [
    [['001', [['I1', [['A&1']]], ['I2', [['雪'], ['Z9']]], ['I3', []]]]],
    [['002', []]],
];
$hierarchyTwig = <<<'TWIG'
{% for record in records %}{{ record.ID }}:{% for invoice in record.Invoices %}{{ invoice.Number }}[{% for item in invoice.Items %}{{ item.SKU }};{% endfor %}]{% endfor %}{% endfor %}
TWIG;
$hierarchyXslt = $style(<<<'XSL'
<xsl:for-each select="records/record">
  <xsl:value-of select="field[@name='ID']"/><xsl:text>:</xsl:text>
  <xsl:for-each select="collection[@name='Invoices']/record">
    <xsl:value-of select="field[@name='Number']"/><xsl:text>[</xsl:text>
    <xsl:for-each select="collection[@name='Items']/record/field[@name='SKU']">
      <xsl:value-of select="."/><xsl:text>;</xsl:text>
    </xsl:for-each>
    <xsl:text>]</xsl:text>
  </xsl:for-each>
</xsl:for-each>
XSL, $textOutput);
$directory = sys_get_temp_dir() . '/export-template-' . bin2hex(random_bytes(6));
mkdir($directory, 0700);
try {
    foreach (['twig' => $hierarchyTwig, 'xslt' => $hierarchyXslt] as $engine => $template) {
        $p = $profile + ['format' => $engine, 'document_template' => $template];
        TemplateOutput::check($p);
        $expected = ['001:I1[A&1;]I2[雪;Z9;]I3[]', '002:'];
        $file = "$directory/$engine";
        $expect(TemplateOutput::write($file, $p, array_merge(...$parts)) === 2, "$engine hierarchy count");
        $expect(file_get_contents($file) === implode('', $expected), "$engine hierarchy output");
        $pool = new EncoderPool($engine, 2);
        try {
            foreach ($parts as $index => $rows) {
                $expect(TemplateOutput::submit($pool, "$file-$index", $p, $rows) === 1, "$engine part count");
            }
            $pool->finish();
            foreach ($expected as $index => $part) {
                $expect(file_get_contents("$file-$index") === $part, "$engine hierarchy part $index");
            }
        } finally {
            $pool->close();
        }
    }
} finally {
    foreach (glob("$directory/*") as $file) {
        unlink($file);
    }
    rmdir($directory);
}

$reject = static function (string $format, string $source, string $case) use ($renderer, $records, $expect): void {
    try {
        $renderer->render($format, $source, $records);
    } catch (RuntimeException $exception) {
        $engine = $format === 'twig' ? 'Twig' : 'XSLT';
        $expect($exception->getMessage() === $engine . ' template could not be rendered.', $case);
        $expect($exception->getPrevious() === null, 'Template exception exposed internal details');
        return;
    }
    throw new RuntimeException('Template was accepted for ' . $case);
};

foreach (
    [
    'malformed syntax' => '{{ records[',
    'strict variables' => '{{ records[0]["Unmapped field"] }}',
    'include tag' => "{% include 'unavailable.twig' %}",
    'extends tag' => "{% extends 'unavailable.twig' %}",
    'source function' => "{{ source('unavailable.twig') }}",
    'dynamic attribute function' => "{{ attribute(records[0], 'Order ID') }}",
    'PHP constants' => "{{ constant('PHP_VERSION') }}",
    'callback filter' => "{{ ['fixture']|map('strtoupper')|join }}",
    'raw filter' => "{{ 'fixture'|raw }}",
    'constant test' => "{{ 1 is constant('PHP_INT_MAX') }}",
    ] as $case => $source
) {
    $reject('twig', $source, $case);
}

foreach (
    [
    'malformed stylesheet' => '<fixture',
    'literal stylesheet root' => '<fixture/>',
    'DTD declaration' => '<!DOCTYPE xsl:stylesheet [<!ENTITY fixture SYSTEM "urn:fixture">]>' . $style(''),
    'include' => $style('', '<xsl:include href="urn:fixture"/>'),
    'import' => $style('', '<xsl:import href="urn:fixture"/>'),
    'secondary document' => $style('<xsl:value-of select="document (\'urn:fixture\')"/>'),
    'document in an attribute template' => $style('<result value="{document(\'urn:fixture\')}"/>'),
    'extension function' => $style('<xsl:value-of select="math:max(records/record)"/>', '', 'xmlns:math="http://exslt.org/math"'),
    'PHP function' => $style('<xsl:value-of select="php:functionString(\'strlen\', \'fixture\')"/>', '', 'xmlns:php="http://php.net/xsl"'),
    'extension element' => $style('<other:result/>', '', 'xmlns:other="urn:fixture" extension-element-prefixes="other"'),
    'foreign top-level instruction' => $style('', '<other:script/>', 'xmlns:other="urn:fixture"'),
    'external output doctype' => $style('<result/>', '<xsl:output doctype-system="urn:fixture"/>'),
    'non-UTF-8 output' => $style('<result/>', '<xsl:output encoding="ISO-8859-1"/>'),
    ] as $case => $source
) {
    $reject('xslt', $source, $case);
}

try {
    $renderer->render('twig', '{{ records[0].name }}', [['name' => new stdClass()]]);
    throw new RuntimeException('Template context accepted an object');
} catch (UnexpectedValueException $exception) {
    $expect($exception->getMessage() === 'Invalid document template records.', 'Template context rejected an object');
}

echo "Document template checks passed.\n";
