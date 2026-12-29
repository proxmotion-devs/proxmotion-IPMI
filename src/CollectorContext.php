<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

use Proxmotion\Extension\Observation;

final class CollectorContext
{
    public readonly Observation $observation;

    /** @var array<string, int> */
    public array $tempRoleCounts = [];

    /** @var array<string, mixed>|null the event log, kept for the next readings */
    public ?array $log = null;

    /** @var array<string, true> */
    private array $seenPaths = [];

    /** @var array<string, true> */
    private array $seenSerials = [];

    /** @var array<string, true> */
    private array $componentIds = [];

    /** @var array<string, true> */
    private array $metricKeys = [];

    /** @var array<string, int> */
    private array $counters = [];

    /** @var array<string, true> */
    private array $labels = [];

    private int $componentCount = 0;

    private int $metricCount = 0;

    /** @param string|null $mainChassis the chassis whose power is the device's; kept between readings, so a chassis that fails once is not replaced by another */
    public function __construct(public ?string $mainChassis = null)
    {
        $this->observation = new Observation;
    }

    public function nextIndex(string $group): int
    {
        $next = ($this->counters[$group] ?? 0) + 1;
        $this->counters[$group] = $next;

        return $next;
    }

    /**
     * What is printed on the server where the controller says it and no other part has it, else a number.
     * Someone replaces a part by this label, so two parts never share one.
     */
    public function partLabel(string $group, ?string $printed, string $base): string
    {
        $index = $this->nextIndex($group);
        $label = $printed !== null && ! isset($this->labels[$printed]) ? $printed : null;
        while ($label === null) {
            $candidate = Labels::numbered($base, $index, 64);
            $label = $candidate === $base || ! isset($this->labels[$candidate]) ? $candidate : null;
            $index++;
        }
        $this->labels[$label] = true;

        return $label;
    }

    /**
     * Marks a physical part or sub-resource as seen so it is never added twice
     * when linked from both Systems and Chassis.
     */
    public function markSeen(string $kind, mixed $odataLink, ?string $serial = null): bool
    {
        $canon = self::identityPath($odataLink);
        $usableSerial = self::usableSerial($serial);

        if ($canon !== null && isset($this->seenPaths["{$kind}:{$canon}"])) {
            return false;
        }

        if ($usableSerial !== null && isset($this->seenSerials["{$kind}:{$usableSerial}"])) {
            return false;
        }

        if ($canon !== null) {
            $this->seenPaths["{$kind}:{$canon}"] = true;
        }

        if ($usableSerial !== null) {
            $this->seenSerials["{$kind}:{$usableSerial}"] = true;
        }

        return true;
    }

    private static function identityPath(mixed $odataLink): ?string
    {
        $uri = null;
        if (is_string($odataLink)) {
            $uri = $odataLink;
        } elseif (is_array($odataLink) && is_string($odataLink['@odata.id'] ?? null)) {
            $uri = $odataLink['@odata.id'];
        }

        if ($uri === null) {
            return null;
        }

        $parts = explode('#', trim($uri), 2);
        $basePath = RedfishClient::normalizeLink($parts[0]);
        if ($basePath === null) {
            return null;
        }

        $canon = RedfishClient::canonicalKey($basePath);
        $fragment = isset($parts[1]) ? rtrim(trim($parts[1]), '/') : '';

        return $fragment !== '' ? $canon.'#'.$fragment : $canon;
    }

    /**
     * @param  'ok'|'warning'|'critical'|'unknown'  $health
     * @param  array<string, string|int|float|bool|null>  $details
     */
    public function addComponent(string $kind, string $baseId, string $label, string $health, array $details = [], ?string $problem = null): ?string
    {
        if ($this->componentCount >= 490) {
            return null;
        }

        $id = $this->uniqueId($baseId, $this->componentIds, 80, '-');
        $kept = [];
        foreach ($details as $key => $value) {
            if (count($kept) >= 30 || $value === null) {
                continue;
            }
            if (is_string($value)) {
                $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));
                if ($clean !== '') {
                    $kept[$key] = strlen($clean) > 200 ? substr($clean, 0, 200) : $clean;
                }
            } elseif (is_int($value) || is_bool($value) || (is_float($value) && is_finite($value))) {
                $kept[$key] = $value;
            }
        }

        $this->componentIds[$id] = true;
        $this->componentCount++;
        $this->observation->component($kind, $id, $label, $health, $kept, $problem);

        return $id;
    }

    public function addMetric(string $baseKey, string $label, int|float|null $value, string $unit, ?string $componentId = null): void
    {
        if ($value === null || ! is_finite((float) $value) || abs((float) $value) > 1e18 || $this->metricCount >= 490) {
            return;
        }

        if ($componentId !== null && ! isset($this->componentIds[$componentId])) {
            return;
        }

        $key = $this->uniqueId($baseKey, $this->metricKeys, 80, '_');
        $this->metricKeys[$key] = true;
        $this->metricCount++;
        $this->observation->metric($key, $label, $value, $unit, $componentId);
    }

    public static function usableSerial(?string $serial): ?string
    {
        if ($serial === null) {
            return null;
        }

        $normalized = strtolower(trim($serial));
        if ($normalized === '' || strlen($normalized) < 2) {
            return null;
        }

        $placeholders = [
            'n/a', 'na', 'none', 'null', 'unknown', '[unknown]', 'unspecified',
            'not specified', 'to be filled by o.e.m.', 'default string', '00000000', '0000000000',
        ];

        return in_array($normalized, $placeholders, true) ? null : $normalized;
    }

    /** @param array<string, true> $used */
    private function uniqueId(string $candidate, array $used, int $maxLength, string $sep): string
    {
        if (! isset($used[$candidate])) {
            return $candidate;
        }

        $n = 2;
        while (true) {
            $suffix = $sep.$n;
            $base = strlen($candidate) + strlen($suffix) > $maxLength
                ? substr($candidate, 0, $maxLength - strlen($suffix))
                : $candidate;
            $attempt = $base.$suffix;
            if (! isset($used[$attempt])) {
                return $attempt;
            }
            $n++;
        }
    }
}
