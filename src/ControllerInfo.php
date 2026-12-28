<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

final class ControllerInfo
{
    /**
     * @param  array<string, mixed>  $root
     * @param  list<array<string, mixed>>  $managers
     * @param  list<array<string, mixed>>  $systems
     * @param  list<array<string, mixed>>  $chassisList
     * @return array{controller: string, generation: ?string, firmware: ?string}
     */
    public static function detect(array $root, array $managers, array $systems, array $chassisList): array
    {
        $firmware = null;
        foreach ($managers as $manager) {
            $firmware = Status::stringField($manager, 'FirmwareVersion');
            if ($firmware !== null) {
                break;
            }
        }

        if (DellOem::isDell($root, $managers, $systems)) {
            return [
                'controller' => 'Dell iDRAC',
                'generation' => DellOem::generation($root, $managers, $systems),
                'firmware' => $firmware,
            ];
        }

        if (HpeOem::isHpe($root, $managers, $systems)) {
            return [
                'controller' => 'HPE iLO',
                'generation' => HpeOem::generation($root, $managers),
                'firmware' => $firmware,
            ];
        }

        if (self::isLenovo($root, $managers, $systems)) {
            return [
                'controller' => 'Lenovo XCC',
                'generation' => self::lenovoGeneration($managers),
                'firmware' => $firmware,
            ];
        }

        if (self::isSupermicro($root, $managers, $systems, $chassisList)) {
            return [
                'controller' => 'Supermicro BMC',
                'generation' => self::supermicroGeneration($managers, $systems),
                'firmware' => $firmware,
            ];
        }

        return [
            'controller' => 'Redfish BMC',
            'generation' => null,
            'firmware' => $firmware,
        ];
    }

    /**
     * @param  array<string, mixed>  $root
     * @param  list<array<string, mixed>>  $managers
     * @param  list<array<string, mixed>>  $systems
     */
    private static function isLenovo(array $root, array $managers, array $systems): bool
    {
        if (is_array($root['Oem']['Lenovo'] ?? null)) {
            return true;
        }

        foreach ([...$managers, ...$systems] as $item) {
            if (is_array($item['Oem']['Lenovo'] ?? null)) {
                return true;
            }
            $text = strtolower((string) ($item['Manufacturer'] ?? '').' '.(string) ($item['Model'] ?? '').' '.(string) ($item['Name'] ?? ''));
            if (str_contains($text, 'lenovo') || str_contains($text, 'xclarity') || preg_match('/\bxcc2?\b/', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array<string, mixed>> $managers */
    private static function lenovoGeneration(array $managers): string
    {
        foreach ($managers as $manager) {
            $text = strtolower((string) ($manager['Model'] ?? '').' '.(string) ($manager['Name'] ?? '').' '.(string) ($manager['FirmwareVersion'] ?? ''));
            if (str_contains($text, 'xcc2') || str_contains($text, 'xclarity controller 2')) {
                return 'XCC2';
            }
        }

        return 'XCC';
    }

    /**
     * @param  array<string, mixed>  $root
     * @param  list<array<string, mixed>>  $managers
     * @param  list<array<string, mixed>>  $systems
     * @param  list<array<string, mixed>>  $chassisList
     */
    private static function isSupermicro(array $root, array $managers, array $systems, array $chassisList): bool
    {
        if (is_array($root['Oem']['Supermicro'] ?? null)) {
            return true;
        }

        foreach ([...$managers, ...$systems, ...$chassisList] as $item) {
            if (is_array($item['Oem']['Supermicro'] ?? null)) {
                return true;
            }
            $text = strtolower((string) ($item['Manufacturer'] ?? '').' '.(string) ($item['Model'] ?? ''));
            if (str_contains($text, 'supermicro') || str_contains($text, 'super micro')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $managers
     * @param  list<array<string, mixed>>  $systems
     */
    private static function supermicroGeneration(array $managers, array $systems): ?string
    {
        foreach ($systems as $system) {
            $model = Status::stringField($system, 'Model');
            if ($model !== null && preg_match('/\b(X1[1234]|H1[1234])\b/i', $model, $m) === 1) {
                return strtoupper($m[1]);
            }
        }

        foreach ($managers as $manager) {
            $model = Status::stringField($manager, 'Model');
            if ($model !== null) {
                return $model;
            }
        }

        return null;
    }
}
