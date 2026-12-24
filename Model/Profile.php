<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use KramKit\OrderExport\Model\Delivery\Destinations;
use KramKit\OrderExport\Model\Output\EncoderProcess;
use KramKit\OrderExport\Model\Output\Encoding;
use KramKit\OrderExport\Model\Output\TemplateOutput;
use KramKit\OrderExport\Model\Source\Catalog;
use Magento\Framework\Exception\LocalizedException;

final class Profile
{
    public const FORMATS = ['csv', 'tsv', 'txt', 'xlsx', 'ods', 'excelxml', 'json', 'jsonl', 'xml', 'fixed', ...TemplateOutput::FORMATS];
    public const RELATED = [
        'order' => ['item', 'invoice', 'shipment', 'creditmemo', 'track'],
        'invoice' => ['invoice_item'],
        'shipment' => ['shipment_item', 'track'],
        'creditmemo' => ['creditmemo_item']
    ];
    public const OPERATORS = ['eq', 'neq', 'in', 'nin', 'contains', 'starts', 'gt', 'gte', 'lt', 'lte', 'empty', 'notempty'];
    public const TRANSFORMS = [
        'raw', 'trim', 'upper', 'lower', 'single_line', 'digits', 'date', 'iso8601', 'decimal', 'cents',
        'mask', 'last4', 'sha256', 'lookup'
    ];
    public const EVENTS = ['none', 'order', 'invoice', 'shipment', 'creditmemo'];
    public const SCHEDULES = ['manual', '5min', '15min', 'hourly', 'daily', 'weekly'];

    public function __construct(private Catalog $catalog, private Destinations $destinations)
    {
    }

    public function validate(array $input, bool $probe = true): array
    {
        $p = [
            'id' => $this->number($input['id'] ?? 0, 0, 4294967295),
            'revision' => $this->number($input['revision'] ?? 0, 0, 4294967295),
            'name' => trim($this->text($input['name'] ?? '', 100)),
            'entity' => $this->choice($input['entity'] ?? '', array_keys($this->catalog->entities())),
            'format' => $this->choice($input['format'] ?? 'csv', self::FORMATS),
            'encoding' => $this->choice($input['encoding'] ?? 'utf-8', array_keys(Encoding::OPTIONS)),
            'workers' => $this->number($input['workers'] ?? 1, 1, 4),
            'document_template' => '',
            'template_extension' => 'txt',
            'mode' => $this->choice($input['mode'] ?? 'all', ['all', 'new', 'changed']),
            'match' => $this->choice($input['match'] ?? 'all', ['all', 'any']),
            'items' => $this->choice($input['items'] ?? 'all', ['all', 'parents', 'children']),
            'batch_size' => $this->number($input['batch_size'] ?? 500, 25, 2000),
            'event_batch' => $this->flag($input['event_batch'] ?? false),
            'store_ids' => $this->stores($input['store_ids'] ?? []),
            'lines' => null,
            'days' => $this->number($input['days'] ?? 0, 0, 36500),
            'split' => $this->number($input['split'] ?? 0, 0, 1000000),
            'retention' => $this->number($input['retention'] ?? 7, 1, 365),
            'prefix' => $this->text($input['prefix'] ?? 'export', 64),
            'naming' => $this->text($input['naming'] ?? Pattern::FILE, 140),
            'delimiter' => $this->text($input['delimiter'] ?? ',', 1),
            'xml_root' => $this->text($input['xml_root'] ?? 'records', 64),
            'xml_row' => $this->text($input['xml_row'] ?? 'record', 64),
            'schedule' => $this->choice($input['schedule'] ?? 'manual', self::SCHEDULES),
            'event' => $this->choice($input['event'] ?? 'none', self::EVENTS),
            'time' => $this->text($input['time'] ?? '06:00', 5),
            'weekday' => $this->number($input['weekday'] ?? 1, 1, 7),
            'timezone' => $this->choice($input['timezone'] ?? 'UTC', \DateTimeZone::listIdentifiers()),
            'destination' => $this->choice($input['destination'] ?? 'local', array_keys($this->destinations->options())),
            'columns' => [],
            'filters' => []
        ];
        foreach (['enabled' => false, 'bom' => false, 'header' => true, 'safe_csv' => true, 'zip' => false] as $k => $v) {
            $p[$k] = $this->flag($input[$k] ?? $v);
        }
        if ($p['encoding'] !== 'utf-8' && !in_array($p['format'], ['csv', 'tsv', 'txt'], true)) {
            throw new LocalizedException(__('Alternative encodings are available for CSV, TSV and TXT only.'));
        }
        if ($p['bom'] && !in_array($p['encoding'], ['utf-8', 'utf-16le'], true)) {
            throw new LocalizedException(__('Use a byte order mark only with UTF-8 or UTF-16LE.'));
        }
        $p['actions'] = $this->actions($input['actions'] ?? [], $p);
        if ($p['name'] === '' || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/D', $p['prefix'])) {
            throw new LocalizedException(__('Enter a name and a file prefix using letters, numbers, underscores or hyphens.'));
        }
        Pattern::stem(array_replace($p, ['id' => 4294967295, 'revision' => 4294967295]), 4294967295, 0);
        if (!preg_match('/^[\x20-\x7e]$/D', $p['delimiter']) || $p['delimiter'] === '"') {
            throw new LocalizedException(__('Choose one printable ASCII delimiter other than a double quote.'));
        }
        foreach (['xml_root', 'xml_row'] as $key) {
            if (!preg_match('/^(?!xml)[a-z_][a-z0-9_.-]*$/iD', $p[$key])) {
                throw new LocalizedException(__('Choose valid XML element names.'));
            }
        }
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $p['time'])) {
            throw new LocalizedException(__('Use a 24-hour time such as 06:00.'));
        }
        if ((int)$p['split'] > 0) {
            $p['zip'] = true;
        }
        $workers = (int)$p['workers'];
        $custom = in_array($p['format'], TemplateOutput::FORMATS, true);
        if ($custom || $workers > 1) {
            $capabilities = EncoderProcess::capabilities();
            if ($workers > $capabilities['workers']) {
                throw new LocalizedException(__('Multiple writers require PHP CLI and process support. Choose one writer.'));
            }
            if ($custom) {
                if (!$capabilities[$p['format']]) {
                    throw new LocalizedException(__('The template engine is unavailable. Check Composer dependencies and PHP CLI support.'));
                }
                $p['template_extension'] = $this->choice($input['template_extension'] ?? 'txt', TemplateOutput::EXTENSIONS);
                $p['document_template'] = $this->text($input['document_template'] ?? '', 65536);
                if (trim($p['document_template']) === '' || strlen($p['document_template']) > 65536) {
                    throw new LocalizedException(__('Enter a document template up to 65,536 UTF-8 bytes.'));
                }
                if ((int)$p['split'] > TemplateOutput::MAX_ROWS || ($workers > 1 && !$p['split'])) {
                    throw new LocalizedException(__('Use 1–5,000 records per template part or one writer for an unsplit document.'));
                }
            }
        }
        $p = $this->mapping($input, $p);
        if (isset($input['lines'])) {
            $lines = $input['lines'];
            if (!is_array($lines) || !in_array($p['format'], ['json', 'jsonl', 'xml', ...TemplateOutput::FORMATS], true)) {
                throw new LocalizedException(__('Related records require JSON, JSONL, XML, Twig or XSLT.'));
            }
            $p['lines'] = $this->related($lines, $p);
        }
        if ($custom && $probe) {
            TemplateOutput::check($p);
        }
        return $p;
    }

    private function related(array $lines, array $p, int $depth = 1): array
    {
        $child = [
            'entity' => $this->choice($lines['entity'] ?? '', self::RELATED[$p['entity']] ?? []),
            'key' => $this->text($lines['key'] ?? 'items', 64),
            'row' => $this->text($lines['row'] ?? 'item', 64),
            'items' => $this->choice($lines['items'] ?? 'all', ['all', 'parents', 'children']),
            'match' => $this->choice($lines['match'] ?? 'all', ['all', 'any']),
            'require_match' => $this->flag($lines['require_match'] ?? false)
        ];
        foreach ([$child['key'], $child['row']] as $element) {
            if (!preg_match('/^(?!xml)[a-z_][a-z0-9_.-]*$/iD', $element)) {
                throw new LocalizedException(__('Choose simple names for the collection and record.'));
            }
        }
        if (in_array(mb_strtolower($child['key']), array_map('mb_strtolower', array_column($p['columns'], 'label')), true)) {
            throw new LocalizedException(__('The collection name must differ from each parent heading.'));
        }
        $child = $this->mapping($lines, $child);
        if (isset($lines['lines'])) {
            if ($depth >= 2 || !is_array($lines['lines'])) {
                throw new LocalizedException(__('Use up to two levels of related records.'));
            }
            $child['lines'] = $this->related($lines['lines'], $child, $depth + 1);
        }
        return $child;
    }

    public static function hasActions(array $profile): bool
    {
        $actions = $profile['actions'] ?? [];
        return !empty($actions['invoice']) || !empty($actions['ship'])
            || ($actions['status'] ?? '') !== '' || ($actions['note'] ?? '') !== '';
    }

    private function actions(mixed $input, array $profile): array
    {
        if (!is_array($input) || array_diff(array_keys($input), ['invoice', 'ship', 'source', 'status', 'note'])) {
            throw new LocalizedException(__('Check the order action settings.'));
        }
        $actions = [
            'invoice' => $this->flag($input['invoice'] ?? false),
            'ship' => $this->flag($input['ship'] ?? false),
            'source' => trim($this->text($input['source'] ?? '', 255)),
            'status' => trim($this->text($input['status'] ?? '', 32)),
            'note' => trim($this->text($input['note'] ?? '', 500))
        ];
        if (
            self::hasActions(['actions' => $actions]) && (
                $profile['entity'] !== 'order' || !$profile['store_ids'] || in_array(0, $profile['store_ids'], true)
            )
        ) {
            throw new LocalizedException(__('Order actions require an order profile with explicitly selected store views.'));
        }
        if ($actions['ship'] && !preg_match('/^[a-zA-Z0-9_.-]+$/D', $actions['source'])) {
            throw new LocalizedException(__('Enter one inventory source code for the shipment.'));
        }
        if (!$actions['ship']) {
            $actions['source'] = '';
        }
        if ($actions['status'] !== '' && !preg_match('/^[a-zA-Z0-9_-]+$/D', $actions['status'])) {
            throw new LocalizedException(__('Choose a valid order status code.'));
        }
        if (strpbrk($actions['note'], '<>') !== false) {
            throw new LocalizedException(__('Use plain text without angle brackets for the internal note.'));
        }
        return $actions;
    }

    private function stores(mixed $ids): array
    {
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > 1000) {
            throw new LocalizedException(__('Choose a list of store views.'));
        }
        return array_values(array_unique(array_map(fn ($v) => $this->number($v, 0, 65535), $ids)));
    }

    private function mapping(array $input, array $p): array
    {
        $p['columns'] = [];
        $p['groups'] = [];
        $fields = $this->catalog->fields($p['entity']);
        $columns = $input['columns'] ?? [];
        $filters = $input['filters'] ?? [];
        if (
            !is_array($columns) || !array_is_list($columns) || !$columns || count($columns) > 200
            || !is_array($filters) || !array_is_list($filters) || count($filters) > 32
        ) {
            throw new LocalizedException(__('Use 1–200 columns and up to 32 filters.'));
        }
        $labels = [];
        foreach ($columns as $c) {
            $label = trim($this->text($c['label'] ?? '', 128));
            $key = mb_strtolower($label);
            if ($label === '' || isset($labels[$key]) || preg_match('/[\x00-\x1f]/', $label)) {
                throw new LocalizedException(__('Give each column a unique, nonempty heading.'));
            }
            $labels[$key] = true;
            $column = [
                'field' => $this->choice($c['field'] ?? '', [...array_keys($fields), '@constant', '@template']),
                'label' => $label,
                'width' => $this->number($c['width'] ?? 24, 1, 4096),
                'align' => $this->choice($c['align'] ?? 'left', ['left', 'right']),
                'transform' => $this->choice($c['transform'] ?? 'raw', self::TRANSFORMS),
                'fallback' => $this->text($c['fallback'] ?? '', 512),
                'prefix' => $this->text($c['prefix'] ?? '', 128),
                'suffix' => $this->text($c['suffix'] ?? '', 128),
                'required' => $this->flag($c['required'] ?? false),
                'lookup' => $this->text($c['lookup'] ?? '', 4096)
            ];
            if ($column['field'] === '@template') {
                $column['template'] = $this->text($c['template'] ?? '', 1024);
                foreach (Pattern::references($column['template']) as $field) {
                    if (!isset($fields[$field])) {
                        throw new LocalizedException(__('The template for %1 uses an unavailable field.', $label));
                    }
                }
            }
            if ($column['transform'] === 'lookup') {
                $map = json_decode($column['lookup']);
                if (!$map instanceof \stdClass || array_filter((array)$map, static fn ($v) => !is_string($v))) {
                    throw new LocalizedException(__('Use a JSON object mapping input values to strings for %1.', $label));
                }
            }
            if (($p['format'] ?? '') === 'fixed' && $p['header'] && strlen($label) > $column['width']) {
                throw new LocalizedException(__('The heading %1 is wider than its byte limit.', $label));
            }
            $p['columns'][] = $column;
        }
        $p['filters'] = $this->rules($filters, $fields);
        $groups = $input['groups'] ?? [];
        if (!is_array($groups) || !array_is_list($groups) || count($groups) > 8) {
            throw new LocalizedException(__('Use up to eight additional condition groups.'));
        }
        $count = count($filters);
        foreach ($groups as $group) {
            $rules = $group['filters'] ?? [];
            if (!is_array($rules) || !array_is_list($rules) || !$rules || ($count += count($rules)) > 32) {
                throw new LocalizedException(__('Use at least one rule per group and up to 32 rules per source.'));
            }
            $p['groups'][] = [
                'match' => $this->choice($group['match'] ?? 'all', ['all', 'any']),
                'filters' => $this->rules($rules, $fields)
            ];
        }
        return $p;
    }

    private function rules(array $filters, array $fields): array
    {
        $rules = [];
        foreach ($filters as $f) {
            $op = $this->choice($f['operator'] ?? '', self::OPERATORS);
            $value = trim($this->text($f['value'] ?? '', 4096));
            if ($value === '' && !in_array($op, ['empty', 'notempty'], true)) {
                throw new LocalizedException(__('Provide a value for each filter or use the empty operator.'));
            }
            $rules[] = [
                'field' => $this->choice($f['field'] ?? '', array_keys($fields)), 'operator' => $op, 'value' => $value
            ];
        }
        return $rules;
    }

    private function number(mixed $value, int $min, int $max): int
    {
        if (is_bool($value) || filter_var($value, FILTER_VALIDATE_INT) === false || $value < $min || $value > $max) {
            throw new LocalizedException(__('Enter a whole number between %1 and %2.', $min, $max));
        }
        return (int)$value;
    }

    private function choice(mixed $value, array $list): string
    {
        if (!is_string($value) || !in_array($value, $list, true)) {
            throw new LocalizedException(__('An option is unavailable. Check the source fields, schedule and destination.'));
        }
        return $value;
    }

    private function text(mixed $value, int $max): string
    {
        if (!is_string($value) || mb_strlen($value) > $max || str_contains($value, "\0")) {
            throw new LocalizedException(__('Choose a valid text value of up to %1 characters.', $max));
        }
        return $value;
    }

    private function flag(mixed $value): bool
    {
        if (!is_bool($value)) {
            throw new LocalizedException(__('Use a boolean value for each switch.'));
        }
        return $value;
    }
}
