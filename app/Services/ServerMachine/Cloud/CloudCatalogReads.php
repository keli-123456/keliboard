<?php
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount;

trait CloudCatalogReads
{
    public function catalog(MachineCloudAccount $account, ?float $deadline = null): array
    {
        $deadline = min($deadline ?? INF, microtime(true) + 45); $provider = $account->provider;
        $paths = match ($provider) {
            'linode' => [['/regions', 'data'], ['/linode/types', 'data'], ['/images', 'data']],
            'digitalocean' => [['/regions', 'regions'], ['/sizes', 'sizes'], ['/images', 'images']],
            'vultr' => [['/regions', 'regions'], ['/plans', 'plans'], ['/os', 'os']],
            default => throw new CloudException('unsupported_provider'),
        };
        $collections = [];
        foreach ($paths as [$path, $key]) $collections[] = $this->catalogPages($account, $path, $key, $deadline);
        [$regionRows, $sizeRows, $imageRows] = $collections;
        $regions = []; $sizes = []; $images = []; $core = []; $availability = []; $regionalSizes = [];
        if ($provider === 'linode') {
            foreach ($this->catalogPages($account, '/regions/availability', 'data', $deadline) as $entry) {
                if (!is_array($entry) || !is_bool($entry['available'] ?? null)) throw new CloudException('provider_invalid');
                $plan = $this->catalogId($entry['plan'] ?? null, plan: true);
                $region = $this->catalogId($entry['region'] ?? null);
                if (isset($availability[$plan][$region])) throw new CloudException('catalog_incomplete');
                $availability[$plan][$region] = $entry['available'];
            }
        }
        foreach ($regionRows as $row) {
            if (!is_array($row)) throw new CloudException('provider_invalid');
            if (isset($row['capabilities']) && !is_array($row['capabilities'])) throw new CloudException('provider_invalid');
            $reason = match ($provider) {
                'linode' => ($row['status'] ?? null) !== 'ok' ? 'unavailable'
                    : (!in_array('Linodes', $row['capabilities'] ?? [], true) || !in_array('Metadata', $row['capabilities'] ?? [], true) ? 'bootstrap' : null),
                'digitalocean' => ($row['available'] ?? null) === true ? null : 'unavailable',
                default => null,
            };
            $id = $this->catalogId($row[$provider === 'digitalocean' ? 'slug' : 'id'] ?? null);
            if (isset($regions[$id])) throw new CloudException('catalog_incomplete');
            $regions[$id] = ['id' => $id, 'label' => $this->catalogLabel($row['label'] ?? $row['name'] ?? $row['city'] ?? $id), 'reason' => $reason];
            if (($row['site_type'] ?? null) === 'core') $core[$id] = true;
            if ($provider === 'digitalocean' && array_key_exists('sizes', $row)) {
                if (!is_array($row['sizes']) || !array_is_list($row['sizes'])) throw new CloudException('provider_invalid');
                $regionalSizes[$id] = array_fill_keys(array_map(fn ($plan) => $this->catalogId($plan, plan: true), $row['sizes']), true);
            }
        }
        $ids = array_map('strval', array_keys($regions));
        foreach ($sizeRows as $row) {
            if (!is_array($row)) throw new CloudException('provider_invalid');
            $id = $this->catalogId($row[$provider === 'digitalocean' ? 'slug' : 'id'] ?? null, plan: true);
            // Explicit inventory wins. Core CPU families are not exhaustively listed in Linode's selective feed.
            $locations = $provider === 'linode' ? array_filter($ids, fn ($region) => $availability[$id][$region]
                ?? (!isset($availability[$id]) && isset($core[$region]) && in_array($row['class'] ?? null, ['standard', 'nanode', 'dedicated', 'highmem'], true)))
                : ($row[$provider === 'digitalocean' ? 'regions' : 'locations'] ?? []);
            if ($provider === 'linode') $locations = array_values($locations);
            if (!is_array($locations) || !array_is_list($locations) || count($locations) > 500) throw new CloudException('provider_invalid');
            $locations = array_values(array_intersect($ids, array_map(fn ($location) => $this->catalogId($location), $locations)));
            if ($provider === 'digitalocean') $locations = array_values(array_filter($locations,
                fn ($region) => !isset($regionalSizes[$region]) || isset($regionalSizes[$region][$id])));
            $arch = $row['arch'] ?? $row['architecture'] ?? null;
            $reason = $arch !== null && !in_array($arch, ['amd64','x86_64','x64'], true) ? 'architecture'
                : (($provider === 'digitalocean' && ($row['available'] ?? null) !== true) || !$locations ? 'unavailable' : null);
            $disk = $this->catalogNumber($row['disk'] ?? null);
            if (isset($sizes[$id])) throw new CloudException('catalog_incomplete');
            $sizes[$id] = ['id' => $id, 'label' => $id, 'regions' => $locations, 'reason' => $reason,
                'cpu' => $this->catalogNumber($row['vcpus'] ?? $row['vcpu_count'] ?? null),
                'memory_mib' => $this->catalogNumber($row['memory'] ?? $row['ram'] ?? null),
                'disk_gib' => $provider === 'linode' ? $disk / 1024 : $disk,
                'monthly_usd' => $this->catalogNumber($row['price']['monthly'] ?? $row['price_monthly'] ?? $row['monthly_cost'] ?? null, true)];
        }
        foreach ($imageRows as $row) {
            if (!is_array($row)) throw new CloudException('provider_invalid');
            if (isset($row['capabilities']) && !is_array($row['capabilities'])) throw new CloudException('provider_invalid');
            if (($provider === 'linode' && ($row['is_public'] ?? null) !== true) || ($provider === 'digitalocean' && ($row['public'] ?? null) !== true)) continue;
            $reason = match ($provider) {
                'linode' => ($row['deprecated'] ?? true) !== false || ($row['status'] ?? null) !== 'available' ? 'unavailable'
                    : (!in_array('cloud-init', $row['capabilities'] ?? [], true) ? 'bootstrap' : null),
                'digitalocean' => ($row['status'] ?? null) !== 'available' || ($row['type'] ?? null) !== 'base' ? 'bootstrap'
                    : (!str_ends_with((string) ($row['slug'] ?? ''), '-x64') ? 'architecture' : null),
                'vultr' => ($row['arch'] ?? null) !== 'x64' ? 'architecture'
                    : (!in_array($row['family'] ?? null, ['debian','ubuntu','almalinux','rockylinux','centos','fedora'], true) ? 'bootstrap' : null),
            };
            $arch = $row['arch'] ?? $row['architecture'] ?? null;
            if ($arch !== null && !in_array($arch, ['amd64','x86_64','x64'], true)) $reason = 'architecture';
            if ($provider === 'digitalocean' && !isset($row['slug'])) $row['slug'] = $row['id'] ?? null;
            $id = $this->catalogId($row[$provider === 'digitalocean' ? 'slug' : 'id'] ?? null, $provider === 'linode');
            $locations = $provider === 'digitalocean' ? ($row['regions'] ?? []) : $ids;
            if (!is_array($locations) || !array_is_list($locations) || count($locations) > 500) throw new CloudException('provider_invalid');
            if (isset($images[$id])) throw new CloudException('catalog_incomplete');
            $images[$id] = ['id' => $id, 'label' => $this->catalogLabel($row['label'] ?? $row['name'] ?? $id), 'reason' => $reason,
                'regions' => array_values(array_intersect($ids, array_map(fn ($location) => $this->catalogId($location), $locations))),
                'min_disk_gib' => $provider === 'linode' ? $this->catalogNumber($row['size'] ?? 0) / 1024 : $this->catalogNumber($row['min_disk_size'] ?? 0)];
        }
        if (!$regions || !$sizes || !$images) throw new CloudException('catalog_empty');
        $smallestImage = []; $largestDisk = [];
        foreach ($images as $image) if (!$image['reason']) foreach ($image['regions'] as $location)
            $smallestImage[$location] = min($smallestImage[$location] ?? INF, $image['min_disk_gib']);
        foreach ($sizes as $size) if (!$size['reason']) foreach ($size['regions'] as $location)
            $largestDisk[$location] = max($largestDisk[$location] ?? 0, $size['disk_gib']);
        foreach ($regions as $id => &$region) $region['reason'] ??= !isset($largestDisk[$id]) ? 'unavailable'
            : (!isset($smallestImage[$id]) ? 'bootstrap' : ($largestDisk[$id] < $smallestImage[$id] ? 'disk' : null));
        unset($region);
        return ['regions' => array_values($regions), 'sizes' => array_values($sizes), 'images' => array_values($images)];
    }

    protected function catalogPages(MachineCloudAccount $account, string $path, string $key, float $deadline): array
    {
        $rows = []; $cursor = null; $seen = []; $expected = null; $expectedTotal = null;
        $maxPages = in_array($path, ['/instances', '/droplets'], true) ? 3 : 200;
        for ($page = 1; $page <= $maxPages; $page++) {
            if (microtime(true) > $deadline) throw new CloudException('catalog_incomplete');
            $query = $account->provider === 'linode' ? ['page' => $page, 'page_size' => 100] : ['per_page' => 100];
            if ($account->provider === 'digitalocean') $query['page'] = $page;
            if ($cursor !== null) $query['cursor'] = $cursor;
            if ($path === '/images' && $account->provider === 'digitalocean') $query['type'] = 'distribution';
            $data = $account->provider === 'linode' ? $this->request($account, 'GET', $path, $query, $path === '/images' ? ['is_public' => true] : [])
                : $this->request($account, 'GET', $path, $query);
            if (!is_array($data[$key] ?? null) || !array_is_list($data[$key]) || count($data[$key]) > 100) throw new CloudException('provider_invalid');
            $rows = array_merge($rows, $data[$key]);
            if ($account->provider === 'linode') {
                if (!is_int($data['pages'] ?? null) || $data['pages'] < 0 || $data['pages'] > $maxPages) throw new CloudException('catalog_incomplete');
                if ($expected !== null && $expected !== $data['pages']) throw new CloudException('catalog_incomplete');
                $expected = $data['pages'];
                if ($expected > 1 || array_key_exists('results', $data)) {
                    $total = $data['results'] ?? null;
                    if (!is_int($total) || $total < count($rows) || $total > $expected * 100
                        || ($expectedTotal !== null && $expectedTotal !== $total)) throw new CloudException('catalog_incomplete');
                    $expectedTotal = $total;
                }
                if (isset($data['page']) && $data['page'] !== $page) throw new CloudException('catalog_incomplete');
                if ($page >= $data['pages']) {
                    if (isset($data['results']) && $data['results'] !== count($rows)) throw new CloudException('catalog_incomplete');
                    return $rows;
                }
                if (!$data[$key]) throw new CloudException('catalog_incomplete');
            } else {
                $total = $data['meta']['total'] ?? null;
                if (!is_int($total) || $total < 0 || $total > $maxPages * 100) throw new CloudException('catalog_incomplete');
                if (($expected !== null && $expected !== $total) || count($rows) > $total) throw new CloudException('catalog_incomplete');
                $expected = $total;
                if (count($rows) === $total) {
                    $next = $account->provider === 'vultr' ? ($data['meta']['links']['next'] ?? null) : ($data['links']['pages']['next'] ?? null);
                    if ($next !== null && $next !== '') throw new CloudException('catalog_incomplete');
                    return $rows;
                }
                if (!$data[$key]) throw new CloudException('catalog_incomplete');
                if ($account->provider === 'digitalocean' && (!is_string($data['links']['pages']['next'] ?? null)
                    || $data['links']['pages']['next'] === '')) throw new CloudException('catalog_incomplete');
                if ($account->provider === 'vultr') {
                    $cursor = $data['meta']['links']['next'] ?? null;
                    if (!is_string($cursor) || !preg_match('~^[A-Za-z0-9+/_=-]{1,2048}$~D', $cursor) || isset($seen[$cursor])) throw new CloudException('catalog_incomplete');
                    $seen[$cursor] = true;
                }
            }
        }
        throw new CloudException('catalog_incomplete');
    }

    private function catalogId(mixed $id, bool $image = false, bool $plan = false): string
    {
        if (is_int($id)) $id = (string) $id;
        if (!is_string($id) || !preg_match($image ? LinodeClient::PUBLIC_IMAGE_ID_PATTERN : ($plan ? MachineProvisionProviders::PLAN_ID_PATTERN : '/^[a-z0-9-]{1,80}$/D'), $id)) throw new CloudException('provider_invalid');
        return $id;
    }
    private function catalogLabel(mixed $label): string
    {
        if (!is_string($label) || preg_match('/[\x00-\x1F\x7F]/', $label)) throw new CloudException('provider_invalid');
        return mb_substr($label, 0, 100);
    }
    private function catalogNumber(mixed $value, bool $nullable = false): ?float
    {
        if ($nullable && (!is_numeric($value) || !is_finite((float) $value) || $value < 0 || $value > 100000000)) return null;
        if (!is_numeric($value) || !is_finite((float) $value) || $value < 0 || $value > 100000000) throw new CloudException('provider_invalid');
        return (float) $value;
    }
}
