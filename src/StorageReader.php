<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

final class StorageReader
{
    /** @param array<string, mixed> $system */
    public static function readSystemStorage(RedfishClient $client, CollectorContext $ctx, array $system, string $systemScope): void
    {
        $foundStandard = false;
        if (isset($system['Storage'])) {
            foreach ($client->members($system['Storage']) as $storage) {
                if (Status::isAbsent($storage)) {
                    continue;
                }
                $foundStandard = true;
                self::readStorageResource($client, $ctx, $storage, $systemScope);
            }
        }

        if ($foundStandard) {
            return;
        }

        if (HpeOem::readSmartStorage($client, $ctx, $system, $systemScope)) {
            return;
        }

        if (isset($system['SimpleStorage'])) {
            self::readSimpleStorage($client, $ctx, $system['SimpleStorage'], $systemScope);
        }
    }

    /** @param array<string, mixed> $chassis */
    public static function readChassisDrives(RedfishClient $client, CollectorContext $ctx, array $chassis, string $chassisScope): void
    {
        if (isset($chassis['Drives'])) {
            $drivesLink = $chassis['Drives'];
            $drives = is_array($drivesLink) && isset($drivesLink['@odata.id'])
                ? $client->members($drivesLink)
                : $client->resolveList($drivesLink);

            foreach ($drives as $drive) {
                self::emitDrive($ctx, $drive, $chassisScope);
            }
        }

        if (is_array($chassis['Links']['Drives'] ?? null)) {
            foreach ($client->resolveList($chassis['Links']['Drives']) as $drive) {
                self::emitDrive($ctx, $drive, $chassisScope);
            }
        }
    }

    /** @param array<string, mixed> $storage */
    private static function readStorageResource(RedfishClient $client, CollectorContext $ctx, array $storage, string $systemScope): void
    {
        $storageOdata = is_string($storage['@odata.id'] ?? null) ? $storage['@odata.id'] : null;
        $storageId = Status::stringField($storage, 'Id') ?? IdSlug::tailOfUri($storageOdata);

        $controllers = [];
        if (is_array($storage['StorageControllers'] ?? null) && $storage['StorageControllers'] !== []) {
            foreach ($storage['StorageControllers'] as $item) {
                if (is_array($item)) {
                    $controllers[] = $item;
                }
            }
        } elseif (isset($storage['Controllers'])) {
            $controllers = $client->members($storage['Controllers']);
        }

        if ($controllers !== []) {
            foreach ($controllers as $i => $ctrl) {
                if (Status::isAbsent($ctrl)) {
                    continue;
                }
                $serial = Status::stringField($ctrl, 'SerialNumber');
                $ctrlOdata = is_string($ctrl['@odata.id'] ?? null) ? $ctrl['@odata.id'] : null;
                if (($ctrlOdata !== null || $serial !== null) && ! $ctx->markSeen('raid', $ctrlOdata, $serial)) {
                    continue;
                }

                $ctrlId = Status::stringField($ctrl, 'MemberId') ?? Status::stringField($ctrl, 'Id') ?? (string) $i;
                $index = $ctx->nextIndex('raid');
                $label = Labels::numbered('Storage controller', $index, 16);
                $health = Status::health($ctrl, true);

                $ctx->addComponent('raid', IdSlug::component('raid', $systemScope, $storageId, $ctrlId), $label, $health, [
                    'Name' => Status::stringField($ctrl, 'Name') ?? Status::stringField($storage, 'Name'),
                    'Manufacturer' => Status::stringField($ctrl, 'Manufacturer'),
                    'Model' => Status::stringField($ctrl, 'Model'),
                    'Serial number' => $serial,
                    'Part number' => Status::stringField($ctrl, 'PartNumber'),
                    'Firmware' => Status::stringField($ctrl, 'FirmwareVersion'),
                    'Speed (Gbit/s)' => Status::numberField($ctrl, 'SpeedGbps'),
                ], match ($health) {
                    'critical' => 'The storage controller reported a critical fault.',
                    'warning' => 'The storage controller reported a warning.',
                    default => null,
                });
            }
        } elseif ($ctx->markSeen('raid', $storageOdata)) {
            $index = $ctx->nextIndex('raid');
            $label = Labels::numbered('Storage controller', $index, 16);
            $health = Status::health($storage, true);
            $ctx->addComponent('raid', IdSlug::component('raid', $systemScope, $storageId), $label, $health, [
                'Name' => Status::stringField($storage, 'Name'),
            ], match ($health) {
                'critical' => 'The storage controller reported a critical fault.',
                'warning' => 'The storage controller reported a warning.',
                default => null,
            });
        }

        if (isset($storage['Volumes'])) {
            foreach ($client->members($storage['Volumes']) as $volume) {
                self::emitVolume($ctx, $volume, $storageId);
            }
        }

        if (isset($storage['Drives'])) {
            foreach ($client->resolveList($storage['Drives']) as $drive) {
                self::emitDrive($ctx, $drive, $storageId);
            }
        }
    }

    /** @param array<string, mixed> $volume */
    private static function emitVolume(CollectorContext $ctx, array $volume, string $storageScope): void
    {
        if (Status::isAbsent($volume)) {
            return;
        }

        $odata = is_string($volume['@odata.id'] ?? null) ? $volume['@odata.id'] : null;
        if ($odata !== null && ! $ctx->markSeen('volume', $odata)) {
            return;
        }

        $rawId = Status::stringField($volume, 'Id') ?? IdSlug::tailOfUri($odata);
        $index = $ctx->nextIndex('volume');
        $label = Labels::numbered('Volume', $index, 32);
        $health = Status::health($volume, true);
        $bytes = Status::numberField($volume, 'CapacityBytes');
        $raidLevel = Status::stringField($volume, 'RAIDType')
            ?? DellOem::volumeRaidLevel($volume)
            ?? Status::stringField($volume, 'VolumeType');

        $ctx->addComponent('volume', IdSlug::component('volume', $storageScope, $rawId), $label, $health, [
            'Name' => Status::stringField($volume, 'Name'),
            'RAID level' => $raidLevel,
            'Capacity (GiB)' => $bytes !== null && $bytes > 0 ? Status::cleanNumber(round(((float) $bytes) / 1073741824.0, 1)) : null,
        ], match ($health) {
            'critical' => 'The logical volume has failed.',
            'warning' => 'The logical volume is degraded or rebuilding.',
            default => null,
        });
    }

    /** @param array<string, mixed> $drive */
    private static function emitDrive(CollectorContext $ctx, array $drive, string $scope): void
    {
        if (Status::isAbsent($drive)) {
            return;
        }

        $serial = Status::stringField($drive, 'SerialNumber');
        $odata = is_string($drive['@odata.id'] ?? null) ? $drive['@odata.id'] : null;
        if (! $ctx->markSeen('disk', $odata, $serial)) {
            return;
        }

        $rawId = Status::stringField($drive, 'Id') ?? IdSlug::tailOfUri($odata);
        $index = $ctx->nextIndex('disk');
        $label = Labels::numbered('Drive', $index, 64);
        $health = Status::health($drive);
        $failurePredicted = is_bool($drive['FailurePredicted'] ?? null) ? $drive['FailurePredicted'] : null;
        if ($failurePredicted === true && $health === 'ok') {
            $health = 'warning';
        }

        $bytes = Status::numberField($drive, 'CapacityBytes');
        $lifeLeft = Status::numberField($drive, 'PredictedMediaLifeLeftPercent');
        if ($lifeLeft !== null && ($lifeLeft < 0 || $lifeLeft > 100)) {
            $lifeLeft = null;
        }
        if ($lifeLeft === null) {
            $lifeLeft = DellOem::driveLifeLeftPercent($drive);
        }

        $problem = match (true) {
            $health === 'critical' => 'The drive has failed.',
            $failurePredicted === true => 'The drive predicts an upcoming media or hardware failure.',
            $health === 'warning' => 'The drive reported a warning.',
            default => null,
        };

        $compId = $ctx->addComponent('disk', IdSlug::component('disk', $scope, $rawId), $label, $health, [
            'Name' => Status::stringField($drive, 'Name'),
            'Manufacturer' => Status::stringField($drive, 'Manufacturer'),
            'Model' => Status::stringField($drive, 'Model'),
            'Serial number' => $serial,
            'Part number' => Status::stringField($drive, 'PartNumber'),
            'Firmware' => Status::stringField($drive, 'Revision'),
            'Protocol' => Status::stringField($drive, 'Protocol'),
            'Media type' => Status::stringField($drive, 'MediaType'),
            'Capacity (GiB)' => $bytes !== null && $bytes > 0 ? Status::cleanNumber(round(((float) $bytes) / 1073741824.0, 1)) : null,
            'Negotiated speed (Gbit/s)' => Status::numberField($drive, 'NegotiatedSpeedGbs'),
            'Rotation speed (RPM)' => Status::numberField($drive, 'RotationSpeedRPM'),
            'Predicted life left (%)' => $lifeLeft,
            'Failure predicted' => $failurePredicted,
        ], $problem);

        if ($compId !== null && $lifeLeft !== null) {
            $lifeLabel = ($index >= 1 && $index <= 64) ? "Drive {$index} life left" : 'Drive life left';
            $ctx->addMetric(IdSlug::metric($compId, 'life_left'), $lifeLabel, $lifeLeft, 'percent', $compId);
        }
    }

    private static function readSimpleStorage(RedfishClient $client, CollectorContext $ctx, mixed $simpleLink, string $systemScope): void
    {
        foreach ($client->members($simpleLink) as $simple) {
            if (Status::isAbsent($simple)) {
                continue;
            }

            $odata = is_string($simple['@odata.id'] ?? null) ? $simple['@odata.id'] : null;
            if (! $ctx->markSeen('raid', $odata)) {
                continue;
            }

            $ctrlRawId = Status::stringField($simple, 'Id') ?? IdSlug::tailOfUri($odata);
            $ctrlIndex = $ctx->nextIndex('raid');
            $ctrlLabel = Labels::numbered('Storage controller', $ctrlIndex, 16);
            $ctrlHealth = Status::health($simple, true);

            $ctx->addComponent('raid', IdSlug::component('raid', $systemScope, $ctrlRawId), $ctrlLabel, $ctrlHealth, [
                'Name' => Status::stringField($simple, 'Name'),
            ], match ($ctrlHealth) {
                'critical' => 'The storage controller reported a critical fault.',
                'warning' => 'The storage controller reported a warning.',
                default => null,
            });

            if (! is_array($simple['Devices'] ?? null)) {
                continue;
            }

            foreach ($simple['Devices'] as $i => $dev) {
                if (! is_array($dev) || Status::isAbsent($dev)) {
                    continue;
                }
                $devName = Status::stringField($dev, 'Name') ?? (string) $i;
                $bytes = Status::numberField($dev, 'CapacityBytes');
                $model = Status::stringField($dev, 'Model');
                if ($bytes === null && $model === null && Status::stringField($dev, 'Manufacturer') === null) {
                    continue;
                }

                $diskIndex = $ctx->nextIndex('disk');
                $diskLabel = Labels::numbered('Drive', $diskIndex, 64);
                $diskHealth = Status::health($dev);

                $ctx->addComponent('disk', IdSlug::component('disk', $ctrlRawId, $devName), $diskLabel, $diskHealth, [
                    'Name' => Status::stringField($dev, 'Name'),
                    'Manufacturer' => Status::stringField($dev, 'Manufacturer'),
                    'Model' => $model,
                    'Capacity (GiB)' => $bytes !== null && $bytes > 0 ? Status::cleanNumber(round(((float) $bytes) / 1073741824.0, 1)) : null,
                ], match ($diskHealth) {
                    'critical' => 'The drive has failed.',
                    'warning' => 'The drive reported a warning.',
                    default => null,
                });
            }
        }
    }
}
