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

    public function destruction(MachineCloudAccount $account, string $id, string $created, ?array $known): array
    {
        $this->id($id);
        $created = $this->timestamp($created);
        for ($page = 1; $page <= 3; $page++) {
            if ($known !== null) {
                if (!is_int($known['action'] ?? null) || $known['action'] < 1) throw new CloudException('provider_scope_unverified');
                $rows = [$this->request($account, 'GET', '/actions/' . $known['action'])['action'] ?? null];
            } else {
                $data = $this->request($account, 'GET', '/actions', ['page' => $page, 'per_page' => 100]);
                $rows = $data['actions'] ?? null;
                if (!is_array($rows) || !array_is_list($rows) || count($rows) > 100) throw new CloudException('provider_invalid');
            }
            foreach ($rows as $row) {
                if (($row['type'] ?? null) !== 'destroy' || ($row['status'] ?? null) !== 'completed'
                    || ($row['resource_type'] ?? null) !== 'droplet' || !is_int($row['resource_id'] ?? null)
                    || (string) $row['resource_id'] !== $id || !is_int($row['id'] ?? null) || $row['id'] < 1) continue;
                $at = $this->timestamp($row['completed_at'] ?? null);
                $proof = ['action' => $row['id'], 'at' => $at];
                if ($at >= $created && ($known === null || MachineIntentJson::same($proof, $known))) return $proof;
            }
            if ($known !== null || count($rows) < 100) break;
        }
        throw new CloudException('provider_scope_unverified');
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
