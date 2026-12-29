<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

use Proxmotion\Extension\AccessDenied;
use Proxmotion\Extension\CollectFailed;
use Proxmotion\Extension\Device;

/**
 * IBM/Lenovo IMM2 (System x M4 and M5) has no Redfish. Its web interface answers
 * JSON to a signed-in session; IBM does not document it, so only the two answers
 * known from published clients are read: the health of each group of parts and
 * the disks. Nothing is measured there, and nothing is guessed from it.
 */
final class Imm2Reader
{
    private const string LOGIN_PAGE = '/designs/imm/index.php';

    private const string HEALTH = '/designs/imm/dataproviders/imm_status_hardware.php';

    private const string DISKS = '/designs/imm/dataproviders/raid_alldevices.php';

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

    public function __construct(private readonly Device $device) {}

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
            $this->disks($ctx);
        } finally {
            $this->signOut();
        }
    }

    private function signIn(): void
    {
        $answer = $this->device->post('/data/login',
            'user='.Device::secret('username', 'form').'&password='.Device::secret('password', 'form').'&SessionTimeout=60',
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
            // The session ends by itself after a minute.
        }
    }

    /** @return list<array<string, mixed>> */
    private function items(string $path): array
    {
        $response = $this->device->get($path, $this->headers);
        $data = $response->ok() ? json_decode($response->body, true, 32) : null;
        $items = is_array($data) ? ($data['items'] ?? null) : null;

        return is_array($items) ? array_values(array_filter($items, is_array(...))) : [];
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
            $health = match (strtolower((string) $status)) {
                'normal' => 'ok',
                'warning' => 'warning',
                'critical' => 'critical',
                default => 'unknown',
            };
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
        try {
            $adapters = $this->items(self::DISKS);
        } catch (AccessDenied|CollectFailed) {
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
