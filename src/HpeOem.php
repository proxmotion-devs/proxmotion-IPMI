<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

/**
 * Documented HPE iLO 4/5/6 Redfish Oem.Hpe and legacy Oem.Hp deviations:
 * - Oem.Hp (iLO 4 / early iLO 5) vs Oem.Hpe (iLO 5 / iLO 6) namespace key
 * - iLO generation reported under Oem.{Hpe|Hp}.Manager[*].ManagerType or FirmwareVersion
 * - Legacy iLO 4 fan CurrentReading/Units and 0 sentinel on unused upper thermal thresholds
 * - HPE SmartStorage (ArrayControllers, LogicalDrives, PhysicalDrives with SSDEnduranceUtilizationPercentage)
 *   when standard Systems/{id}/Storage is absent
 */
final class HpeOem
{
    /**
     * @param  array<string, mixed>  $resource
     * @return array<string, mixed>|null
     */
    public static function oemBlock(array $resource): ?array
    {
        $oem = $resource['Oem'] ?? null;
        if (! is_array($oem)) {
            return null;
        }

        if (is_array($oem['Hpe'] ?? null)) {
            return $oem['Hpe'];
        }

        if (is_array($oem['Hp'] ?? null)) {
            return $oem['Hp'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $root
     * @param  list<array<string, mixed>>  $managers
     * @param  list<array<string, mixed>>  $systems
     */
    public static function isHpe(array $root, array $managers, array $systems): bool
    {
        if (self::oemBlock($root) !== null) {
            return true;
        }

        foreach ([...$managers, ...$systems] as $item) {
            if (self::oemBlock($item) !== null) {
                return true;
            }
            $haystack = strtolower((string) ($item['Manufacturer'] ?? '').' '.(string) ($item['Model'] ?? ''));
            if (str_contains($haystack, 'hpe') || str_contains($haystack, 'hewlett') || preg_match('/\bilo\s*[456]\b/', $haystack) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $root
     * @param  list<array<string, mixed>>  $managers
     */
    public static function generation(array $root, array $managers): ?string
    {
        $candidates = [];
        $rootOem = self::oemBlock($root);
        if (is_array($rootOem['Manager'] ?? null)) {
            foreach ($rootOem['Manager'] as $entry) {
                if (is_array($entry)) {
                    $candidates[] = Status::stringField($entry, 'ManagerType');
                }
            }
        }

        foreach ($managers as $manager) {
            $candidates[] = Status::stringField($manager, 'Model');
            $candidates[] = Status::stringField($manager, 'FirmwareVersion');
            $candidates[] = Status::stringField($manager, 'Name');
        }

        foreach ($candidates as $text) {
            if ($text !== null && preg_match('/\bilo\s*([456])\b/i', $text, $m) === 1) {
                return 'iLO '.$m[1];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $fan
     * @return array{value: int|float, unit: 'rpm'|'percent'}|null
     */
    public static function fanReading(array $fan): ?array
    {
        $value = Status::numberField($fan, 'CurrentReading');
        if ($value === null) {
            return null;
        }

        $oem = self::oemBlock($fan);
        $rawUnit = Status::stringField($fan, 'Units')
            ?? ($oem !== null ? Status::stringField($oem, 'Units') : null);

        if ($rawUnit === null) {
            return null;
        }

        $u = strtolower($rawUnit);
        if ($u === 'percent' || $u === '%') {
            return ['value' => $value, 'unit' => 'percent'];
        }
        if ($u === 'rpm' || $u === 'rev/min' || $u === '{rev}/min') {
            return ['value' => $value, 'unit' => 'rpm'];
        }

        return null;
    }

    /** @param array<string, mixed> $sensor */
    public static function cleanUpperThreshold(array $sensor, int|float|null $threshold): int|float|null
    {
        if ($threshold === null) {
            return null;
        }

        if (self::oemBlock($sensor) !== null && ($threshold === 0 || $threshold === 0.0)) {
            return null;
        }

        return $threshold;
    }

    /** @param array<string, mixed> $system */
    public static function readSmartStorage(RedfishClient $client, CollectorContext $ctx, array $system, string $systemScope): bool
    {
        $oem = self::oemBlock($system);
        $smartLink = $oem['Links']['SmartStorage'] ?? $oem['links']['SmartStorage'] ?? $oem['SmartStorage'] ?? null;
        $smart = $client->get($smartLink);
        if ($smart === null) {
            return false;
        }

        $controllers = $client->members($smart['Links']['ArrayControllers'] ?? $smart['links']['ArrayControllers'] ?? $smart['ArrayControllers'] ?? null);
        $added = false;

        foreach ($controllers as $controller) {
            if (Status::isAbsent($controller)) {
                continue;
            }

            $serial = Status::stringField($controller, 'SerialNumber');
            $odata = $controller['@odata.id'] ?? null;
            if (! $ctx->markSeen('raid', $odata, $serial)) {
                continue;
            }

            $ctrlRawId = Status::stringField($controller, 'Id') ?? IdSlug::tailOfUri(is_string($odata) ? $odata : null);
            $ctrlIndex = $ctx->nextIndex('raid');
            $ctrlLabel = Labels::numbered('Storage controller', $ctrlIndex, 16);
            $ctrlHealth = Status::health($controller, true);
            $firmware = is_array($controller['FirmwareVersion'] ?? null)
                ? Status::stringField($controller['FirmwareVersion']['Current'] ?? [], 'VersionString')
                : Status::stringField($controller, 'FirmwareVersion');

            $ctx->addComponent('raid', IdSlug::component('raid', $systemScope, $ctrlRawId), $ctrlLabel, $ctrlHealth, [
                'Name' => Status::stringField($controller, 'Name'),
                'Model' => Status::stringField($controller, 'Model'),
                'Serial number' => $serial,
                'Firmware' => $firmware,
            ], match ($ctrlHealth) {
                'critical' => 'The storage controller reported a critical fault.',
                'warning' => 'The storage controller reported a warning.',
                default => null,
            });
            $added = true;

            foreach ($client->members($controller['Links']['LogicalDrives'] ?? $controller['links']['LogicalDrives'] ?? $controller['LogicalDrives'] ?? null) as $logical) {
                if (Status::isAbsent($logical) || ! $ctx->markSeen('volume', $logical['@odata.id'] ?? null)) {
                    continue;
                }
                $volRawId = Status::stringField($logical, 'Id') ?? IdSlug::tailOfUri(is_string($logical['@odata.id'] ?? null) ? $logical['@odata.id'] : null);
                $volIndex = $ctx->nextIndex('volume');
                $volLabel = Labels::numbered('Volume', $volIndex, 32);
                $volHealth = Status::health($logical, true);
                $raid = Status::stringField($logical, 'Raid');
                if ($raid !== null && ! str_starts_with(strtoupper($raid), 'RAID')) {
                    $raid = 'RAID '.$raid;
                }
                $capMiB = Status::numberField($logical, 'CapacityMiB');

                $ctx->addComponent('volume', IdSlug::component('volume', $ctrlRawId, $volRawId), $volLabel, $volHealth, [
                    'Name' => Status::stringField($logical, 'LogicalDriveName') ?? Status::stringField($logical, 'Name'),
                    'RAID level' => $raid,
                    'Capacity (GiB)' => $capMiB !== null && $capMiB > 0 ? Status::cleanNumber(round(((float) $capMiB) / 1024.0, 1)) : null,
                ], match ($volHealth) {
                    'critical' => 'The logical volume has failed.',
                    'warning' => 'The logical volume is degraded or rebuilding.',
                    default => null,
                });
            }

            foreach ($client->members($controller['Links']['PhysicalDrives'] ?? $controller['links']['PhysicalDrives'] ?? $controller['PhysicalDrives'] ?? null) as $disk) {
                if (Status::isAbsent($disk)) {
                    continue;
                }
                $diskSerial = Status::stringField($disk, 'SerialNumber');
                if (! $ctx->markSeen('disk', $disk['@odata.id'] ?? null, $diskSerial)) {
                    continue;
                }

                $diskRawId = Status::stringField($disk, 'Id') ?? IdSlug::tailOfUri(is_string($disk['@odata.id'] ?? null) ? $disk['@odata.id'] : null);
                $diskIndex = $ctx->nextIndex('disk');
                $diskLabel = Labels::numbered('Drive', $diskIndex, 64);
                $diskHealth = Status::health($disk);
                $diskFirmware = is_array($disk['FirmwareVersion'] ?? null)
                    ? Status::stringField($disk['FirmwareVersion']['Current'] ?? [], 'VersionString')
                    : Status::stringField($disk, 'FirmwareVersion');
                $capMiB = Status::numberField($disk, 'CapacityMiB');
                $usedPct = Status::numberField($disk, 'SSDEnduranceUtilizationPercentage');
                $lifeLeft = ($usedPct !== null && $usedPct >= 0 && $usedPct <= 100) ? round(100.0 - (float) $usedPct, 2) : null;
                if ($lifeLeft !== null && floor($lifeLeft) === $lifeLeft) {
                    $lifeLeft = (int) $lifeLeft;
                }

                $compId = $ctx->addComponent('disk', IdSlug::component('disk', $ctrlRawId, $diskRawId), $diskLabel, $diskHealth, [
                    'Name' => Status::stringField($disk, 'Location') ?? Status::stringField($disk, 'Name'),
                    'Model' => Status::stringField($disk, 'Model'),
                    'Serial number' => $diskSerial,
                    'Firmware' => $diskFirmware,
                    'Protocol' => Status::stringField($disk, 'InterfaceType'),
                    'Media type' => Status::stringField($disk, 'MediaType'),
                    'Capacity (GiB)' => $capMiB !== null && $capMiB > 0 ? Status::cleanNumber(round(((float) $capMiB) / 1024.0, 1)) : null,
                    'Rotation speed (RPM)' => Status::numberField($disk, 'RotationalSpeedRpm'),
                    'Predicted life left (%)' => $lifeLeft,
                ], match ($diskHealth) {
                    'critical' => 'The drive has failed.',
                    'warning' => 'The drive reported a warning.',
                    default => null,
                });

                if ($compId !== null && $lifeLeft !== null) {
                    $lifeLabel = ($diskIndex >= 1 && $diskIndex <= 64) ? "Drive {$diskIndex} life left" : 'Drive life left';
                    $ctx->addMetric(IdSlug::metric($compId, 'life_left'), $lifeLabel, $lifeLeft, 'percent', $compId);
                }
            }
        }

        return $added;
    }
}
