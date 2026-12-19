<?php

namespace App\Services\ServerMachine;

final class MachineDnsSnapshot
{
    private static function counts(mixed $values, array $keys): bool
    {
        if (!is_array($values) || array_diff(array_keys($values), $keys)) return false;
        foreach ($values as $value) {
            if (!is_int($value) || $value < 1 || $value > 4294967295) return false;
        }
        return true;
    }

    // Rebuild a closed schema. Neither diagnostics metadata nor extra payload fields are relayed.
    public static function parse(mixed $value): ?array
    {
        if (!is_array($value) || count($value) !== 3 || ($value['window_secs'] ?? null) !== 300
            || !is_int($value['omitted'] ?? null) || $value['omitted'] < 0 || $value['omitted'] > 4294967295
            || !is_array($value['domains'] ?? null) || !array_is_list($value['domains']) || count($value['domains']) > 20) {
            return null;
        }
        $domains = [];
        foreach ($value['domains'] as $row) {
            $host = $row['domain'] ?? null;
            if (!is_array($row) || count($row) !== 3 || !is_string($host) || strlen($host) > 253
                || !str_contains($host, '.') || str_ends_with($host, '.arpa') || !preg_match('/[a-z]/', $host)
                || preg_match('/[^a-z0-9.-]/', $host) || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                || str_ends_with($host, '.') || isset($domains[$host])
                || !self::counts($row['original'] ?? null, ['nxdomain', 'nodata', 'mixed', 'upstream_timeout', 'other'])
                || !self::counts($row['negative_hits'] ?? null, ['nxdomain', 'nodata', 'mixed', 'unknown'])
                || (!$row['original'] && !$row['negative_hits'])) {
                return null;
            }
            $domains[$host] = ['domain' => $host, 'original' => (object) $row['original'], 'negative_hits' => (object) $row['negative_hits']];
        }
        return ['window_secs' => 300, 'omitted' => $value['omitted'], 'domains' => array_values($domains)];
    }
}
