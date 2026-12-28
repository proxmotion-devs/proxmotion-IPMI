<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

final class PowerReader
{
    /** @param array<string, mixed> $chassis */
    public static function read(RedfishClient $client, CollectorContext $ctx, array $chassis, string $chassisScope): void
    {
        $inputWatts = null;
        $energyKwh = null;

        if (isset($chassis['EnvironmentMetrics']) && $ctx->markSeen('env-metrics', $chassis['EnvironmentMetrics'])) {
            $env = $client->get($chassis['EnvironmentMetrics']);
            if (is_array($env)) {
                $powerBlock = is_array($env['PowerWatts'] ?? null) ? $env['PowerWatts'] : [];
                $powerCtx = strtolower((string) ($powerBlock['PhysicalContext'] ?? ''));
                if ($powerCtx !== 'dcoutput') {
                    $inputWatts = Status::numberField($powerBlock, 'Reading');
                }

                $kwh = Status::nestedNumber($env, 'EnergykWh', 'Reading') ?? DellOem::energyKwh($env);
                if ($kwh !== null && $kwh >= 0) {
                    $energyKwh = $kwh;
                }
            }
        }

        $foundModernPsus = false;
        $foundModernRedundancy = false;

        if (isset($chassis['PowerSubsystem'])) {
            $powerSub = $client->get($chassis['PowerSubsystem']);
            if (is_array($powerSub)) {
                if (is_array($powerSub['PowerSupplyRedundancy'] ?? null) && $powerSub['PowerSupplyRedundancy'] !== []) {
                    self::readRedundancyList($ctx, $powerSub['PowerSupplyRedundancy'], $chassisScope);
                    $foundModernRedundancy = true;
                }
                $foundModernPsus = self::readSubsystemPsus($client, $ctx, $powerSub, $chassisScope);
            }
        }

        if (($inputWatts === null || ! $foundModernPsus || ! $foundModernRedundancy) && isset($chassis['Power']) && $ctx->markSeen('legacy-power', $chassis['Power'])) {
            $power = $client->get($chassis['Power']);
            if (is_array($power)) {
                if (is_array($power['PowerControl'] ?? null)) {
                    foreach ($power['PowerControl'] as $pc) {
                        if (! is_array($pc) || Status::isAbsent($pc)) {
                            continue;
                        }
                        $physCtx = strtolower((string) ($pc['PhysicalContext'] ?? ''));
                        if ($inputWatts === null && $physCtx !== 'dcoutput') {
                            $watts = Status::numberField($pc, 'PowerConsumedWatts');
                            if ($watts !== null && $watts >= 0) {
                                $inputWatts = $watts;
                            }
                        }
                        if ($energyKwh === null) {
                            $oemKwh = DellOem::energyKwh($pc);
                            if ($oemKwh !== null && $oemKwh >= 0) {
                                $energyKwh = $oemKwh;
                            }
                        }
                    }
                }

                if (! $foundModernRedundancy && is_array($power['Redundancy'] ?? null) && $power['Redundancy'] !== []) {
                    self::readRedundancyList($ctx, $power['Redundancy'], $chassisScope);
                }

                if (! $foundModernPsus && is_array($power['PowerSupplies'] ?? null)) {
                    self::readLegacyPsus($ctx, $power['PowerSupplies'], $chassisScope);
                }
            }
        }

        if ($inputWatts !== null || $energyKwh !== null) {
            $ctx->mainChassis ??= $chassisScope;
            $isMain = $ctx->mainChassis === $chassisScope;
            $powerIndex = $ctx->nextIndex('chassis-power');
            if ($inputWatts !== null) {
                $powerKey = $isMain ? 'power.input_watts' : IdSlug::metric('power-'.$chassisScope, 'input_watts');
                $powerLabel = $isMain ? 'Input power' : (($powerIndex <= 8) ? "Chassis {$powerIndex} input power" : 'Input power');
                $ctx->addMetric($powerKey, $powerLabel, $inputWatts, 'watt');
            }
            if ($energyKwh !== null) {
                $energyKey = $isMain ? 'energy.consumed_kwh' : IdSlug::metric('energy-'.$chassisScope, 'consumed_kwh');
                $energyLabel = $isMain ? 'Energy consumed' : (($powerIndex <= 8) ? "Chassis {$powerIndex} energy consumed" : 'Energy consumed');
                $ctx->addMetric($energyKey, $energyLabel, $energyKwh, 'kwh');
            }
        }
    }

    /** @param array<string, mixed> $powerSub */
    private static function readSubsystemPsus(RedfishClient $client, CollectorContext $ctx, array $powerSub, string $chassisScope): bool
    {
        $added = false;
        foreach ($client->members($powerSub['PowerSupplies'] ?? null) as $psu) {
            if (Status::isAbsent($psu)) {
                continue;
            }

            $serial = Status::stringField($psu, 'SerialNumber');
            $odata = is_string($psu['@odata.id'] ?? null) ? $psu['@odata.id'] : null;
            if (! $ctx->markSeen('psu', $odata, $serial)) {
                continue;
            }

            $metrics = isset($psu['Metrics']) ? $client->get($psu['Metrics']) : null;
            $inputVoltage = (is_array($metrics) ? Status::nestedNumber($metrics, 'InputVoltage', 'Reading') : null)
                ?? Status::numberField($psu, 'LineInputVoltage');
            $psuInputWatts = (is_array($metrics) ? Status::nestedNumber($metrics, 'InputPowerWatts', 'Reading') : null)
                ?? Status::numberField($psu, 'PowerInputWatts');
            $psuDcOutputWatts = (is_array($metrics) ? Status::nestedNumber($metrics, 'OutputPowerWatts', 'Reading') : null)
                ?? Status::numberField($psu, 'PowerOutputWatts')
                ?? Status::numberField($psu, 'LastPowerOutputWatts');

            $rawId = Status::stringField($psu, 'Id') ?? IdSlug::tailOfUri($odata);
            self::emitPsu($ctx, $chassisScope, $rawId, $psu, $serial, $inputVoltage, $psuInputWatts, $psuDcOutputWatts);
            $added = true;
        }

        return $added;
    }

    /** @param list<mixed> $items */
    private static function readLegacyPsus(CollectorContext $ctx, array $items, string $chassisScope): void
    {
        foreach ($items as $i => $psu) {
            if (! is_array($psu) || Status::isAbsent($psu)) {
                continue;
            }

            $serial = Status::stringField($psu, 'SerialNumber');
            $odata = is_string($psu['@odata.id'] ?? null) ? $psu['@odata.id'] : null;
            if (($odata !== null || $serial !== null) && ! $ctx->markSeen('psu', $odata, $serial)) {
                continue;
            }

            $rawId = Status::stringField($psu, 'MemberId')
                ?? Status::stringField($psu, 'Id')
                ?? Status::stringField($psu, 'Name')
                ?? (string) $i;

            $inputVoltage = Status::numberField($psu, 'LineInputVoltage');
            $psuInputWatts = Status::numberField($psu, 'PowerInputWatts');
            // PowerOutputWatts and LastPowerOutputWatts are DC output power, never AC input power.
            $psuDcOutputWatts = Status::numberField($psu, 'PowerOutputWatts')
                ?? Status::numberField($psu, 'LastPowerOutputWatts');

            self::emitPsu($ctx, $chassisScope, $rawId, $psu, $serial, $inputVoltage, $psuInputWatts, $psuDcOutputWatts);
        }
    }

    /** @param array<string, mixed> $psu */
    private static function emitPsu(
        CollectorContext $ctx,
        string $chassisScope,
        string $rawId,
        array $psu,
        ?string $serial,
        int|float|null $inputVoltage,
        int|float|null $psuInputWatts,
        int|float|null $psuDcOutputWatts,
    ): void {
        $index = $ctx->nextIndex('psu');
        $label = Labels::numbered('Power supply', $index, 8);
        $health = Status::health($psu);

        $compId = $ctx->addComponent('psu', IdSlug::component('psu', $chassisScope, $rawId), $label, $health, [
            'Name' => Status::stringField($psu, 'Name'),
            'Manufacturer' => Status::stringField($psu, 'Manufacturer'),
            'Model' => Status::stringField($psu, 'Model'),
            'Part number' => Status::stringField($psu, 'PartNumber'),
            'Serial number' => $serial,
            'Firmware' => Status::stringField($psu, 'FirmwareVersion'),
            'Input type' => Status::stringField($psu, 'PowerSupplyType'),
            'Capacity (W)' => Status::numberField($psu, 'PowerCapacityWatts'),
            'Input voltage (V)' => $inputVoltage,
            'Input power (W)' => $psuInputWatts,
            'DC output power (W)' => $psuDcOutputWatts,
        ], match ($health) {
            'critical' => 'The power supply has failed or has no input power.',
            'warning' => 'The power supply reported a warning or lost input power.',
            default => null,
        });

        if ($compId !== null && $psuInputWatts !== null) {
            $inLabel = ($index >= 1 && $index <= 8) ? "Power supply {$index} input power" : 'Power supply input power';
            $ctx->addMetric(IdSlug::metric($compId, 'input_watts'), $inLabel, $psuInputWatts, 'watt', $compId);
        }

        if ($compId !== null && $psuDcOutputWatts !== null) {
            $dcLabel = ($index >= 1 && $index <= 8) ? "Power supply {$index} DC output power" : 'Power supply DC output power';
            $ctx->addMetric(IdSlug::metric($compId, 'dc_output_watts'), $dcLabel, $psuDcOutputWatts, 'watt', $compId);
        }
    }

    /** @param list<mixed> $items */
    private static function readRedundancyList(CollectorContext $ctx, array $items, string $chassisScope): void
    {
        $valid = array_values(array_filter($items, static fn (mixed $r): bool => is_array($r) && ! Status::isAbsent($r)));
        $total = count($valid);

        foreach ($valid as $i => $redundancy) {
            $odata = is_string($redundancy['@odata.id'] ?? null) ? $redundancy['@odata.id'] : null;
            if ($odata !== null && ! $ctx->markSeen('psu-redundancy', $odata)) {
                continue;
            }

            $rawId = Status::stringField($redundancy, 'MemberId') ?? (string) $i;
            $index = $ctx->nextIndex('psu-redundancy');
            $label = Labels::singletonOrNumbered('Power redundancy', $index, $total, 8);
            $health = Status::health($redundancy, true);
            $mode = Status::stringField($redundancy, 'Mode') ?? Status::stringField($redundancy, 'RedundancyType');
            $minNeeded = Status::numberField($redundancy, 'MinNumNeeded') ?? Status::numberField($redundancy, 'MinNeededInGroup');

            $ctx->addComponent('psu', IdSlug::component('psu-redundancy', $chassisScope, $rawId), $label, $health, [
                'Redundancy mode' => $mode,
                'Minimum needed' => $minNeeded,
            ], match ($health) {
                'critical' => 'Power supply redundancy is lost.',
                'warning' => 'Power supply redundancy is degraded.',
                default => null,
            });
        }
    }
}
