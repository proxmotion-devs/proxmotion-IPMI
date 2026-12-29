<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

use Proxmotion\Extension\AccessDenied;
use Proxmotion\Extension\CollectFailed;
use Proxmotion\Extension\Device;
use Proxmotion\Extension\DeviceUnreachable;

/**
 * IBM/Lenovo IMM2 (System x M4 and M5) has no Redfish. Its web interface answers
 * JSON to a signed-in session. IBM does not document it: the health of each group
 * of parts and the disks are known from published clients, the power, temperatures,
 * fans and power supplies from an x3650 M4. Nothing is guessed from another form.
 */
final class Imm2Reader
{
    private const string LOGIN_PAGE = '/designs/imm/index.php';

    private const string HEALTH = '/designs/imm/dataproviders/imm_status_hardware.php';

    private const string DISKS = '/designs/imm/dataproviders/raid_alldevices.php';

    private const string POWER = '/designs/imm/dataproviders/power-allocation.php';

    private const string TEMPERATURES = '/designs/imm/dataproviders/imm_props_environ_tmp.php';

    private const string FANS = '/designs/imm/dataproviders/imm_cooling.php';

    private const string SUPPLIES = '/designs/imm/dataproviders/imm_power_supplies.php';

    /** After this no further page is asked for, so that the slowest one and the sign-out still fit into the time of a reading. */
    private const int SECONDS = 60;

    /** The temperatures took an x3650 M4 a minute, every other page a few seconds. A panel older than 1.1.0 waits 20. */
    private const int TEMPERATURE_SECONDS = 90;

    /** The names IMM2 gives its groups of parts: kind and label. */
    private const array GROUPS = [
        'cooling devices' => ['fan', 'Cooling'],
        'power modules' => ['psu', 'Power modules'],
        'disks' => ['disk', 'Disks'],
        'processors' => ['cpu', 'Processors'],
        'memory' => ['memory', 'Memory'],
        'system' => ['system', 'System'],
        'adapters' => ['other', 'Adapters'],
    ];

    /** @var array<string, string> */
    private array $headers = ['Accept' => 'application/json', 'Referer' => '/designs/imm/index-console.php'];

    private bool $incomplete = false;

    private readonly int|float $started;

    public function __construct(private readonly Device $device)
    {
        $this->started = hrtime(true);
    }

    /** Asked before the password is sent: other controllers have a /data/login of their own with few sessions. */
    public function answers(): bool
    {
        try {
            $page = $this->device->get(self::LOGIN_PAGE);
        } catch (AccessDenied) {
            return false;
        }

        return $page->ok() && preg_match('~/designs/imm/|Integrated Management Module~i', $page->body) === 1;
    }

    public function read(CollectorContext $ctx): void
    {
        $this->signIn();
        try {
            $health = $this->items(self::HEALTH);
            $groups = $health[0]['hardware_health'] ?? null;
            if (! is_array($groups) || $groups === []) {
                throw new CollectFailed('This IMM2 did not report the health of its hardware. Its firmware may answer in another form.');
            }
            $ctx->observation->device(vendor: 'IBM');
            $ctx->addComponent('system', 'bmc', 'Management controller', 'ok', ['Controller' => 'IBM IMM2']);
            $this->groups($ctx, $groups);
            $this->power($ctx);
            $this->fans($ctx);
            $this->supplies($ctx);
            $this->disks($ctx);
            // The slowest page.
            $this->temperatures($ctx);
            if ($this->incomplete) {
                $ctx->addComponent('system', 'reading', 'Reading', 'unknown', [], 'Some parts did not answer or were beyond the limits of one reading. What is missing here may still exist.');
            }
        } finally {
            $this->signOut();
        }
    }

    private function signIn(): void
    {
        $answer = $this->device->post('/data/login',
            'user='.Device::secret('username', 'form').'&password='.Device::secret('password', 'form').'&SessionTimeout=120',
            ['Content-Type' => 'application/x-www-form-urlencoded', 'Referer' => self::LOGIN_PAGE]);
        $data = $answer->ok() ? json_decode($answer->body, true, 16) : null;
        if (! is_array($data)) {
            throw new CollectFailed('The sign-in page of the IMM2 gave an answer that could not be read.');
        }

        $result = (string) (is_scalar($data['authResult'] ?? null) ? $data['authResult'] : '');
        if ($result === '5') {
            throw new CollectFailed('The IMM2 has no free session. Sign out of its web interface or wait until old sessions end.');
        }
        if ($result !== '0') {
            throw new AccessDenied('The IMM2 refused the sign-in.');
        }

        if (preg_match('/(?:\A|[;,]\s*)(_appwebSessionId_=[^;,\s]+)/', $answer->headers['set-cookie'] ?? '', $m) !== 1) {
            throw new CollectFailed('The IMM2 accepted the sign-in but opened no session.');
        }
        $this->headers['Cookie'] = $m[1];

        // Newer firmware wants a token of the session in a header of its own.
        $name = $data['token2_name'] ?? null;
        $value = $data['token2_value'] ?? null;
        if (is_string($name) && is_string($value) && strtoupper($name) === 'ST2') {
            $this->headers['ST2'] = $value;
        }
    }

    /** An IMM2 has few sessions, so none is left open, whatever the reading ended with. */
    private function signOut(): void
    {
        try {
            $this->device->get('/data/logout', $this->headers);
        } catch (\RuntimeException) {
            // The session ends by itself after two minutes.
        }
    }

    /** @return list<array<string, mixed>> */
    private function items(string $path, int $seconds = 20): array
    {
        $response = $this->device->get($path, $this->headers, $seconds);
        $data = $response->ok() ? json_decode($response->body, true, 32) : null;
        $items = is_array($data) ? ($data['items'] ?? null) : null;

        return is_array($items) ? array_values(array_filter($items, is_array(...))) : [];
    }

    /**
     * A page whose absence does not spoil the reading.
     *
     * @return list<array<string, mixed>>
     */
    private function optional(string $path, ?string $list = null, int $seconds = 20): array
    {
        if (hrtime(true) - $this->started > self::SECONDS * 1_000_000_000) {
            $this->incomplete = true;

            return [];
        }
        try {
            $items = $this->items($path, $seconds);
        } catch (AccessDenied|CollectFailed|DeviceUnreachable) {
            $items = [];
        }
        if ($list !== null) {
            $items = $items[0][$list] ?? null;
        }
        if (! is_array($items) || $items === []) {
            $this->incomplete = true;

            return [];
        }

        return array_values(array_filter($items, is_array(...)));
    }

    private function power(CollectorContext $ctx): void
    {
        $power = $this->optional(self::POWER)[0] ?? [];
        // What the power supplies draw, their losses included; the DC figure leaves them out.
        foreach (['total_ac_power_in_use' => ['power.input_watts', 'Input power'], 'total_dc_power_in_use' => ['power.dc_output_watts', 'DC output power']] as $field => [$key, $label]) {
            $watts = Status::numberField($power, $field);
            if ($watts !== null && $watts > 0) {
                $ctx->addMetric($key, $label, $watts, 'watt');
            }
        }
    }

    private function temperatures(CollectorContext $ctx): void
    {
        foreach ($this->optional(self::TEMPERATURES, 'temps', self::TEMPERATURE_SECONDS) as $sensor) {
            $name = Status::stringField($sensor, 'temps.source');
            $value = self::celsius($sensor, 'temps.value');
            // A sensor of a part that is not installed is listed as Unavailable.
            if ($name === null || $value === null) {
                continue;
            }
            $label = Labels::temperature($name, null, $ctx->tempRoleCounts, $ctx->nextIndex('temperature'));
            $health = self::health(Status::stringField($sensor, 'temps.status'));
            $id = $ctx->addComponent('temperature', IdSlug::component('temp', $name), $label, $health, [
                'Sensor' => $name,
                'Upper warning (°C)' => self::celsius($sensor, 'temps.noncritical_upper_threshold'),
                'Upper critical (°C)' => self::celsius($sensor, 'temps.critical_upper_threshold'),
                'Upper fatal (°C)' => self::celsius($sensor, 'temps.fatal_upper_threshold'),
                'Lower warning (°C)' => self::celsius($sensor, 'temps.noncritical_lower_threshold'),
                'Lower critical (°C)' => self::celsius($sensor, 'temps.critical_lower_threshold'),
                'Lower fatal (°C)' => self::celsius($sensor, 'temps.fatal_lower_threshold'),
            ], match ($health) {
                'critical' => 'The temperature exceeded a critical threshold.',
                'warning' => 'The temperature is outside its normal range.',
                default => null,
            });
            if ($id !== null) {
                $ctx->addMetric(IdSlug::metric($id, 'celsius'), $label, $value, 'celsius', $id);
            }
        }
    }

    private function fans(CollectorContext $ctx): void
    {
        foreach ($this->optional(self::FANS, 'cooling') as $fan) {
            $name = Status::stringField($fan, 'cooling.fan');
            if ($name === null) {
                continue;
            }
            $label = Labels::numbered('Fan', $ctx->nextIndex('fan'), 64);
            $health = self::health(Status::stringField($fan, 'cooling.status'));
            $id = $ctx->addComponent('fan', IdSlug::component('fan', $name), $label, $health, ['Sensor' => $name], match ($health) {
                'critical' => 'The fan has failed or crossed a critical threshold.',
                'warning' => 'The fan speed is outside its normal range.',
                default => null,
            });
            $rpm = Status::numberField($fan, 'cooling.speed_rpm');
            if ($id !== null && $rpm !== null && $rpm >= 0) {
                $ctx->addMetric(IdSlug::metric($id, 'rpm'), $label, $rpm, 'rpm', $id);
            }
        }
    }

    private function supplies(CollectorContext $ctx): void
    {
        foreach ($this->optional(self::SUPPLIES, 'power') as $supply) {
            $number = Status::numberField($supply, 'power.name');
            $watts = Status::numberField($supply, 'power.rated_power');
            // The list starts with an entry 0 that is no power supply: nothing is known about it.
            if ($number === null || ($number === 0 && ($watts ?? 0) <= 0)) {
                continue;
            }
            $health = self::health(Status::stringField($supply, 'power.status'));
            $ctx->addComponent('psu', IdSlug::component('psu', (string) $number), Labels::numbered('Power supply', (int) $number, 8), $health, [
                'Manufacturer' => self::known($supply, 'power.manuf_id'),
                'Part number' => self::known($supply, 'power.part_number'),
                'Serial number' => self::known($supply, 'power.serial_number'),
                'Capacity (W)' => $watts !== null && $watts > 0 ? $watts : null,
            ], match ($health) {
                'critical' => 'The power supply has failed or has no input power.',
                'warning' => 'The power supply reported a warning or lost input power.',
                default => null,
            });
        }
    }

    /**
     * The page gives Fahrenheit as text, and N/A or Unavailable where there is nothing.
     *
     * @param  array<string, mixed>  $sensor
     */
    private static function celsius(array $sensor, string $key): int|float|null
    {
        $value = $sensor[$key] ?? null;

        return is_numeric($value) ? Status::cleanNumber(round(((float) $value - 32.0) * 5.0 / 9.0, 1)) : null;
    }

    /** @param array<string, mixed> $data */
    private static function known(array $data, string $key): ?string
    {
        $value = Status::stringField($data, $key);

        return $value === null || strtolower($value) === 'unknown' ? null : $value;
    }

    /** @return 'ok'|'warning'|'critical'|'unknown' */
    private static function health(?string $status): string
    {
        return match (strtolower((string) $status)) {
            'normal' => 'ok',
            'warning' => 'warning',
            'critical' => 'critical',
            default => 'unknown',
        };
    }

    /** @param array<mixed> $groups */
    private function groups(CollectorContext $ctx, array $groups): void
    {
        foreach ($groups as $group) {
            $name = is_array($group) ? Status::stringField($group, 'type') : null;
            if ($name === null) {
                continue;
            }
            [$kind, $label] = self::GROUPS[strtolower($name)] ?? ['other', 'Other hardware'];
            $status = Status::stringField($group, 'status');
            $health = self::health($status);
            $ctx->addComponent($kind, IdSlug::component('imm2', $name), $label, $health, ['Name' => $name, 'Status' => $status], match ($health) {
                'critical' => 'The controller reported a critical fault in this group of parts.',
                'warning' => 'The controller reported a warning in this group of parts.',
                default => null,
            });
        }
    }

    /** Which disks are there; their health is only known for all of them together. */
    private function disks(CollectorContext $ctx): void
    {
        if (hrtime(true) - $this->started > self::SECONDS * 1_000_000_000) {
            $this->incomplete = true;

            return;
        }
        try {
            $adapters = $this->items(self::DISKS);
        } catch (AccessDenied|CollectFailed|DeviceUnreachable) {
            $this->incomplete = true;

            return;
        }

        foreach ($adapters as $position => $adapter) {
            foreach (is_array($adapter['children'] ?? null) ? $adapter['children'] : [] as $disk) {
                if (! is_array($disk)) {
                    continue;
                }
                $slot = $disk['storage.slotNo'] ?? null;
                $model = Status::stringField($disk, 'storage.vpd.productName');
                if ((! is_int($slot) && ! is_string($slot)) || $model === null) {
                    continue;
                }
                $firmware = $disk['storage.firmwares'][0] ?? null;
                $ctx->addComponent('disk', IdSlug::component('disk', (string) $position, (string) $slot), Labels::numbered('Drive', $ctx->nextIndex('disk'), 64), 'unknown', [
                    'Slot' => $slot,
                    'Model' => $model,
                    'Firmware' => is_array($firmware) ? Status::stringField($firmware, 'versionStr') : null,
                    'Controller' => Status::stringField($adapter, 'storage.vpd.productName'),
                ]);
            }
        }
    }
}
