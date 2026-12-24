<?php

declare(strict_types=1);

namespace KramKit\OrderExport\Model;

use Magento\Framework\Exception\LocalizedException;

final class Pattern
{
    public const FILE = '{prefix}-{date}-{time}-{run}';

    /** Each token names an approved source field. Replacement text is never evaluated a second time. */
    public static function references(string $template): array
    {
        $count = preg_match_all('/\{\{([a-z0-9_]+\.[a-z0-9_]+)\}\}/i', $template, $matches);
        $tokens = array_combine($matches[0], $matches[1]);
        if (!$count || $count > 16 || strpbrk(str_replace(array_keys($tokens), '', $template), '{}') !== false) {
            throw new LocalizedException(__('Use one to sixteen field tokens such as {{order.increment_id}}.'));
        }
        return $tokens;
    }

    public static function compose(string $template): \Closure
    {
        $tokens = self::references($template);
        return static function (array $row) use ($template, $tokens): string {
            $values = [];
            foreach ($tokens as $token => $key) {
                $values[$token] = (string)($row[$key] ?? '');
            }
            return strtr($template, $values);
        };
    }

    public static function stem(array $profile, int $id, int $timestamp): string
    {
        $pattern = $profile['naming'] ?? self::FILE;
        $stem = strtr($pattern, [
            '{prefix}' => $profile['prefix'], '{date}' => gmdate('Ymd', $timestamp),
            '{time}' => gmdate('His', $timestamp), '{run}' => (string)$id,
            '{profile}' => (string)$profile['id'], '{revision}' => (string)$profile['revision'],
            '{entity}' => $profile['entity'], '{format}' => $profile['format']
        ]);
        if (!str_contains($pattern, '{run}') || !preg_match('/^[a-z0-9][a-z0-9_-]{0,139}$/iD', $stem)) {
            throw new LocalizedException(__('Use a file pattern with {run}, supported tokens, letters, digits, hyphens or underscores. The result must start with a letter or digit and fit in 140 characters.'));
        }
        return $stem;
    }
}
