<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

use Proxmotion\Extension\AccessDenied;
use Proxmotion\Extension\CollectFailed;
use Proxmotion\Extension\Device;
use Proxmotion\Extension\DeviceUnreachable;

final class RedfishClient
{
    private const int MAX_REQUESTS = 115;

    /** Below timeout_seconds of the manifest, so that a slow controller still gives a reading. */
    private const int MAX_SECONDS = 250;

    /** An iDRAC 8 signs in again for every page, which takes it from one second to half a minute. */
    private const int PAGE_SECONDS = 45;

    /** When the last answer must have come, still below timeout_seconds of the manifest. */
    private const int LAST_ANSWER = 285;

    private readonly int $startedAt;

    private bool $incomplete = false;

    private int $requests = 0;

    private int $succeededSubrequests = 0;

    private int $forbiddenSubrequests = 0;

    /** @var array<string, array<string, mixed>|null> */
    private array $cache = [];

    private ?string $expandSuffix = null;

    public function __construct(private readonly Device $device)
    {
        $this->startedAt = hrtime(true);
    }

    /** @return array<string, mixed> */
    public function fetchServiceRoot(): array
    {
        $this->requests++;
        $response = $this->device->get('/redfish/v1', ['Accept' => 'application/json'], self::PAGE_SECONDS);
        // HPE iLO sends every path without a slash at the end to the one with it.
        if ($response->status >= 300 && $response->status < 400 && self::normalizeLink($response->headers['location'] ?? null) === '/redfish/v1/') {
            $this->requests++;
            $response = $this->device->get('/redfish/v1/', ['Accept' => 'application/json'], self::PAGE_SECONDS);
        }

        if ($response->status === 404
            || ($response->status >= 300 && $response->status < 400)
            || in_array($response->status, [400, 405, 406, 410, 501], true)) {
            throw new NoRedfish;
        }

        if (! $response->ok()) {
            throw new CollectFailed('The Redfish service root returned an unexpected HTTP status.');
        }

        $data = json_decode($response->body, true, 64);
        if (! is_array($data) || ! self::looksLikeRedfishRoot($data)) {
            throw new NoRedfish;
        }

        if (self::normalizeLink($data['Systems'] ?? null) === null
            && self::normalizeLink($data['Chassis'] ?? null) === null
            && self::normalizeLink($data['Managers'] ?? null) === null) {
            throw new CollectFailed('The controller returned a Redfish service root without Systems, Chassis or Managers.');
        }

        $this->expandSuffix = self::detectExpandSuffix($data);
        $this->cache['/redfish/v1'] = $data;

        return $data;
    }

    /** @return array<string, mixed>|null */
    public function get(mixed $link): ?array
    {
        $path = self::normalizeLink($link);
        if ($path === null) {
            return null;
        }

        $canon = self::canonicalKey($path);
        if (array_key_exists($canon, $this->cache)) {
            return $this->cache[$canon];
        }

        $data = $this->rawFetch($path);
        $this->cache[$canon] = $data;

        return $data;
    }

    /** @return list<array<string, mixed>> */
    public function members(mixed $collectionLink, bool $allowExpand = true): array
    {
        $path = self::normalizeLink($collectionLink);
        if ($path === null) {
            return [];
        }

        $canon = self::canonicalKey($path);
        $collection = null;
        if (array_key_exists($canon, $this->cache)) {
            $collection = $this->cache[$canon];
        } elseif ($allowExpand && $this->expandSuffix !== null && $this->requests < self::MAX_REQUESTS) {
            // Asked again without $expand below, so a refusal here leaves nothing out.
            $before = $this->incomplete;
            $collection = $this->rawFetch($path.$this->expandSuffix);
            $this->incomplete = $before;
            if ($collection !== null) {
                $this->cache[$canon] = $collection;
            }
        }

        if ($collection === null && ! array_key_exists($canon, $this->cache)) {
            $collection = $this->get($path);
        }

        if (! is_array($collection)) {
            return [];
        }

        $resolved = [];
        $pages = 0;
        while (is_array($collection) && $pages < 4) {
            $pages++;
            $members = $collection['Members'] ?? null;
            if (is_array($members)) {
                foreach ($members as $member) {
                    if (! is_array($member)) {
                        continue;
                    }
                    if (self::isExpandedResource($member)) {
                        $memberPath = self::normalizeLink($member);
                        if ($memberPath !== null) {
                            $this->cache[self::canonicalKey($memberPath)] = $member;
                        }
                        $resolved[] = $member;
                    } else {
                        $item = $this->get($member);
                        if (is_array($item)) {
                            $resolved[] = $item;
                        }
                    }
                }
            }

            $collection = $this->next($collection['Members@odata.nextLink'] ?? null);
        }

        return $resolved;
    }

    /**
     * The members of a collection from this one on.
     *
     * @return array<string, mixed>|null
     */
    public function page(string $path, int $skip): ?array
    {
        $target = $path.'?$skip='.$skip;
        if (! array_key_exists($target, $this->cache)) {
            $this->cache[$target] = $this->rawFetch($target);
        }

        return $this->cache[$target];
    }

    /** @return array<string, mixed>|null */
    private function next(mixed $link): ?array
    {
        $path = self::normalizeLink($link);
        if ($path === null) {
            return null;
        }
        $uri = is_array($link) ? $link['@odata.id'] : $link;
        if (preg_match('/[?&](?:\\$|%24)skip=(\d{1,6})(?:&|\z)/i', trim($uri), $match) === 1) {
            return $this->page($path, (int) $match[1]);
        }
        if (str_contains($uri, '?')) {
            $this->incomplete = true; // Pages of a kind the panel does not let this extension ask for.

            return null;
        }

        return $this->get($path);
    }

    /**
     * Resolves an inline array of link stubs or expanded objects (such as Storage.Drives).
     *
     * @return list<array<string, mixed>>
     */
    public function resolveList(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }

        $resolved = [];
        foreach ($items as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            if (self::isExpandedResource($entry)) {
                $path = self::normalizeLink($entry);
                if ($path !== null) {
                    $this->cache[self::canonicalKey($path)] = $entry;
                }
                $resolved[] = $entry;
            } else {
                $fetched = $this->get($entry);
                if (is_array($fetched)) {
                    $resolved[] = $fetched;
                }
            }
        }

        return $resolved;
    }

    public function succeededSubrequests(): int
    {
        return $this->succeededSubrequests;
    }

    public function forbiddenSubrequests(): int
    {
        return $this->forbiddenSubrequests;
    }

    /** Whether a part was left out by a limit of this extension or because the controller did not answer. */
    public function incomplete(): bool
    {
        return $this->incomplete;
    }

    /**
     * Reads something whose absence leaves no part of the hardware out.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    public function optional(callable $read): mixed
    {
        $before = $this->incomplete;
        $result = $read();
        $this->incomplete = $before;

        return $result;
    }

    public function requestCount(): int
    {
        return $this->requests;
    }

    public static function normalizeLink(mixed $link): ?string
    {
        $uri = null;
        if (is_string($link)) {
            $uri = $link;
        } elseif (is_array($link) && is_string($link['@odata.id'] ?? null)) {
            $uri = $link['@odata.id'];
        }

        if ($uri === null) {
            return null;
        }

        $uri = trim($uri);
        if (str_starts_with($uri, 'http://') || str_starts_with($uri, 'https://')) {
            $parsed = parse_url($uri, PHP_URL_PATH);
            $uri = is_string($parsed) ? $parsed : '';
        }

        $path = explode('?', explode('#', $uri, 2)[0], 2)[0];
        if ($path !== '/redfish/v1' && ! str_starts_with($path, '/redfish/v1/')) {
            return null;
        }

        if (strlen($path) > 1800
            || preg_match('/[^\x21-\x7E]|[\\\\#]/', $path) === 1
            || preg_match('/%(2e|2f|5c|0|1|7f)/i', $path) === 1
            || preg_match('~(\A|/)\.\.?(/|;|\z)~', $path) === 1) {
            return null;
        }

        return $path;
    }

    public static function canonicalKey(string $path): string
    {
        return $path === '/redfish/v1' ? $path : rtrim($path, '/');
    }

    /** @return array<string, mixed>|null */
    private function rawFetch(string $target): ?array
    {
        if ($this->requests >= self::MAX_REQUESTS || hrtime(true) - $this->startedAt > self::MAX_SECONDS * 1_000_000_000) {
            $this->incomplete = true;

            return null;
        }

        $this->requests++;
        try {
            $response = $this->device->get($target, ['Accept' => 'application/json'], $this->patience());
        } catch (AccessDenied $e) {
            if (str_contains($e->getMessage(), '401')) {
                throw $e;
            }
            $this->forbiddenSubrequests++;

            return null;
        } catch (DeviceUnreachable $e) {
            // One page that came too late does not throw away what the others gave.
            if ($this->succeededSubrequests === 0) {
                throw $e;
            }
            $this->incomplete = true;

            return null;
        } catch (CollectFailed) {
            $this->incomplete = true;

            return null;
        }

        if ($response->status >= 500) {
            $this->incomplete = true;
        }

        if (! $response->ok()) {
            return null;
        }

        $data = json_decode($response->body, true, 64);
        if (! is_array($data)) {
            return null;
        }

        $this->succeededSubrequests++;

        return $data;
    }

    private function patience(): int
    {
        $left = self::LAST_ANSWER - intdiv(hrtime(true) - $this->startedAt, 1_000_000_000);

        return max(1, min(self::PAGE_SECONDS, $left));
    }

    /** @param array<string, mixed> $data */
    private static function looksLikeRedfishRoot(array $data): bool
    {
        return isset($data['RedfishVersion'])
            || isset($data['@odata.id'])
            || isset($data['Systems'])
            || isset($data['Chassis'])
            || isset($data['Managers']);
    }

    /** @param array<string, mixed> $root */
    private static function detectExpandSuffix(array $root): ?string
    {
        $expand = $root['ProtocolFeaturesSupported']['ExpandQuery'] ?? null;
        if (! is_array($expand)) {
            return null;
        }

        $levels = ($expand['Levels'] ?? false) === true && ((int) ($expand['MaxLevels'] ?? 1)) >= 1;
        if (($expand['NoLinks'] ?? false) === true) {
            return $levels ? '?$expand=.($levels=1)' : '?$expand=.';
        }

        if (($expand['ExpandAll'] ?? false) === true) {
            return $levels ? '?$expand=*($levels=1)' : '?$expand=*';
        }

        return null;
    }

    /** @param array<string, mixed> $resource */
    public static function isExpandedResource(array $resource): bool
    {
        foreach (array_keys($resource) as $key) {
            if (! in_array((string) $key, ['@odata.id', '@odata.type', '@odata.etag', '@odata.context'], true)) {
                return true;
            }
        }

        return false;
    }
}
