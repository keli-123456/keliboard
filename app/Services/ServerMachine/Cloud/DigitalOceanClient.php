<?php
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount;

class DigitalOceanClient extends JsonCloudClient
{
    use CloudCatalogReads;
    protected function origin(): string { return 'https://api.digitalocean.com/v2'; }
    private function id(string $id): void { if (!preg_match('/^[1-9][0-9]{0,15}$/D', $id)) throw new CloudException('invalid_resource'); }

    public function instanceLimit(MachineCloudAccount $account): int
    {
        $limit = $this->request($account, 'GET', '/account')['account']['droplet_limit'] ?? null;
        if (!is_int($limit) || $limit < 1) throw new CloudException('capacity_unknown');
        return $limit;
    }

    public function inventory(MachineCloudAccount $account, int $page): array
    {
        $data = $this->request($account, 'GET', '/droplets', ['page' => $page, 'per_page' => 100]);
        if (!is_array($data['droplets'] ?? null) || count($data['droplets']) > 100 || !is_int($data['meta']['total'] ?? null)
            || $data['meta']['total'] < 0) throw new CloudException('provider_invalid');
        return ['resources' => array_map(fn ($row) => $this->normalize($row), $data['droplets']), 'pages' => (int) ceil($data['meta']['total'] / 100), 'total' => $data['meta']['total']];
    }

    public function instance(MachineCloudAccount $account, string $id): array
    {
        $this->id($id); $row = $this->normalize($this->request($account, 'GET', '/droplets/' . $id)['droplet'] ?? null);
        if ($row['external_id'] !== $id) throw new CloudException('identity_changed');
        return $row;
    }

    protected function normalize(mixed $row): array
    {
        if (!is_array($row)) throw new CloudException('provider_invalid');
        $id = (string) ($row['id'] ?? ''); $this->id($id);
        if (!in_array($row['status'] ?? '', ['new', 'active', 'off', 'archive'], true) || !is_bool($row['locked'] ?? null)) throw new CloudException('provider_invalid');
        $ips = [];
        foreach (['v4', 'v6'] as $family) foreach ($row['networks'][$family] ?? [] as $ip) if (($ip['type'] ?? null) === 'public') $ips[] = $ip['ip_address'] ?? null;
        return ['external_id' => $id, 'label' => mb_substr((string) ($row['name'] ?? $id), 0, 100),
            'region' => mb_substr((string) ($row['region']['slug'] ?? ''), 0, 60), 'size' => mb_substr((string) ($row['size_slug'] ?? ''), 0, 60),
            'provider_created_at' => $this->timestamp($row['created_at'] ?? null), 'public_ips' => $this->ips($ips), 'observed_at' => time(),
            'status' => $row['locked'] ? 'busy' : match ($row['status']) { 'active' => 'running', 'off' => 'offline', 'new' => 'booting', default => 'unknown' }];
    }
}
