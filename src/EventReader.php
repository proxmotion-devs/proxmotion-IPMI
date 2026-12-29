<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

use Proxmotion\Extension\Device;

/**
 * The newest entries of the controller's hardware log (SEL, IML). Logs of sign-ins
 * and of every small change are left alone: they are long and say nothing of the hardware.
 */
final class EventReader
{
    /** Some controllers take seconds to list their log, and it seldom changes. */
    private const int EVERY_SECONDS = 900;

    private const int KEEP = 30;

    /** Entries fetched one by one from a controller that lists only links. */
    private const int SINGLE = 10;

    /** From the best to the worst. */
    private const array HARDWARE_LOGS = ['sel', 'iml', 'platformlog', 'activelog', 'eventlog', 'log1'];

    /**
     * @param  list<array<string, mixed>>  $systems
     * @param  list<array<string, mixed>>  $managers
     */
    public static function read(RedfishClient $client, CollectorContext $ctx, Device $device, array $systems, array $managers): void
    {
        if (! is_callable([$ctx->observation, 'event'])) {
            return; // A panel older than 1.1.0-beta.22.
        }
        $kept = is_array($device->state['log'] ?? null) ? $device->state['log'] : [];
        $entries = is_array($kept['entries'] ?? null) ? $kept['entries'] : null;
        $at = is_int($kept['at'] ?? null) ? $kept['at'] : 0;
        if (abs($device->now - $at) >= self::EVERY_SECONDS) {
            $found = $client->optional(static fn (): array|false|null => self::entries($client, [...$systems, ...$managers]));
            // Null: the log did not answer. What was read before stays and the next reading asks again.
            if ($found !== null) {
                $entries = $found === false ? null : $found;
                $at = $device->now;
            }
        }
        $ctx->log = ['at' => $at, 'entries' => $entries];
        if ($entries === null) {
            return;
        }
        $ctx->observation->eventLog();
        foreach ($entries as [$time, $severity, $message]) {
            $ctx->observation->event($severity, $message, $time);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $owners
     * @return list<array{int|null, 'info'|'warning'|'critical', string}>|false|null false: the controller has no such log
     */
    private static function entries(RedfishClient $client, array $owners): array|false|null
    {
        $best = null;
        $rank = count(self::HARDWARE_LOGS);
        foreach ($owners as $owner) {
            if (! isset($owner['LogServices'])) {
                continue;
            }
            $services = $client->get($owner['LogServices']);
            if ($services === null) {
                return null;
            }
            foreach (is_array($services['Members'] ?? null) ? $services['Members'] : [] as $service) {
                $link = RedfishClient::normalizeLink($service);
                $place = $link === null ? false : array_search(strtolower(IdSlug::tailOfUri($link)), self::HARDWARE_LOGS, true);
                if ($place !== false && $place < $rank) {
                    [$best, $rank] = [$link, $place];
                }
            }
        }
        if ($best === null) {
            return false;
        }
        $service = $client->get($best);
        $list = RedfishClient::normalizeLink($service['Entries'] ?? null);
        $page = $list === null ? null : $client->get($list);
        if ($page === null) {
            return null;
        }

        [$found, $oldestFirst] = self::page($client, $page);
        $total = is_int($page['Members@odata.count'] ?? null) ? $page['Members@odata.count'] : 0;
        $shown = is_array($page['Members'] ?? null) ? count($page['Members']) : 0;
        if ($oldestFirst && $total > $shown && isset($page['Members@odata.nextLink'])) {
            // The first page holds the oldest entries.
            $last = $client->page($list, max(1, $total - self::KEEP));
            if ($last === null) {
                return null;
            }
            if (($last['Members'][0] ?? null) === $page['Members'][0]) {
                return false; // It ignores where to begin, and its oldest entries are of no use.
            }
            [$found] = self::page($client, $last, true);
        }

        return array_slice($found, 0, self::KEEP);
    }

    /**
     * @param  array<string, mixed>  $page
     * @return array{list<array{int|null, 'info'|'warning'|'critical', string}>, bool} the newest first, and whether the page had them last
     */
    private static function page(RedfishClient $client, array $page, bool $oldestFirst = false): array
    {
        $members = array_values(array_filter(is_array($page['Members'] ?? null) ? $page['Members'] : [], 'is_array'));
        if ($members === []) {
            return [[], $oldestFirst];
        }
        $end = count($members) - 1;
        $oldestFirst = $oldestFirst || self::isOldestFirst($client->resolveList([$members[0]])[0] ?? [], $client->resolveList([$members[$end]])[0] ?? []);
        $members = $oldestFirst ? array_reverse($members) : $members;
        $links = array_filter($members, static fn (array $member): bool => ! RedfishClient::isExpandedResource($member));

        $found = [];
        foreach ($client->resolveList(array_slice($members, 0, $links === [] ? self::KEEP : self::SINGLE)) as $entry) {
            $message = Status::stringField($entry, 'Message')
                ?? trim(Status::stringField($entry, 'SensorType').' '.Status::stringField($entry, 'EntryCode'));
            if ($message === '') {
                continue;
            }
            $severity = strtolower(Status::stringField($entry, 'Severity') ?? Status::stringField($entry, 'MessageSeverity') ?? '');
            $time = strtotime(Status::stringField($entry, 'Created') ?? '');
            $found[] = [
                $time === false || $time <= 0 ? null : $time,
                in_array($severity, ['warning', 'critical'], true) ? $severity : 'info',
                preg_match('/\A.{0,300}/us', $message, $match) === 1 ? $match[0] : $message,
            ];
        }

        return [$found, $oldestFirst];
    }

    /**
     * @param  array<string, mixed>  $first
     * @param  array<string, mixed>  $last
     */
    private static function isOldestFirst(array $first, array $last): bool
    {
        $before = strtotime(Status::stringField($first, 'Created') ?? '');
        $after = strtotime(Status::stringField($last, 'Created') ?? '');
        if ($before !== false && $after !== false && $before !== $after) {
            return $before < $after;
        }

        return strnatcmp((string) ($first['Id'] ?? ''), (string) ($last['Id'] ?? '')) < 0;
    }
}
