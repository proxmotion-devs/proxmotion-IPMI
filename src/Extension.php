<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

use Proxmotion\Extension\AccessDenied;
use Proxmotion\Extension\CollectFailed;
use Proxmotion\Extension\Device;
use Proxmotion\Extension\DeviceExtension;
use Proxmotion\Extension\Observation;

final class Extension implements DeviceExtension
{
    public function collect(Device $device): Observation
    {
        $client = new RedfishClient($device);
        try {
            $root = $client->fetchServiceRoot();
        } catch (NoRedfish|AccessDenied $e) {
            $imm2 = new Imm2Reader($device);
            if (! $imm2->answers()) {
                throw $e instanceof AccessDenied ? $e : new CollectFailed('This controller does not offer Redfish and is not supported.');
            }
            $ctx = new CollectorContext;
            $imm2->read($ctx);

            return $ctx->observation;
        }

        $ctx = new CollectorContext(is_string($device->state['main_chassis'] ?? null) ? $device->state['main_chassis'] : null);
        RedfishReader::read($client, $ctx, $root, $device);

        if ($client->succeededSubrequests() === 0) {
            if ($client->forbiddenSubrequests() > 0) {
                throw new AccessDenied('The device answered with HTTP 403.');
            }
            throw new CollectFailed('None of the Redfish resources could be read from this controller.');
        }

        $previousReadings = is_int($device->state['readings'] ?? null) ? $device->state['readings'] : 0;

        return $ctx->observation->remember([
            'readings' => $previousReadings + 1,
            ...($ctx->log === null ? [] : ['log' => $ctx->log]),
            ...($ctx->mainChassis === null ? [] : ['main_chassis' => $ctx->mainChassis]),
        ]);
    }
}
