<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

use Proxmotion\Extension\Device;

final class RedfishReader
{
    /** @param array<string, mixed> $root */
    public static function read(RedfishClient $client, CollectorContext $ctx, array $root, Device $device): void
    {
        $managers = isset($root['Managers']) ? $client->members($root['Managers']) : [];
        $systems = isset($root['Systems']) ? $client->members($root['Systems']) : [];
        $chassisList = isset($root['Chassis']) ? $client->members($root['Chassis']) : [];

        $ctrlInfo = ControllerInfo::detect($root, $managers, $systems, $chassisList);

        $presentManagers = array_values(array_filter($managers, static fn (array $m): bool => ! Status::isAbsent($m)));
        $managerTotal = count($presentManagers);
        foreach ($presentManagers as $manager) {
            $odata = is_string($manager['@odata.id'] ?? null) ? $manager['@odata.id'] : null;
            if (! $ctx->markSeen('bmc', $odata)) {
                continue;
            }
            $rawId = Status::stringField($manager, 'Id') ?? IdSlug::tailOfUri($odata);
            $index = $ctx->nextIndex('bmc');
            $label = Labels::singletonOrNumbered('Management controller', $index, $managerTotal, 8);
            $health = Status::health($manager, true);

            $ctx->addComponent('system', IdSlug::component('bmc', $rawId), $label, $health, [
                'Controller' => $ctrlInfo['controller'],
                'Generation' => $ctrlInfo['generation'],
                'Firmware' => Status::stringField($manager, 'FirmwareVersion'),
                'Model' => Status::stringField($manager, 'Model'),
            ], match ($health) {
                'critical' => 'The management controller reported a critical fault.',
                'warning' => 'The management controller reported a warning.',
                default => null,
            });
        }

        $scopes = array_map(static fn (array $c): string => Status::stringField($c, 'Id') ?? IdSlug::tailOfUri(is_string($c['@odata.id'] ?? null) ? $c['@odata.id'] : null), $chassisList);
        if ($ctx->mainChassis !== null && ! $client->incomplete() && ! in_array($ctx->mainChassis, $scopes, true)) {
            $ctx->mainChassis = null;
        }

        // Power first: a large or slow server may reach the limits of one reading before its last part.
        foreach ($chassisList as $chassis) {
            if (Status::isAbsent($chassis)) {
                continue;
            }
            $odata = is_string($chassis['@odata.id'] ?? null) ? $chassis['@odata.id'] : null;
            $chassisScope = Status::stringField($chassis, 'Id') ?? IdSlug::tailOfUri($odata);

            PowerReader::read($client, $ctx, $chassis, $chassisScope);
            ThermalReader::read($client, $ctx, $chassis, $chassisScope);
        }

        $presentSystems = array_values(array_filter($systems, static fn (array $s): bool => ! Status::isAbsent($s)));

        // Disks before processors and memory modules: each module is a page of its own.
        foreach ($presentSystems as $system) {
            $odata = is_string($system['@odata.id'] ?? null) ? $system['@odata.id'] : null;
            $systemScope = Status::stringField($system, 'Id') ?? IdSlug::tailOfUri($odata);
            StorageReader::readSystemStorage($client, $ctx, $system, $systemScope);
        }

        foreach ($chassisList as $chassis) {
            if (Status::isAbsent($chassis)) {
                continue;
            }
            $odata = is_string($chassis['@odata.id'] ?? null) ? $chassis['@odata.id'] : null;
            $chassisScope = Status::stringField($chassis, 'Id') ?? IdSlug::tailOfUri($odata);

            StorageReader::readChassisDrives($client, $ctx, $chassis, $chassisScope);
        }

        $systemTotal = count($presentSystems);
        $firstBios = null;

        foreach ($presentSystems as $system) {
            $bios = SystemReader::read($client, $ctx, $system, $systemTotal);
            if ($firstBios === null && $bios !== null) {
                $firstBios = $bios;
            }
        }

        if ($client->incomplete()) {
            $ctx->addComponent('system', 'reading', 'Reading', 'unknown', [], 'Some parts did not answer or were beyond the limits of one reading. What is missing here may still exist.');
        }

        EventReader::read($client, $ctx, $device, $presentSystems, $presentManagers);

        self::populateDeviceIdentity($ctx, $root, $presentSystems, $chassisList, $presentManagers, $ctrlInfo['firmware'] ?? $firstBios);
    }

    /**
     * @param  array<string, mixed>  $root
     * @param  list<array<string, mixed>>  $systems
     * @param  list<array<string, mixed>>  $chassisList
     * @param  list<array<string, mixed>>  $managers
     */
    private static function populateDeviceIdentity(
        CollectorContext $ctx,
        array $root,
        array $systems,
        array $chassisList,
        array $managers,
        ?string $firmware,
    ): void {
        $vendor = self::firstString($systems, 'Manufacturer')
            ?? self::firstString($chassisList, 'Manufacturer')
            ?? Status::stringField($root, 'Vendor');

        $model = self::firstString($systems, 'Model')
            ?? self::firstString($chassisList, 'Model')
            ?? Status::stringField($root, 'Product');

        $serial = self::firstSerial($systems) ?? self::firstSerial($chassisList);
        $name = self::firstString($systems, 'HostName') ?? self::firstString($managers, 'HostName');

        $ctx->observation->device($vendor, $model, $serial, $firmware, $name);
    }

    /** @param list<array<string, mixed>> $items */
    private static function firstString(array $items, string $key): ?string
    {
        foreach ($items as $item) {
            $val = Status::stringField($item, $key);
            if ($val !== null) {
                return $val;
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $items */
    private static function firstSerial(array $items): ?string
    {
        foreach ($items as $item) {
            $raw = Status::stringField($item, 'SerialNumber');
            if ($raw !== null && CollectorContext::usableSerial($raw) !== null) {
                return $raw;
            }
        }

        return null;
    }
}
