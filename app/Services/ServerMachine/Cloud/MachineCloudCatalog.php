<?php
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount;
use Illuminate\Support\Facades\Cache;

class MachineCloudCatalog
{
    public function read(int $group, string $provider, bool $refresh = false): array
    {
        return app(MachineCloudGroupService::class)->withGroup($group, fn () => $this->snapshot($group, $provider, $refresh));
    }

    private function snapshot(int $group, string $provider, bool $refresh = false, bool $readOnly = false): array
    {
        $pool = app(MachineFailoverCredentials::class)->pool($group, $provider);
        $key = 'machine-cloud:catalog:v2:' . $pool['fingerprint'];
        // Runtime checks cannot reuse or invalidate the Web editor's snapshot.
        $cache = Cache::store(MachineFailoverDomainState::reading() ? 'array' : null);
        $cached = $cache->get($key);
        if (!$refresh && is_array($cached) && ($cached['expires_at'] ?? 0) > time()) return $cached;
        if (!$readOnly) $cache->forget($key);
        $client = match ($provider) { 'linode' => app(LinodeClient::class), 'digitalocean' => app(DigitalOceanClient::class), 'vultr' => app(VultrClient::class) };
        $seen = []; $last = null; $deadline = microtime(true) + 45;
        foreach ($pool['accounts'] as $entry) {
            $account = MachineCloudAccount::query()->findOrFail($entry->id);
            if ($account->group_id !== $group || $account->provider !== $provider || $account->revision !== $entry->revision
                || $account->group_revision !== $entry->group_revision)
                throw new CloudException('credential_group_changed');
            $keyId = app(MachineCloudCredentialHealth::class)->credentialKey($account);
            if (isset($seen[$keyId])) continue;
            $seen[$keyId] = true;
            try { $options = $client->catalog($account,$deadline); break; }
            catch (CloudRequestFailure $e) {
                $failure = $e->decision;
                if ($failure['provider'] !== $provider || $failure['outcome'] !== 'rejected'
                    || (!in_array($failure['kind'], ['auth_invalid','permission_denied','billing_locked','quota_exhausted'], true)
                        && !CloudFailurePolicy::unclassified422($failure['kind'], $failure['http_status']))) throw $e;
                $last = $e;
            }
        }
        if (!isset($options)) throw $last ?? new CloudException('credential_group_exhausted');
        if (app(MachineFailoverCredentials::class)->pool($group, $provider)['fingerprint'] !== $pool['fingerprint']) throw new CloudException('credential_group_changed');
        $result = ['provider' => $provider, 'credential_group_id' => $group, 'pool_fingerprint' => $pool['fingerprint'],
            'source_account_id' => $account->id, 'checked_at' => time(), 'expires_at' => time() + 600,
            'creation_provider_supported' => in_array($provider, MachineProvisionProviders::SUPPORTED, true), 'inventory_guaranteed' => false] + $options;
        $result['fingerprint'] = hash('sha256', json_encode($result, JSON_THROW_ON_ERROR));
        if (!$readOnly) $cache->put($key, $result, 600);
        return $result;
    }

    public function validate(array $input): array
    {
        $pool = app(MachineFailoverCredentials::class)->pool($input['credential_group_id'], $input['provider']);
        $catalog = Cache::get('machine-cloud:catalog:v2:' . $pool['fingerprint']);
        if (!is_array($catalog) || ($catalog['expires_at'] ?? 0) <= time() || ($catalog['fingerprint'] ?? null) !== $input['catalog_fingerprint']) throw new CloudException('catalog_expired');
        return self::template($input, $catalog);
    }

    public function validateSavedTemplate(\App\Models\MachineFailoverPolicy $policy, bool $readOnly = false): array
    {
        if (!$policy->exists || $policy->credential_group_id === null) throw new CloudException('config_changed');
        // The selection is persisted, but the editor's ten-minute snapshot is not
        // a permanent execution lease. Recheck current provider options without editing the policy.
        // Observer/provision callers already hold the group lock. The immutable pool
        // fingerprint and post-read check fence a concurrent edit without nesting it.
        $catalog = $this->snapshot($policy->credential_group_id, $policy->provider, readOnly: $readOnly);
        return self::template($policy->only(['region', 'size', 'image']), $catalog);
    }

    public static function template(array $input, array $catalog, string $rejection = 'provider_template_mismatch'): array
    {
        $regions = array_column($catalog['regions'], null, 'id'); $sizes = array_column($catalog['sizes'], null, 'id'); $images = array_column($catalog['images'], null, 'id');
        $size = $sizes[$input['size']] ?? null; $image = $images[$input['image']] ?? null;
        if (!isset($regions[$input['region']]) || !$size || !$image || ($regions[$input['region']]['reason'] ?? null)
            || ($size['reason'] ?? null) || ($image['reason'] ?? null) || !in_array($input['region'], $size['regions'], true)
            || !in_array($input['region'], $image['regions'], true) || $size['disk_gib'] < $image['min_disk_gib']) throw new CloudException($rejection);
        return $catalog;
    }
}
