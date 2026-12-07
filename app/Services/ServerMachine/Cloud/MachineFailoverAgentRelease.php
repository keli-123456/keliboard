<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\ServerMachineRelease as Release;
use App\Services\ServerMachine\MachineInstallScript;

final class MachineFailoverAgentRelease
{
    private const FIELDS = ['id', 'component', 'platform', 'version', 'sha256', 'binary_sha256'];

    public static function current(): array
    {
        $version = MachineInstallScript::newMachineVersion();
        $row = Release::query()->useWritePdo()->where('component', 'kelinode-rs')->where('platform', 'linux-x86_64')
            ->where('status', Release::STATUS_ACTIVE)->where('version', $version)->first();
        if (!$row || $row->version !== $version) throw new CloudException('release_unavailable');
        return self::snapshot($row);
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
