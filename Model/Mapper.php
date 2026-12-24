<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use KramKit\OrderExport\Model\Source\Reader;
use Magento\Framework\Exception\LocalizedException;

final class Mapper
{
    private const RELATED_BATCH_LIMIT = 8388608;

    public function __construct(private Reader $reader, private Storage $storage)
    {
    }

    /** The baseline includes the exported structure. Audit-only columns never contribute. */
    public function mapped(array $p, array $orderIds, int $upperBound, bool $totals = false): \Generator
    {
        $this->reader->beginRead();
        $zone = new \DateTimeZone($p['timezone']);
        $project = $this->projector($p, $zone);
        $labels = array_column($p['columns'], 'label');
        $lines = $p['lines'] ?? null;
        if ($lines) {
            $labels[] = $this->lineShape($lines);
        }
        if (in_array($p['format'], Output\TemplateOutput::FORMATS, true)) {
            $labels[] = [$p['format'], hash('sha256', $p['document_template'])];
        }
        $shape = json_encode($labels, JSON_THROW_ON_ERROR);
        if ($totals) {
            $p['columns'][] = ['field' => 'order.order_currency_code'];
            $p['columns'][] = ['field' => $p['entity'] . '.grand_total'];
        }
        $source = $this->reader->rows($p, $orderIds, $upperBound);
        if ($lines) {
            $source = $this->withLines($source, $p, $this->linePlan($lines, $zone, $p['batch_size']));
        }
        foreach ($source as $raw) {
            [$values, $issues] = $project($raw);
            if ($lines) {
                $values[] = $raw['_lines'];
                if (isset($raw['_issue'])) {
                    $issues[] = $raw['_issue'];
                }
            }
            $fingerprint = hash('sha256', $shape . json_encode($values, JSON_THROW_ON_ERROR));
            if (!$issues && ($raw['_previous'] ?? null) === $fingerprint) {
                continue;
            }
            $row = ['id' => (int)$raw['_id'], 'order' => (int)$raw['_order_id'],
                'values' => $values, 'issues' => $issues, 'fingerprint' => $fingerprint];
            if ($totals) {
                $row['control'] = [$raw['order.order_currency_code'] ?: 'Unknown', (string)$raw[$p['entity'] . '.grand_total']];
            }
            yield $row;
        }
    }

    /** Resolve defaults and lookup maps once. Plain values bypass the transform dispatcher. */
    private function projector(array $config, \DateTimeZone $zone): \Closure
    {
        $steps = [];
        $fixed = ($config['format'] ?? '') === 'fixed';
        foreach ($config['columns'] as $c) {
            $plain = $c['transform'] === 'raw' && !$c['required'] && $c['fallback'] === ''
                && $c['prefix'] === '' && $c['suffix'] === '' && !$fixed;
            $key = $c['field'] === '@template' ? Pattern::compose($c['template']) : $c['field'];
            $steps[] = [$key, $plain ? null : $c,
                $c['transform'] === 'lookup' ? json_decode($c['lookup'], true, 8, JSON_THROW_ON_ERROR) : []];
        }
        return function (array $raw) use ($steps, $zone, $fixed): array {
            $values = $issues = [];
            foreach ($steps as [$field, $column, $lookup]) {
                $v = is_string($field) ? (string)($raw[$field] ?? '') : $field($raw);
                if ($column === null) {
                    $values[] = $v !== '' && trim($v) === '' ? '' : $v;
                    continue;
                }
                if (trim($v) === '') {
                    $v = $column['fallback'];
                }
                try {
                    $v = $v === '' ? '' : $this->transform($v, $column['transform'], $zone, $lookup);
                    if ($column['required'] && trim($v) === '') {
                        $issues[] = (string)__('Missing value for %1', $column['label']);
                    }
                } catch (\InvalidArgumentException $e) {
                    $issues[] = (string)__('Invalid value for %1', $column['label']);
                    $v = '';
                }
                $value = $v === '' ? '' : $column['prefix'] . $v . $column['suffix'];
                if ($fixed && (strlen($value) > $column['width'] || strpbrk($value, "\n\r") !== false)) {
                    $issues[] = (string)__('Check the byte width or line breaks in %1.', $column['label']);
                }
                $values[] = $value;
            }
            return [$values, $issues];
        };
    }

    private function lineShape(array $config): array
    {
        $shape = [$config['key'], $config['row'], array_column($config['columns'], 'label')];
        if (isset($config['lines'])) {
            $shape[] = $this->lineShape($config['lines']);
        }
        return $shape;
    }

    private function linePlan(array $config, \DateTimeZone $zone, int $batchSize): array
    {
        return [
            'config' => $config + ['days' => 0, 'mode' => 'all', 'batch_size' => $batchSize],
            'bound' => $this->reader->maxId($config['entity']),
            'project' => $this->projector($config, $zone),
            'detail' => isset($config['lines']) ? $this->linePlan($config['lines'], $zone, $batchSize) : null,
        ];
    }

    private function withLines(\Generator $source, array $profile, array $plan): \Generator
    {
        $byOrder = $profile['entity'] === 'order';
        $batch = [];
        foreach ($source as $row) {
            $batch[$row['_id']] = $row;
            if (count($batch) === min(100, $profile['batch_size'])) {
                yield from $this->attach($batch, $plan, $byOrder);
                $batch = [];
            }
        }
        if ($batch) {
            yield from $this->attach($batch, $plan, $byOrder);
        }
    }

    /** Fetch a collection for a whole parent batch. Split unusually large batches before emitting anything. */
    private function attach(array $batch, array $plan, bool $byOrder): \Generator
    {
        ['config' => $config, 'bound' => $bound, 'project' => $project, 'detail' => $detail] = $plan;
        $ids = array_keys($batch);
        $children = $bound ? $this->reader->rows($config, $byOrder ? $ids : [], $bound, $byOrder ? [] : $ids) : [];
        if ($bound && $detail !== null) {
            $children = $this->withLines($children, $config, $detail);
        }
        $size = 0;
        $records = $errors = $sizes = [];
        foreach ($children as $child) {
            $key = (int)$child[$byOrder ? '_order_id' : '_parent_id'];
            [$values, $issues] = $project($child);
            $rowSize = 128 + 64 * count($values) + array_sum(array_map('strlen', $values));
            if ($detail !== null) {
                $rowSize += 192 + $child['_line_size'];
                $values[] = $child['_lines'];
                if (isset($child['_issue'])) {
                    $issues[] = $child['_issue'];
                }
            }
            $size += $rowSize;
            if ($size > self::RELATED_BATCH_LIMIT) {
                if (count($batch) === 1) {
                    throw new LocalizedException(__('Related records for row %1 are too large. Use a line-level export.', $key));
                }
                unset($records, $children, $child, $values);
                $half = intdiv(count($batch), 2);
                yield from $this->attach(array_slice($batch, 0, $half, true), $plan, $byOrder);
                yield from $this->attach(array_slice($batch, $half, null, true), $plan, $byOrder);
                return;
            }
            $records[$key][] = $values;
            $sizes[$key] = ($sizes[$key] ?? 0) + $rowSize;
            if ($issues) {
                $errors[$key] ??= (string)__('Related row %1. %2', $child['_id'], $issues[0]);
            }
        }
        foreach ($batch as $key => $row) {
            if ($config['require_match'] && empty($records[$key])) {
                continue;
            }
            $row['_lines'] = $records[$key] ?? [];
            $row['_line_size'] = $sizes[$key] ?? 0;
            $row['_issue'] = $errors[$key] ?? null;
            yield $row;
        }
    }

    public function preview(array $p, array $ids = []): array
    {
        $rows = [];
        $empty = array_fill(0, count($p['columns']), 0);
        $more = false;
        foreach ($this->mapped($p, $ids, 0) as $row) {
            if (count($rows) >= 10) {
                $more = true;
                break;
            }
            if (isset($p['lines'])) {
                $lines = array_pop($row['values']);
                $row['line_count'] = count($lines);
                $row['lines'] = [];
                $hasDetails = isset($p['lines']['lines']);
                if ($hasDetails) {
                    $row['detail_counts'] = [];
                }
                foreach (array_slice($lines, 0, 3) as $line) {
                    $detailRows = $hasDetails ? array_pop($line) : [];
                    $line = $this->previewLine($line);
                    if ($hasDetails) {
                        $row['detail_counts'][] = count($detailRows);
                        $line[] = array_map($this->previewLine(...), array_slice($detailRows, 0, 3));
                    }
                    $row['lines'][] = $line;
                }
            }
            foreach ($row['values'] as $key => $value) {
                $empty[$key] += (int)($value === '');
                if (mb_strlen($value) > 250) {
                    $row['values'][$key] = mb_substr($value, 0, 249) . '…';
                }
            }
            unset($row['fingerprint']);
            $rows[] = $row;
        }
        return compact('rows', 'empty', 'more');
    }

    private function previewLine(array $values): array
    {
        return array_map(static fn (string $value): string => mb_substr($value, 0, 100), $values);
    }

    /** Financial controls count original grand totals once per document, before display transforms. */
    public function audit(array $p, array $ids = [], int $limit = 10000): array
    {
        $size = count($p['columns']);
        $labels = array_column($p['columns'], 'label');
        $empty = array_fill(0, $size, 0);
        $totals = $examples = [];
        $scanned = $invalid = 0;
        $partial = false;
        $money = in_array($p['entity'], ['order', 'invoice', 'creditmemo'], true);
        $related = $details = 0;
        $checkActions = Profile::hasActions($p);
        $orderIds = [];
        $alreadyApplied = 0;
        $upper = $this->reader->maxId($p['entity']);
        if ($upper) {
            foreach ($this->mapped($p, $ids, $upper, $money) as $row) {
                if ($limit > 0 && $scanned === $limit) {
                    $partial = true;
                    break;
                }
                $scanned++;
                if ($checkActions && $p['id']) {
                    $orderIds[] = $row['order'];
                    if (count($orderIds) === 500) {
                        $alreadyApplied += $this->countReceipts($p['id'], $orderIds);
                        $orderIds = [];
                    }
                }
                if (isset($p['lines'])) {
                    $related += count($row['values'][$size]);
                    if (isset($p['lines']['lines'])) {
                        foreach ($row['values'][$size] as $line) {
                            $details += count($line[array_key_last($line)]);
                        }
                    }
                }
                if ($row['issues']) {
                    $invalid++;
                    if (count($examples) < 10) {
                        $examples[] = ['id' => $row['id'], 'issues' => $row['issues']];
                    }
                }
                for ($i = 0; $i < $size; ++$i) {
                    $empty[$i] += (int)($row['values'][$i] === '');
                }
                if ($money) {
                    [$currency, $amount] = $row['control'];
                    $totals[$currency] ??= ['amount' => '0.0000', 'missing' => 0];
                    if ($amount === '') {
                        ++$totals[$currency]['missing'];
                    } else {
                        $totals[$currency]['amount'] = bcadd($totals[$currency]['amount'], $amount, 4);
                    }
                }
            }
        }
        $audit = compact('scanned', 'partial', 'invalid', 'examples', 'labels', 'empty', 'totals', 'related', 'details');
        if ($checkActions) {
            if ($orderIds) {
                $alreadyApplied += $this->countReceipts($p['id'], $orderIds);
            }
            $audit['actions'] = ['candidates' => $scanned - $alreadyApplied, 'already_applied' => $alreadyApplied];
        }
        return $audit;
    }

    private function countReceipts(int $profile, array $orders): int
    {
        $db = $this->storage->db();
        return (int)$db->fetchOne($db->select()->from($this->storage->table('mark'), new \Zend_Db_Expr('COUNT(*)'))
            ->where('profile_id = ?', $profile)->where('entity = ?', PostDelivery::RECEIPT)->where('source_id IN (?)', $orders));
    }

    private function transform(string $v, string $op, \DateTimeZone $zone, array $map): string
    {
        return match ($op) {
            'trim' => trim($v),
            'upper' => mb_strtoupper($v),
            'lower' => mb_strtolower($v),
            'single_line' => trim(preg_replace('/\s+/u', ' ', $v)),
            'digits' => preg_replace('/[^0-9]/', '', $v),
            'date', 'iso8601' => $this->date($v, $zone, $op === 'date'),
            'decimal', 'cents' => $this->amount($v, $op === 'cents'),
            'mask' => '***',
            'last4' => mb_strlen($v) <= 4 ? '***' : '***' . mb_substr($v, -4),
            'sha256' => hash('sha256', $v),
            'lookup' => $map[$v] ?? $v,
            'raw' => $v,
            default => throw new \InvalidArgumentException('Unsupported transformation.')
        };
    }

    private function date(string $v, \DateTimeZone $zone, bool $dateOnly): string
    {
        $format = strlen($v) === 10 ? 'Y-m-d' : 'Y-m-d H:i:s';
        $date = \DateTimeImmutable::createFromFormat('!' . $format, $v, new \DateTimeZone('UTC'));
        if (!$date || $date->format($format) !== $v) {
            throw new \InvalidArgumentException();
        }
        return $date->setTimezone($zone)->format($dateOnly ? 'Y-m-d' : DATE_ATOM);
    }

    private function amount(string $v, bool $cents): string
    {
        if (!preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $v)) {
            throw new \InvalidArgumentException();
        }
        $rounded = bcadd($v, str_starts_with($v, '-') ? '-0.005' : '0.005', 2);
        return $cents ? bcmul($rounded, '100', 0) : $rounded;
    }
}
