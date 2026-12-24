<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model\Output;

use DOMDocument;
use DOMElement;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\Sandbox;
use Twig\Sandbox\SecurityPolicy;
use XSLTProcessor;

final class DocumentTemplate
{
    private const XSL = 'http://www.w3.org/1999/XSL/Transform';
    private const XSL_INSTRUCTIONS = [
        'stylesheet', 'transform', 'output', 'strip-space', 'preserve-space', 'key', 'decimal-format',
        'namespace-alias', 'template', 'variable', 'param', 'apply-templates', 'apply-imports', 'call-template',
        'with-param', 'for-each', 'sort', 'value-of', 'copy-of', 'number', 'choose', 'when', 'otherwise', 'if',
        'text', 'copy', 'element', 'attribute', 'attribute-set', 'comment', 'processing-instruction', 'message',
        'fallback',
    ];
    private const XPATH_ATTRIBUTES = ['select', 'test', 'match', 'use', 'count', 'from', 'value'];

    /**
     * Run in an isolated, resource-limited worker.
     *
     * @param list<array<string|int, mixed>> $records String fields and related record lists, up to two collections deep
     */
    public function render(string $format, string $template, array $records): string
    {
        if (!in_array($format, ['twig', 'xslt'], true)) {
            throw new \InvalidArgumentException('Unsupported document template format.');
        }
        $this->validateRecords($records, 2);
        $error = $format === 'twig' ? 'Twig template could not be rendered.' : 'XSLT template could not be rendered.';
        set_error_handler(static function (int $severity): bool {
            if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
                return true;
            }
            throw new \RuntimeException();
        }, E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED);
        try {
            if (!mb_check_encoding($template, 'UTF-8')) {
                throw new \RuntimeException();
            }
            $output = $format === 'twig' ? $this->twig($template, $records) : $this->xslt($template, $records);
            if (!mb_check_encoding($output, 'UTF-8')) {
                throw new \RuntimeException();
            }
            return $output;
        } catch (\Throwable $exception) {
            // Keep only a source line number. Engine diagnostics can contain customer data.
            $line = $exception instanceof \Twig\Error\Error ? $exception->getTemplateLine() : $exception->getCode();
            throw new \RuntimeException($error, max(0, min(65536, (int)$line)));
        } finally {
            restore_error_handler();
        }
    }

    private function validateRecords(array $records, int $depth): void
    {
        if (!array_is_list($records)) {
            throw new \UnexpectedValueException('Invalid document template records.');
        }
        foreach ($records as $record) {
            if (!is_array($record)) {
                throw new \UnexpectedValueException('Invalid document template records.');
            }
            $canHaveCollection = $depth > 0;
            foreach ($record as $value) {
                if ($canHaveCollection && is_array($value)) {
                    $this->validateRecords($value, $depth - 1);
                    $canHaveCollection = false;
                } elseif (!is_string($value)) {
                    throw new \UnexpectedValueException('Invalid document template records.');
                }
            }
        }
    }

    public static function supportsTwig(int $version): bool
    {
        return $version >= 33201 && $version < 40000;
    }

    private function twig(string $template, array $records): string
    {
        if (!self::supportsTwig(Environment::VERSION_ID)) {
            throw new \RuntimeException();
        }
        $environment = new Environment(new ArrayLoader(), [
            'autoescape' => false,
            'cache' => false,
            'strict_variables' => true,
        ]);
        $policy = new SecurityPolicy(
            allowedTags: ['for', 'if'],
            allowedFilters: [
                'default', 'e', 'escape', 'join', 'length', 'lower', 'number_format', 'replace', 'trim', 'upper',
                'url_encode',
            ],
        );
        $policy->setStrict(true);

        return (new Sandbox($environment, $policy))->createTemplate($template)->render(['records' => $records]);
    }

    private function xslt(string $template, array $records): string
    {
        if (str_contains($template, "\0") || str_contains($template, '<!DOCTYPE')) {
            throw new \RuntimeException();
        }
        $previousErrors = libxml_use_internal_errors(true);
        $previousLoader = libxml_get_external_entity_loader();
        try {
            libxml_clear_errors();
            libxml_set_external_entity_loader(static fn (): null => null);
            $stylesheet = new DOMDocument('1.0', 'UTF-8');
            $options = LIBXML_NONET | (defined('LIBXML_NO_XXE') ? LIBXML_NO_XXE : 0);
            if (
                !$stylesheet->loadXML($template, $options) || $stylesheet->doctype !== null
                || libxml_get_last_error() !== false
                || ($stylesheet->encoding !== null && strcasecmp($stylesheet->encoding, 'UTF-8') !== 0)
            ) {
                throw new \RuntimeException();
            }
            $this->validateStylesheet($stylesheet);

            $source = new DOMDocument('1.0', 'UTF-8');
            $this->appendRecords($source->appendChild($source->createElement('records')), $records);

            $processor = new XSLTProcessor();
            if (property_exists($processor, 'doXInclude')) {
                $processor->doXInclude = false;
            }
            $processor->setSecurityPrefs(
                XSL_SECPREF_READ_FILE | XSL_SECPREF_WRITE_FILE | XSL_SECPREF_CREATE_DIRECTORY
                | XSL_SECPREF_READ_NETWORK | XSL_SECPREF_WRITE_NETWORK
            );
            $this->checkXml($processor->importStylesheet($stylesheet));
            $output = $processor->transformToXML($source);
            $this->checkXml($output !== false);
            return $output ?? '';
        } catch (\Throwable $e) {
            $last = libxml_get_last_error();
            throw new \RuntimeException('XSLT processing failed.', $last ? $last->line : 0);
        } finally {
            libxml_set_external_entity_loader($previousLoader);
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }
    }

    private function checkXml(bool $success): void
    {
        if (!$success || libxml_get_last_error() !== false) {
            throw new \RuntimeException();
        }
    }

    private function validateStylesheet(DOMDocument $stylesheet): void
    {
        $root = $stylesheet->documentElement;
        if (
            $root === null || $root->namespaceURI !== self::XSL
            || !in_array($root->localName, ['stylesheet', 'transform'], true) || $root->getAttribute('version') !== '1.0'
        ) {
            throw new \RuntimeException();
        }
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement && $child->namespaceURI !== self::XSL) {
                throw new \RuntimeException();
            }
        }
        foreach ($stylesheet->getElementsByTagName('*') as $element) {
            $isInstruction = $element->namespaceURI === self::XSL;
            if ($isInstruction && !in_array($element->localName, self::XSL_INSTRUCTIONS, true)) {
                throw new \RuntimeException();
            }
            if ($isInstruction && $element->localName === 'output') {
                $this->validateOutput($element);
            }
            foreach ($element->attributes as $attribute) {
                if (
                    $attribute->localName === 'extension-element-prefixes'
                    && ($attribute->namespaceURI === self::XSL || ($isInstruction && $attribute->namespaceURI === null))
                ) {
                    throw new \RuntimeException();
                }
                if (
                    $isInstruction && $attribute->namespaceURI === null
                    && in_array($attribute->localName, self::XPATH_ATTRIBUTES, true)
                ) {
                    $this->validateExpression($attribute->value);
                    continue;
                }

                // AVTs can contain quoted braces. Doubled braces are literal text.
                $pattern = <<<'REGEX'
                ~\{\{|\}\}|\{((?:[^{}'"]++|'[^']*'|"[^"]*")*)\}~
                REGEX;
                if (preg_match_all($pattern, $attribute->value, $expressions, PREG_SET_ORDER) === false) {
                    throw new \RuntimeException();
                }
                foreach ($expressions as $expression) {
                    if (isset($expression[1])) {
                        $this->validateExpression($expression[1]);
                    }
                }
            }
        }
    }

    private function validateOutput(DOMElement $element): void
    {
        if (
            ($element->hasAttribute('method') && !in_array($element->getAttribute('method'), ['xml', 'html', 'text'], true))
            || ($element->hasAttribute('encoding') && strcasecmp($element->getAttribute('encoding'), 'UTF-8') !== 0)
            || $element->hasAttribute('doctype-public') || $element->hasAttribute('doctype-system')
        ) {
            throw new \RuntimeException();
        }
    }

    private function validateExpression(string $expression): void
    {
        $unquoted = preg_replace(<<<'REGEX'
            ~'[^']*'|"[^"]*"~
            REGEX, ' ', $expression);
        // XPath 1.0 functions with a namespace prefix are extension calls. Double colons are axis syntax.
        $blocked = '~(?<![\w.-])document\s*\(|(?<!:):[^:\s/()\[\]@<>=,+*|{}]+\s*\(~u';
        if ($unquoted === null || preg_match($blocked, $unquoted) !== 0) {
            throw new \RuntimeException();
        }
    }

    private function appendRecords(DOMElement $parent, array $records): void
    {
        $document = $parent->ownerDocument;
        foreach ($records as $record) {
            $row = $parent->appendChild($document->createElement('record'));
            foreach ($record as $label => $value) {
                $node = $document->createElement(is_array($value) ? 'collection' : 'field');
                $row->appendChild($node);
                $node->setAttribute('name', $this->xmlText((string) $label));
                if (is_array($value)) {
                    $this->appendRecords($node, $value);
                } else {
                    $node->appendChild($document->createTextNode($this->xmlText($value)));
                }
            }
        }
    }

    private function xmlText(string $value): string
    {
        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value);
        if ($text === null) {
            throw new \RuntimeException();
        }
        return $text;
    }
}
