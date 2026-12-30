<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

final class Labels
{
    public static function numbered(string $base, int $index, int $maxTranslated): string
    {
        return ($index >= 1 && $index <= $maxTranslated) ? "{$base} {$index}" : $base;
    }

    public static function singletonOrNumbered(string $base, int $index, int $total, int $maxTranslated = 8): string
    {
        return $total <= 1 ? $base : self::numbered($base, $index, $maxTranslated);
    }

    /** The fan as printed on the server ("System Board Fan3A"), or null. */
    public static function fan(?string $name): ?string
    {
        return preg_match('/\bFan ?([1-9]|[1-5]\d)([A-D]?)$/i', trim((string) $name), $m) === 1 ? "Fan {$m[1]}".strtoupper($m[2]) : null;
    }

    /** The memory slot as printed on the server ("DIMM B1"), or null. */
    public static function dimm(?string $slot): ?string
    {
        return preg_match('/^DIMM[ _.]?([A-P])([1-9]|1\d)$/i', trim((string) $slot), $m) === 1 ? 'DIMM '.strtoupper($m[1]).$m[2] : null;
    }

    /** The bay a Dell controller names in its ID ("Disk.Bay.7:Enclosure..."), or null. */
    public static function bay(string $id): ?string
    {
        return preg_match('/^Disk\.Bay\.(\d|[1-5]\d|6[0-3]):/i', $id, $m) === 1 ? "Drive bay {$m[1]}" : null;
    }

    /** @param array<string, int> $roleCounts */
    public static function temperature(?string $rawName, ?string $physicalContext, array &$roleCounts, int $fallbackIndex): string
    {
        $name = strtolower(trim((string) $rawName));
        $ctx = strtolower(trim((string) $physicalContext));

        if (preg_match('/\b(?:cpu|proc(?:essor)?)\s*#?([1-8])\b/', $name, $m) === 1) {
            $n = (int) $m[1];
            $role = "cpu-{$n}";
            if (! isset($roleCounts[$role])) {
                $roleCounts[$role] = 1;

                return "CPU {$n} temperature";
            }

            return self::numbered('Temperature', $fallbackIndex, 64);
        }

        if (str_contains($name, 'inlet') || str_contains($name, 'intake') || $ctx === 'intake') {
            return self::roleLabel('Inlet temperature', 'inlet', $roleCounts, $fallbackIndex);
        }

        if (str_contains($name, 'exhaust') || str_contains($name, 'outlet') || $ctx === 'exhaust') {
            return self::roleLabel('Exhaust temperature', 'exhaust', $roleCounts, $fallbackIndex);
        }

        if (str_contains($name, 'ambient') || $ctx === 'room' || $ctx === 'ambient') {
            return self::roleLabel('Ambient temperature', 'ambient', $roleCounts, $fallbackIndex);
        }

        if (preg_match('/\b(?:psu|ps|power\s*supply)\s*#?([1-8])\b/', $name, $m) === 1) {
            $n = (int) $m[1];
            $role = "psu-{$n}";
            if (! isset($roleCounts[$role])) {
                $roleCounts[$role] = 1;

                return "Power supply {$n} temperature";
            }

            return self::numbered('Temperature', $fallbackIndex, 64);
        }

        if ($ctx === 'powersupply') {
            if (! isset($roleCounts['psu'])) {
                $roleCounts['psu'] = 1;

                return 'Power supply temperature';
            }

            return self::numbered('Temperature', $fallbackIndex, 64);
        }

        if (str_contains($name, 'dimm') || str_contains($name, 'memory') || $ctx === 'memory') {
            return self::roleLabel('Memory temperature', 'memory', $roleCounts, $fallbackIndex);
        }

        if (str_contains($name, 'raid') || str_contains($name, 'backplane') || str_contains($name, 'storage') || str_contains($name, 'nvme') || $ctx === 'storagebackplane') {
            return self::roleLabel('Storage temperature', 'storage', $roleCounts, $fallbackIndex);
        }

        if (str_contains($name, 'system board') || str_contains($name, 'planar') || str_contains($name, 'motherboard') || str_contains($name, 'baseboard') || str_contains($name, 'sysbrd') || $ctx === 'systemboard') {
            return self::roleLabel('System board temperature', 'sysboard', $roleCounts, $fallbackIndex);
        }

        if ($ctx === 'cpu' && ! isset($roleCounts['cpu'])) {
            $roleCounts['cpu'] = 1;

            return 'CPU temperature';
        }

        return self::numbered('Temperature', $fallbackIndex, 64);
    }

    /** @param array<string, int> $counts */
    private static function roleLabel(string $base, string $key, array &$counts, int $fallbackIndex): string
    {
        $n = ($counts[$key] ?? 0) + 1;
        $counts[$key] = $n;

        if ($n === 1) {
            return $base;
        }

        if ($n <= 8) {
            return "{$base} {$n}";
        }

        return self::numbered('Temperature', $fallbackIndex, 64);
    }
}
