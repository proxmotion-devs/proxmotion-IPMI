<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

/**
 * Documented Dell iDRAC Redfish Oem.Dell deviations:
 * - iDRAC 8 vs iDRAC 9 generation markers on DellSystem / Manager.Model (13G vs 14G-16G)
 * - DellPhysicalDisk.RemainingRatedWriteEndurance (0..100, with 255 meaning N/A)
 * - DellVirtualDisk.RaidTypes when standard Volume.RAIDType is omitted
 * - Oem.Dell cumulative energy kWh when EnvironmentMetrics.EnergykWh is omitted
 */
final class DellOem
{
    /**
     * @param  array<string, mixed>  $root
     * @param  list<array<string, mixed>>  $managers
     * @param  list<array<string, mixed>>  $systems
     */
    public static function isDell(array $root, array $managers, array $systems): bool
    {
        if (is_array($root['Oem']['Dell'] ?? null)) {
            return true;
        }

        $product = strtolower((string) ($root['Product'] ?? '').' '.(string) ($root['Vendor'] ?? ''));
        if (str_contains($product, 'idrac') || str_contains($product, 'dell')) {
            return true;
        }

        foreach ([...$managers, ...$systems] as $item) {
            if (is_array($item['Oem']['Dell'] ?? null)) {
                return true;
            }
            $haystack = strtolower(
                (string) ($item['Manufacturer'] ?? '').' '.(string) ($item['Model'] ?? '').' '.(string) ($item['Id'] ?? '')
            );
            if (str_contains($haystack, 'dell') || str_contains($haystack, 'idrac')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $root
     * @param  list<array<string, mixed>>  $managers
     * @param  list<array<string, mixed>>  $systems
     */
    public static function generation(array $root, array $managers, array $systems): ?string
    {
        $candidates = [
            Status::stringField($root, 'Product'),
        ];

        foreach ($managers as $manager) {
            $candidates[] = Status::stringField($manager, 'Model');
            $candidates[] = Status::stringField($manager, 'Name');
        }

        foreach ($systems as $system) {
            $dellSystem = $system['Oem']['Dell']['DellSystem'] ?? null;
            if (is_array($dellSystem)) {
                $candidates[] = Status::stringField($dellSystem, 'SystemGeneration');
            }
        }

        foreach ($candidates as $text) {
            if ($text === null) {
                continue;
            }
            if (preg_match('/\bidrac\s*([89]|10)\b/i', $text, $m) === 1) {
                return 'iDRAC '.$m[1];
            }
            if (preg_match('/\b13g\b/i', $text) === 1) {
                return 'iDRAC 8';
            }
            if (preg_match('/\b1[456]g\b/i', $text) === 1) {
                return 'iDRAC 9';
            }
            if (preg_match('/\b17g\b/i', $text) === 1) {
                return 'iDRAC 10';
            }
        }

        foreach ($managers as $manager) {
            $fw = Status::stringField($manager, 'FirmwareVersion');
            if ($fw === null) {
                continue;
            }
            if (preg_match('/\A2\.\d+\.\d+\.\d+\z/', $fw) === 1) {
                return 'iDRAC 8';
            }
            if (preg_match('/\A[3-7]\.\d+\.\d+\.\d+\z/', $fw) === 1) {
                return 'iDRAC 9';
            }
        }

        return null;
    }

    /** @param array<string, mixed> $drive */
    public static function driveLifeLeftPercent(array $drive): int|float|null
    {
        $dellDisk = $drive['Oem']['Dell']['DellPhysicalDisk'] ?? null;
        if (! is_array($dellDisk)) {
            return null;
        }

        $endurance = Status::numberField($dellDisk, 'RemainingRatedWriteEndurance');
        if ($endurance === null || $endurance < 0 || $endurance > 100) {
            return null;
        }

        return $endurance;
    }

    /** @param array<string, mixed> $volume */
    public static function volumeRaidLevel(array $volume): ?string
    {
        $dellVd = $volume['Oem']['Dell']['DellVirtualDisk'] ?? null;
        if (! is_array($dellVd)) {
            return null;
        }

        return Status::stringField($dellVd, 'RaidTypes') ?? Status::stringField($dellVd, 'RAIDTypes');
    }

    /** @param array<string, mixed> $resource */
    public static function energyKwh(array $resource): int|float|null
    {
        $dell = $resource['Oem']['Dell'] ?? null;
        if (! is_array($dell)) {
            return null;
        }

        $direct = Status::numberField($dell, 'EnergyConsumptionkWh');
        if ($direct !== null && $direct >= 0) {
            return $direct;
        }

        if (is_array($dell['DellPowerControl'] ?? null)) {
            $nested = Status::numberField($dell['DellPowerControl'], 'EnergyConsumptionkWh');
            if ($nested !== null && $nested >= 0) {
                return $nested;
            }
        }

        return null;
    }
}
