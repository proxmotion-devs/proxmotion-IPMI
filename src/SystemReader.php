<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

final class SystemReader
{
    /** @param array<string, mixed> $system */
    public static function read(RedfishClient $client, CollectorContext $ctx, array $system, int $systemTotal): ?string
    {
        if (Status::isAbsent($system)) {
            return null;
        }

        $odata = is_string($system['@odata.id'] ?? null) ? $system['@odata.id'] : null;
        $rawId = Status::stringField($system, 'Id') ?? IdSlug::tailOfUri($odata);
        $index = $ctx->nextIndex('system');
        $label = Labels::singletonOrNumbered('System', $index, $systemTotal, 8);
        $health = Status::health($system, true);

        $biosVersion = Status::stringField($system, 'BiosVersion');
        if ($biosVersion === null && isset($system['Bios'])) {
            $bios = $client->get($system['Bios']);
            if (is_array($bios)) {
                $biosVersion = Status::stringField($bios, 'Version')
                    ?? (is_array($bios['Attributes'] ?? null) ? Status::stringField($bios['Attributes'], 'SystemBiosVersion') : null)
                    ?? (is_array($bios['Attributes'] ?? null) ? Status::stringField($bios['Attributes'], 'BiosVersion') : null);
            }
        }

        $ctx->addComponent('system', IdSlug::component('system', $rawId), $label, $health, [
            'Manufacturer' => Status::stringField($system, 'Manufacturer'),
            'Model' => Status::stringField($system, 'Model'),
            'Serial number' => Status::stringField($system, 'SerialNumber'),
            'Part number' => Status::stringField($system, 'PartNumber'),
            'BIOS version' => $biosVersion,
            'Power state' => Status::stringField($system, 'PowerState'),
        ], match ($health) {
            'critical' => 'The system reported a critical hardware fault.',
            'warning' => 'The system reported a hardware warning.',
            default => null,
        });

        self::readProcessors($client, $ctx, $system, $rawId);
        self::readMemory($client, $ctx, $system, $rawId);

        return $biosVersion;
    }

    /** @param array<string, mixed> $system */
    private static function readProcessors(RedfishClient $client, CollectorContext $ctx, array $system, string $systemScope): void
    {
        foreach ($client->members($system['Processors'] ?? null) as $cpu) {
            if (Status::isAbsent($cpu)) {
                continue;
            }

            $serial = Status::stringField($cpu, 'SerialNumber');
            $odata = is_string($cpu['@odata.id'] ?? null) ? $cpu['@odata.id'] : null;
            if (! $ctx->markSeen('cpu', $odata, $serial)) {
                continue;
            }

            $socket = Status::stringField($cpu, 'Socket');
            $rawId = Status::stringField($cpu, 'Id') ?? $socket ?? IdSlug::tailOfUri($odata);
            $index = $ctx->nextIndex('cpu');
            $label = Labels::numbered('Processor', $index, 16);
            $health = Status::health($cpu);

            $ctx->addComponent('cpu', IdSlug::component('cpu', $systemScope, $rawId), $label, $health, [
                'Socket' => $socket,
                'Manufacturer' => Status::stringField($cpu, 'Manufacturer'),
                'Model' => Status::stringField($cpu, 'Model'),
                'Serial number' => $serial,
                'Architecture' => Status::stringField($cpu, 'ProcessorArchitecture'),
                'Cores' => Status::numberField($cpu, 'TotalCores'),
                'Threads' => Status::numberField($cpu, 'TotalThreads'),
                'Max speed (MHz)' => Status::numberField($cpu, 'MaxSpeedMHz'),
            ], match ($health) {
                'critical' => 'The processor reported a critical fault.',
                'warning' => 'The processor reported a warning.',
                default => null,
            });
        }
    }

    /** @param array<string, mixed> $system */
    private static function readMemory(RedfishClient $client, CollectorContext $ctx, array $system, string $systemScope): void
    {
        foreach ($client->members($system['Memory'] ?? null) as $dimm) {
            if (Status::isAbsent($dimm)) {
                continue;
            }

            $capMiB = Status::numberField($dimm, 'CapacityMiB') ?? Status::numberField($dimm, 'SizeMB');
            // Empty slots on some older BMCs report State=Enabled or omit State with CapacityMiB=0 and no Manufacturer/SerialNumber.
            $serial = Status::stringField($dimm, 'SerialNumber');
            $manufacturer = Status::stringField($dimm, 'Manufacturer');
            if (($capMiB === 0 || $capMiB === 0.0) && $serial === null && $manufacturer === null) {
                continue;
            }

            $odata = is_string($dimm['@odata.id'] ?? null) ? $dimm['@odata.id'] : null;
            if (! $ctx->markSeen('memory', $odata, $serial)) {
                continue;
            }

            $rawId = Status::stringField($dimm, 'Id') ?? IdSlug::tailOfUri($odata);
            $slot = Status::stringField($dimm, 'DeviceLocator') ?? Status::stringField($dimm, 'Name') ?? $rawId;
            $index = $ctx->nextIndex('memory');
            $label = Labels::numbered('Memory module', $index, 64);
            $health = Status::health($dimm);

            $ctx->addComponent('memory', IdSlug::component('memory', $systemScope, $rawId), $label, $health, [
                'Slot' => $slot,
                'Capacity (GiB)' => $capMiB !== null && $capMiB > 0 ? Status::cleanNumber(round(((float) $capMiB) / 1024.0, 2)) : null,
                'Type' => Status::stringField($dimm, 'MemoryDeviceType') ?? Status::stringField($dimm, 'MemoryType'),
                'Speed (MHz)' => Status::numberField($dimm, 'OperatingSpeedMhz') ?? Status::numberField($dimm, 'OperatingSpeedMHz'),
                'Manufacturer' => $manufacturer,
                'Part number' => Status::stringField($dimm, 'PartNumber'),
                'Serial number' => $serial,
            ], match ($health) {
                'critical' => 'The memory module reported a critical fault.',
                'warning' => 'The memory module reported correctable errors or a warning.',
                default => null,
            });
        }
    }
}
