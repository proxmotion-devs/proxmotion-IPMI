<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

final class Status
{
    /** @param array<string, mixed> $item */
    public static function isAbsent(array $item): bool
    {
        $state = $item['Status']['State'] ?? null;
        if (! is_string($state)) {
            return false;
        }

        $normalized = strtolower(trim($state));

        return $normalized === 'absent' || $normalized === 'notpresent';
    }

    /**
     * @param  array<string, mixed>  $item
     * @return 'ok'|'warning'|'critical'|'unknown'
     */
    public static function health(array $item, bool $rollupFallback = false): string
    {
        $raw = $item['Status']['Health'] ?? null;
        if ((! is_string($raw) || trim($raw) === '') && $rollupFallback) {
            $raw = $item['Status']['HealthRollup'] ?? null;
        }

        if (! is_string($raw)) {
            return 'unknown';
        }

        return match (strtolower(trim($raw))) {
            'ok' => 'ok',
            'warning' => 'warning',
            'critical' => 'critical',
            default => 'unknown',
        };
    }

    /** @param array<string, mixed> $data */
    public static function stringField(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value)) {
            return null;
        }

        $cleaned = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));

        return $cleaned === '' ? null : $cleaned;
    }

    /** @param array<string, mixed> $data */
    public static function numberField(array $data, string $key): int|float|null
    {
        $value = $data[$key] ?? null;
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }

        return is_finite((float) $value) ? $value : null;
    }

    /** @param array<string, mixed> $data */
    public static function nestedNumber(array $data, string ...$keys): int|float|null
    {
        $cursor = $data;
        $last = array_pop($keys);
        if ($last === null) {
            return null;
        }

        foreach ($keys as $key) {
            if (! is_array($cursor[$key] ?? null)) {
                return null;
            }
            $cursor = $cursor[$key];
        }

        return self::numberField($cursor, $last);
    }

    public static function cleanNumber(float $value): int|float
    {
        if (is_finite($value) && floor($value) === $value && $value >= -2147483648.0 && $value <= 2147483647.0) {
            return (int) $value;
        }

        return $value;
    }
}
