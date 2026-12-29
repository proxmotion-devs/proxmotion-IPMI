<?php

declare(strict_types=1);

namespace Proxmotion\HardwareMonitor;

final class IdSlug
{
    public static function component(string $prefix, string ...$parts): string
    {
        $tokens = [self::token($prefix)];
        foreach ($parts as $part) {
            $clean = self::token($part);
            if ($clean !== '') {
                $tokens[] = $clean;
            }
        }

        $joined = implode('-', array_filter($tokens, static fn (string $t): bool => $t !== ''));
        if ($joined === '') {
            $joined = 'item';
        }

        if (strlen($joined) > 60) {
            $hash = substr(sha1($prefix.'/'.implode('/', $parts)), 0, 8);
            $joined = rtrim(substr($joined, 0, 51), '-').'-'.$hash;
        }

        return $joined;
    }

    public static function metric(string $scope, string $suffix): string
    {
        $left = self::component($scope);
        $right = strtolower(trim($suffix));
        $right = (string) preg_replace('/[^a-z0-9_.-]+/', '_', $right);
        $right = trim($right, '_.-');

        $key = $right === '' ? $left : $left.'.'.$right;
        if (strlen($key) > 80) {
            $hash = substr(sha1($key), 0, 8);
            $key = rtrim(substr($key, 0, 71), '_.-').'.'.$hash;
        }

        return $key;
    }

    public static function tailOfUri(?string $uri): string
    {
        if ($uri === null || $uri === '') {
            return '';
        }

        $trimmed = rtrim($uri, '/');
        $pos = strrpos($trimmed, '/');

        return $pos === false ? $trimmed : substr($trimmed, $pos + 1);
    }

    private static function token(string $raw): string
    {
        $clean = strtolower(trim($raw));
        $clean = (string) preg_replace('/[^a-z0-9]+/', '-', $clean);

        return trim($clean, '-');
    }
}
