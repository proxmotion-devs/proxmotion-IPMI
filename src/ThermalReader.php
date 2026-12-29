<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

final class ThermalReader
{
    /** @param array<string, mixed> $chassis */
    public static function read(RedfishClient $client, CollectorContext $ctx, array $chassis, string $chassisScope): void
    {
        $consumedSensorPaths = [];
        $foundModernFans = false;
        $foundModernTemps = false;
        $foundRedundancy = false;

        if (isset($chassis['ThermalSubsystem'])) {
            $thermalSub = $client->get($chassis['ThermalSubsystem']);
            if (is_array($thermalSub)) {
                $foundRedundancy = RedundancyReader::read($ctx, 'fan', $thermalSub['FanRedundancy'] ?? null, $chassisScope);
                $foundModernFans = self::readSubsystemFans($client, $ctx, $thermalSub, $chassisScope, $consumedSensorPaths);
            }
        }

        if (isset($chassis['Sensors'])) {
            [$sensorTemps, $sensorFans] = self::readChassisSensors($client, $ctx, $chassis['Sensors'], $chassisScope, $consumedSensorPaths);
            $foundModernTemps = $sensorTemps > 0;
            $foundModernFans = $foundModernFans || $sensorFans > 0;
        }

        if ((! $foundModernTemps || ! $foundModernFans) && isset($chassis['Thermal'])) {
            $thermal = $client->get($chassis['Thermal']);
            if (is_array($thermal)) {
                if (! $foundModernTemps && is_array($thermal['Temperatures'] ?? null)) {
                    self::readLegacyTemperatures($ctx, $thermal['Temperatures'], $chassisScope);
                }
                if (! $foundModernFans && is_array($thermal['Fans'] ?? null)) {
                    self::readLegacyFans($ctx, $thermal['Fans'], $chassisScope);
                }
                if (! $foundRedundancy) {
                    RedundancyReader::read($ctx, 'fan', $thermal['Redundancy'] ?? null, $chassisScope);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $thermalSub
     * @param  array<string, true>  $consumedSensorPaths
     */
    private static function readSubsystemFans(RedfishClient $client, CollectorContext $ctx, array $thermalSub, string $chassisScope, array &$consumedSensorPaths): bool
    {
        $added = false;
        foreach ($client->members($thermalSub['Fans'] ?? null) as $fan) {
            if (Status::isAbsent($fan)) {
                continue;
            }

            $serial = Status::stringField($fan, 'SerialNumber');
            $odata = is_string($fan['@odata.id'] ?? null) ? $fan['@odata.id'] : null;
            if (! $ctx->markSeen('fan', $odata, $serial)) {
                continue;
            }

            $linkedSensor = null;
            $speedBlock = is_array($fan['SpeedPercent'] ?? null) ? $fan['SpeedPercent'] : [];
            $dsPath = RedfishClient::normalizeLink($speedBlock['DataSourceUri'] ?? null);
            if ($dsPath !== null) {
                $consumedSensorPaths[RedfishClient::canonicalKey($dsPath)] = true;
                $linkedSensor = $client->get($dsPath);
            }

            $value = null;
            $unit = null;
            if (is_array($linkedSensor)) {
                $parsed = self::parseFanSensorReading($linkedSensor);
                if ($parsed !== null) {
                    $value = $parsed['value'];
                    $unit = $parsed['unit'];
                }
            }

            if ($value === null) {
                $rpm = Status::numberField($speedBlock, 'SpeedRPM');
                $pct = Status::numberField($speedBlock, 'Reading');
                if ($rpm !== null) {
                    $value = $rpm;
                    $unit = 'rpm';
                } elseif ($pct !== null) {
                    $value = $pct;
                    $unit = 'percent';
                }
            }

            $rawId = Status::stringField($fan, 'Id') ?? IdSlug::tailOfUri($odata);
            $rawName = Status::stringField($fan, 'Name');
            $index = $ctx->nextIndex('fan');
            $label = Labels::numbered('Fan', $index, 64);
            $health = Status::health($fan);
            if ($health === 'unknown' && is_array($linkedSensor)) {
                $health = Status::health($linkedSensor);
            }

            $thresholds = is_array($linkedSensor) ? self::structuredThresholds($linkedSensor, false) : [];
            $details = array_merge([
                'Sensor' => $rawName,
                'Location' => Status::stringField($fan, 'PhysicalContext'),
                'Model' => Status::stringField($fan, 'Model'),
                'Serial number' => $serial,
            ], $thresholds);

            $compId = $ctx->addComponent('fan', IdSlug::component('fan', $chassisScope, $rawId), $label, $health, $details, self::fanProblem($health));
            if ($compId !== null && $value !== null && $unit !== null) {
                $ctx->addMetric(IdSlug::metric($compId, $unit), $label, $value, $unit, $compId);
            }
            $added = true;
        }

        return $added;
    }

    /**
     * @param  array<string, true>  $consumedSensorPaths
     * @return array{0: int, 1: int}
     */
    private static function readChassisSensors(RedfishClient $client, CollectorContext $ctx, mixed $sensorsLink, string $chassisScope, array $consumedSensorPaths): array
    {
        $temps = 0;
        $fans = 0;

        foreach ($client->members($sensorsLink) as $sensor) {
            if (Status::isAbsent($sensor)) {
                continue;
            }

            $odata = is_string($sensor['@odata.id'] ?? null) ? $sensor['@odata.id'] : null;
            $norm = RedfishClient::normalizeLink($odata);
            if ($norm !== null && isset($consumedSensorPaths[RedfishClient::canonicalKey($norm)])) {
                continue;
            }

            $type = strtolower((string) ($sensor['ReadingType'] ?? ''));
            $units = strtolower((string) ($sensor['ReadingUnits'] ?? ''));

            if ($type === 'temperature' || in_array($units, ['cel', 'c', 'celsius', 'degc', 'f', 'degf', '[degf]'], true)) {
                if (! $ctx->markSeen('temperature', $odata)) {
                    continue;
                }

                $rawId = Status::stringField($sensor, 'Id') ?? IdSlug::tailOfUri($odata);
                $rawName = Status::stringField($sensor, 'Name');
                $phys = Status::stringField($sensor, 'PhysicalContext');
                $index = $ctx->nextIndex('temperature');
                $label = Labels::temperature($rawName, $phys, $ctx->tempRoleCounts, $index);
                $health = Status::health($sensor);
                $reading = Status::numberField($sensor, 'Reading');
                if ($reading !== null && in_array($units, ['f', 'degf', '[degf]'], true)) {
                    $reading = Status::cleanNumber(round((((float) $reading) - 32.0) * 5.0 / 9.0, 2));
                }

                $details = array_merge([
                    'Sensor' => $rawName,
                    'Location' => $phys,
                ], self::structuredThresholds($sensor, true));

                $compId = $ctx->addComponent('temperature', IdSlug::component('temp', $chassisScope, $rawId), $label, $health, $details, self::tempProblem($health));
                if ($compId !== null && $reading !== null) {
                    $ctx->addMetric(IdSlug::metric($compId, 'celsius'), $label, $reading, 'celsius', $compId);
                }
                $temps++;

                continue;
            }

            $fanReading = self::parseFanSensorReading($sensor);
            if ($fanReading !== null || ($type === 'rotational') || ($type === 'percent' && in_array(strtolower((string) ($sensor['PhysicalContext'] ?? '')), ['fan', 'coolingsubsystem'], true))) {
                if (! $ctx->markSeen('fan', $odata)) {
                    continue;
                }

                $rawId = Status::stringField($sensor, 'Id') ?? IdSlug::tailOfUri($odata);
                $rawName = Status::stringField($sensor, 'Name');
                $index = $ctx->nextIndex('fan');
                $label = Labels::numbered('Fan', $index, 64);
                $health = Status::health($sensor);

                $details = array_merge([
                    'Sensor' => $rawName,
                    'Location' => Status::stringField($sensor, 'PhysicalContext'),
                ], self::structuredThresholds($sensor, false));

                $compId = $ctx->addComponent('fan', IdSlug::component('fan', $chassisScope, $rawId), $label, $health, $details, self::fanProblem($health));
                if ($compId !== null && $fanReading !== null) {
                    $ctx->addMetric(IdSlug::metric($compId, $fanReading['unit']), $label, $fanReading['value'], $fanReading['unit'], $compId);
                }
                $fans++;
            }
        }

        return [$temps, $fans];
    }

    /** @param list<mixed> $items */
    private static function readLegacyTemperatures(CollectorContext $ctx, array $items, string $chassisScope): void
    {
        foreach ($items as $i => $temp) {
            if (! is_array($temp) || Status::isAbsent($temp)) {
                continue;
            }

            $rawName = Status::stringField($temp, 'Name');
            $memberId = Status::stringField($temp, 'MemberId') ?? (string) $i;
            $stableKey = $rawName ?? $memberId;
            $odata = is_string($temp['@odata.id'] ?? null) ? $temp['@odata.id'] : null;
            if ($odata !== null && ! $ctx->markSeen('temperature', $odata)) {
                continue;
            }

            $phys = Status::stringField($temp, 'PhysicalContext');
            $index = $ctx->nextIndex('temperature');
            $label = Labels::temperature($rawName, $phys, $ctx->tempRoleCounts, $index);
            $health = Status::health($temp);
            $reading = Status::numberField($temp, 'ReadingCelsius');

            $details = [
                'Sensor' => $rawName,
                'Location' => $phys,
                'Upper warning (°C)' => HpeOem::cleanUpperThreshold($temp, Status::numberField($temp, 'UpperThresholdNonCritical')),
                'Upper critical (°C)' => HpeOem::cleanUpperThreshold($temp, Status::numberField($temp, 'UpperThresholdCritical')),
                'Upper fatal (°C)' => HpeOem::cleanUpperThreshold($temp, Status::numberField($temp, 'UpperThresholdFatal')),
                'Lower warning (°C)' => Status::numberField($temp, 'LowerThresholdNonCritical'),
                'Lower critical (°C)' => Status::numberField($temp, 'LowerThresholdCritical'),
                'Lower fatal (°C)' => Status::numberField($temp, 'LowerThresholdFatal'),
            ];

            $compId = $ctx->addComponent('temperature', IdSlug::component('temp', $chassisScope, $stableKey), $label, $health, $details, self::tempProblem($health));
            if ($compId !== null && $reading !== null) {
                $ctx->addMetric(IdSlug::metric($compId, 'celsius'), $label, $reading, 'celsius', $compId);
            }
        }
    }

    /** @param list<mixed> $items */
    private static function readLegacyFans(CollectorContext $ctx, array $items, string $chassisScope): void
    {
        foreach ($items as $i => $fan) {
            if (! is_array($fan) || Status::isAbsent($fan)) {
                continue;
            }

            $rawName = Status::stringField($fan, 'Name') ?? Status::stringField($fan, 'FanName');
            $memberId = Status::stringField($fan, 'MemberId') ?? (string) $i;
            $stableKey = $rawName ?? $memberId;
            $odata = is_string($fan['@odata.id'] ?? null) ? $fan['@odata.id'] : null;
            if ($odata !== null && ! $ctx->markSeen('fan', $odata)) {
                continue;
            }

            $index = $ctx->nextIndex('fan');
            $label = Labels::numbered('Fan', $index, 64);
            $health = Status::health($fan);
            $reading = self::parseLegacyFanReading($fan);

            $details = [
                'Sensor' => $rawName,
                'Location' => Status::stringField($fan, 'PhysicalContext'),
                'Upper warning' => Status::numberField($fan, 'UpperThresholdNonCritical'),
                'Upper critical' => Status::numberField($fan, 'UpperThresholdCritical'),
                'Upper fatal' => Status::numberField($fan, 'UpperThresholdFatal'),
                'Lower warning' => Status::numberField($fan, 'LowerThresholdNonCritical'),
                'Lower critical' => Status::numberField($fan, 'LowerThresholdCritical'),
                'Lower fatal' => Status::numberField($fan, 'LowerThresholdFatal'),
            ];

            $compId = $ctx->addComponent('fan', IdSlug::component('fan', $chassisScope, $stableKey), $label, $health, $details, self::fanProblem($health));
            if ($compId !== null && $reading !== null) {
                $ctx->addMetric(IdSlug::metric($compId, $reading['unit']), $label, $reading['value'], $reading['unit'], $compId);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $sensor
     * @return array{value: int|float, unit: 'rpm'|'percent'}|null
     */
    private static function parseFanSensorReading(array $sensor): ?array
    {
        $reading = Status::numberField($sensor, 'Reading');
        if ($reading === null) {
            return null;
        }

        $type = strtolower((string) ($sensor['ReadingType'] ?? ''));
        $units = strtolower((string) ($sensor['ReadingUnits'] ?? ''));

        if ($type === 'rotational' || in_array($units, ['rpm', '{rev}/min', 'rev/min'], true)) {
            return ['value' => $reading, 'unit' => 'rpm'];
        }

        if ($type === 'percent' || in_array($units, ['%', 'percent'], true)) {
            return ['value' => $reading, 'unit' => 'percent'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $fan
     * @return array{value: int|float, unit: 'rpm'|'percent'}|null
     */
    private static function parseLegacyFanReading(array $fan): ?array
    {
        $reading = Status::numberField($fan, 'Reading');
        $rawUnits = Status::stringField($fan, 'ReadingUnits') ?? Status::stringField($fan, 'Units');

        if ($reading !== null && $rawUnits !== null) {
            $u = strtolower($rawUnits);
            if ($u === 'rpm' || $u === 'rev/min' || $u === '{rev}/min') {
                return ['value' => $reading, 'unit' => 'rpm'];
            }
            if ($u === 'percent' || $u === '%') {
                return ['value' => $reading, 'unit' => 'percent'];
            }
        }

        $rpm = Status::numberField($fan, 'ReadingRPM');
        if ($rpm !== null) {
            return ['value' => $rpm, 'unit' => 'rpm'];
        }

        return HpeOem::fanReading($fan);
    }

    /**
     * @param  array<string, mixed>  $sensor
     * @return array<string, int|float|null>
     */
    private static function structuredThresholds(array $sensor, bool $celsius): array
    {
        $t = is_array($sensor['Thresholds'] ?? null) ? $sensor['Thresholds'] : [];
        $suffix = $celsius ? ' (°C)' : '';

        return [
            'Upper warning'.$suffix => Status::nestedNumber($t, 'UpperCaution', 'Reading'),
            'Upper critical'.$suffix => Status::nestedNumber($t, 'UpperCritical', 'Reading'),
            'Upper fatal'.$suffix => Status::nestedNumber($t, 'UpperFatal', 'Reading'),
            'Lower warning'.$suffix => Status::nestedNumber($t, 'LowerCaution', 'Reading'),
            'Lower critical'.$suffix => Status::nestedNumber($t, 'LowerCritical', 'Reading'),
            'Lower fatal'.$suffix => Status::nestedNumber($t, 'LowerFatal', 'Reading'),
        ];
    }

    private static function tempProblem(string $health): ?string
    {
        return match ($health) {
            'critical' => 'The temperature exceeded a critical threshold.',
            'warning' => 'The temperature is outside its normal range.',
            default => null,
        };
    }

    private static function fanProblem(string $health): ?string
    {
        return match ($health) {
            'critical' => 'The fan has failed or crossed a critical threshold.',
            'warning' => 'The fan speed is outside its normal range.',
            default => null,
        };
    }
}
