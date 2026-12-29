<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

/** Whether power supplies or fans still have a spare. */
final class RedundancyReader
{
    /** @param 'psu'|'fan' $kind */
    public static function read(CollectorContext $ctx, string $kind, mixed $items, string $chassisScope): bool
    {
        $valid = array_values(array_filter(is_array($items) ? $items : [], static fn (mixed $r): bool => is_array($r) && ! Status::isAbsent($r)));
        $total = count($valid);

        foreach ($valid as $i => $redundancy) {
            $odata = is_string($redundancy['@odata.id'] ?? null) ? $redundancy['@odata.id'] : null;
            if ($odata !== null && ! $ctx->markSeen("{$kind}-redundancy", $odata)) {
                continue;
            }

            $rawId = Status::stringField($redundancy, 'MemberId') ?? (string) $i;
            $index = $ctx->nextIndex("{$kind}-redundancy");
            $label = Labels::singletonOrNumbered($kind === 'psu' ? 'Power redundancy' : 'Fan redundancy', $index, $total, 8);
            $health = Status::health($redundancy, true);
            $mode = Status::stringField($redundancy, 'Mode') ?? Status::stringField($redundancy, 'RedundancyType');
            $minNeeded = Status::numberField($redundancy, 'MinNumNeeded') ?? Status::numberField($redundancy, 'MinNeededInGroup');

            $ctx->addComponent($kind, IdSlug::component("{$kind}-redundancy", $chassisScope, $rawId), $label, $health, [
                'Redundancy mode' => $mode,
                'Minimum needed' => $minNeeded,
            ], match ([$kind, $health]) {
                ['psu', 'critical'] => 'Power supply redundancy is lost.',
                ['psu', 'warning'] => 'Power supply redundancy is degraded.',
                ['fan', 'critical'] => 'Fan redundancy is lost.',
                ['fan', 'warning'] => 'Fan redundancy is degraded.',
                default => null,
            });
        }

        return $total > 0;
    }
}
