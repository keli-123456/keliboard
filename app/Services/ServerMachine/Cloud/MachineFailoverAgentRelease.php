<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverMember;
use App\Models\MachineFailoverPolicy;
use App\Models\MachineOwnedInstance;
use App\Models\ServerMachine;
use App\Models\ServerMachineRelease as Release;
use App\Services\ServerMachine\MachineEntryProbe;
use App\Services\ServerMachine\MachineReleaseDistributionService;
use Illuminate\Support\Facades\DB;

final class MachineFailoverAgentRelease
{
    private const FIELDS = ['id', 'component', 'platform', 'version', 'sha256', 'binary_sha256'];

    public static function current(): array
    {
        // Web and workers share the release registry, not the installer's fallback or local storage.
        $defaults = Release::query()->useWritePdo()->where('component', 'kelinode-rs')->where('platform', 'linux-x86_64')
            ->where('status', Release::STATUS_ACTIVE)->where('is_default', true)->limit(2)->get();
        if ($defaults->count() !== 1) throw new CloudException('release_unavailable');
        return self::snapshot($defaults->first());
    }

    public static function byId(int $id): array
    {
        $row = Release::query()->useWritePdo()->find($id);
        if (!$row) throw new CloudException('release_unavailable');
        return self::snapshot($row);
    }

    private static function snapshot(Release $row): array
    {
        if ($row->component !== 'kelinode-rs' || $row->status !== Release::STATUS_ACTIVE || $row->platform !== 'linux-x86_64'
            || !preg_match('/^v[0-9]/', $row->version ?? '')
            || app(MachineReleaseDistributionService::class)->normalizeVersion($row->version) !== $row->version
            || !preg_match('/^[a-f0-9]{64}$/D', $row->binary_sha256 ?? '')
            || !preg_match('/^[a-f0-9]{64}$/D', $row->sha256 ?? '')) throw new CloudException('release_unavailable');
        return $row->only(self::FIELDS);
    }

    public static function checked(array $pin): array
    {
        if (!is_int($pin['id'] ?? null) || !MachineIntentJson::same(self::byId($pin['id']), $pin))
            throw new CloudException('release_changed');
        return $pin;
    }

    /** A full authenticated report may advance an accepted source, never a candidate's task pin. */
    public static function observeUpgrade(ServerMachine $machine, string $installation, array $ip, array $runtime): void
    {
        $version = $runtime['version'] ?? null;
        $address = MachineEntryProbe::publicIp($ip['public_ipv4'] ?? null);
        if (!$machine->is_active || !$address || str_contains($address, ':')
            || !is_string($version) || !preg_match('/^v[0-9]/', $version)
            || !preg_match('/^[a-f0-9]{64}$/D', $runtime['binary_sha256'] ?? '')
            || !preg_match('/^[a-f0-9]{32}$/D', $runtime['observation_session'] ?? '')) return;

        $source = MachineOwnedInstance::query()->useWritePdo()->where('installation_id', $installation)
            ->where('ip', $address)->whereIn('status', ['active', 'dns_pending'])->whereNotNull('resource_id')
            ->where('version', '!=', $version)->first(['id', 'version']);
        if (!$source || version_compare($version, $source->version, '<=')) return;

        DB::transaction(function () use ($source, $installation, $address, $machine, $runtime, $version) {
            $owner = MachineOwnedInstance::query()->lockForUpdate()->find($source->id);
            if (!$owner || $owner->version !== $source->version || $owner->installation_id !== $installation
                || $owner->ip !== $address || !in_array($owner->status, ['active', 'dns_pending'], true)) return;
            $policy = MachineFailoverPolicy::query()->find($owner->policy_id);
            if (!$policy || $policy->machine_id !== $machine->id || $policy->revision !== $owner->policy_revision
                || !hash_equals($policy->machine_authority, hash('sha256', (string) $machine->token))
                || !MachineFailoverMember::where('policy_id', $policy->id)->where('policy_revision', $policy->revision)
                    ->where('machine_id', $machine->id)->exists()) return;

            $active = clone $owner;
            if ($owner->status === 'dns_pending') {
                if ($owner->active_policy_id !== null || !isset($owner->verification['binding_dns'])) return;
                $active->fill(['status' => 'active', 'active_policy_id' => $policy->id]);
            }
            app(MachineNativeDnsAdmission::class)->sourcePin($policy, $active);
            $release = Release::query()->where('component', 'kelinode-rs')->where('platform', 'linux-x86_64')
                ->where('status', Release::STATUS_ACTIVE)->where('version', $version)->sharedLock()->first();
            if (!$release || $release->version !== $version || $release->binary_sha256 !== $runtime['binary_sha256']) return;
            self::snapshot($release);

            // Existing DNS receipts sign the original admission, not the current runtime.
            $verification = $owner->verification ?? [];
            $verification['admitted_release'] ??= $owner->only(['release_id', 'version', 'binary_sha256']);
            $owner->fill(['verification' => $verification, 'release_id' => $release->id,
                'version' => $version, 'binary_sha256' => $release->binary_sha256])->saveOrFail();
        });
    }

    // Older pending tasks have no snapshot. Never substitute today's version for their original identity.
    public static function reported(array $payload, array $runtime): ?Release
    {
        $row = Release::query()->useWritePdo()->where('status', Release::STATUS_ACTIVE)->where('component', 'kelinode-rs')
            ->where('platform', 'linux-x86_64')->where('version', $runtime['version'] ?? '')
            ->where('binary_sha256', $runtime['binary_sha256'] ?? '')->first();
        if (!$row || $row->version !== ($runtime['version'] ?? null) || $row->binary_sha256 !== ($runtime['binary_sha256'] ?? null)) return null;
        if (array_key_exists('agent_release', $payload) && !MachineIntentJson::same($row->only(self::FIELDS), $payload['agent_release'])) return null;
        return $row;
    }
}
