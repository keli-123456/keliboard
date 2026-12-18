<?php

declare(strict_types=1);

namespace App\Services\ServerMachine;

use App\Models\ServerMachine;
use App\Services\Node\NodeReportSource;

final class MachineRiskNodeSync
{
    public const MAX_SAMPLE_AGE = 120;
    public const MAX_ONLINE_USERS = 4096;

    /** Capture only the proof carried by this authenticated online request. */
    public function capture(ServerMachine $machine, string $installation, int $node, mixed $header, int $now): ?array
    {
        if (!$machine->is_active || !config('app.key') || !NodeReportSource::installation($installation)
            || !is_string($header) || strlen($header) > (str_starts_with($header, 'v4.') ? 1536 : 850)
            || !preg_match('/^v[1234]\.([a-f0-9]{32})\.([1-9][0-9]{0,10})\.([1-9][0-9]{0,18})\.([1-9][0-9]{0,9})\.(.+)$/D', $header, $parts)) {
            return null;
        }
        $at = (int) $parts[2]; $revision = (int) $parts[3];
        if ((string) $revision !== $parts[3] || (int) $parts[4] !== $node || $at > $now + 5 || $at < $now - self::MAX_SAMPLE_AGE) return null;
        $receipt = ['run_id' => $parts[1], 'sampled_at' => $at, 'revision' => $revision,
            'node_id' => $node, 'source' => 'machine:' . $machine->id . ':' . $installation,
            'authority' => app(MachineRiskEventService::class)->authority($machine)];
        if (str_starts_with($header, 'v4.')) {
            if (!preg_match('/^([1-9][0-9]{0,3})\.([1-9][0-9]{0,3})\.([A-Za-z0-9_-]{1,683})\.([A-Za-z0-9_-]{1,683})\.([a-f0-9]{64})$/D', $parts[5], $fields)) return null;
            $count = (int) $fields[1];
            $closed = (int) $fields[2];
            if ($count > self::MAX_ONLINE_USERS || $closed + 1 >= $count) return null;
            // Reject malformed masks before the queue selects the full online list.
            // The consumer independently checks both masks and the ordered-ID digest.
            $liveBits = $this->decodeMask($fields[3], $count);
            $closedBits = $this->decodeMask($fields[4], $count);
            if ($liveBits === null || $closedBits === null || trim($liveBits & $closedBits, "\0") !== '') return null;
            return $receipt + ['count' => $count, 'closed_count' => $closed,
                'bitmap' => $fields[3], 'closed_bitmap' => $fields[4], 'digest' => $fields[5]];
        }
        if (!str_starts_with($header, 'v1.')) {
            $partitioned = str_starts_with($header, 'v3.');
            if (!preg_match('/^([1-9][0-9]{0,3})\.(?:([1-9][0-9]{0,3})\.)?([A-Za-z0-9_-]{1,683})\.([a-f0-9]{64})$/D', $parts[5], $fields)) return null;
            $count = (int) $fields[1];
            $closed = (int) $fields[2];
            if ($partitioned !== ($closed > 0) || $closed >= $count || $count > self::MAX_ONLINE_USERS
                || (!$partitioned && $count <= MachineRiskActivity::USERS)) return null;
            if ($partitioned) $receipt['closed_count'] = $closed;
            return $receipt + ['count' => $count, 'bitmap' => $fields[3], 'digest' => $fields[4]];
        }
        $users = explode(',', $parts[5]);
        if (count($users) > MachineRiskActivity::USERS || count(array_unique($users)) !== count($users)) return null;
        foreach ($users as $id) {
            if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id) || (int) $id > 4294967295) return null;
        }
        return $receipt + ['users' => array_map('intval', $users)];
    }

    public function installation(?string $source, int $machine): ?string
    {
        $prefix = 'machine:' . $machine . ':';
        return $source !== null && str_starts_with($source, $prefix) ? NodeReportSource::installation(substr($source, strlen($prefix))) : null;
    }

    /** The inventory is scoped to the current machine credential, unlike the machine-wide status. */
    public function currentRuntime(ServerMachine $machine, string $installation, ?int $node = null): bool
    {
        $row = app(MachineAddressInventory::class)->snapshots([$machine])[$machine->id][$installation] ?? null;
        $runtime = $row['runtime'] ?? [];
        $nodes = $runtime['configured_nodes'] ?? [];
        return ($row['installation_id'] ?? null) === $installation && ($runtime['valid_until'] ?? 0) >= time()
            && is_array($nodes) && $nodes !== [] && ($node === null || in_array($node, array_column($nodes, 'id'), true));
    }

    public function forActivity(int $machine, string $source, int $node, int $at, mixed $proof, bool $shared = false, array $onlineIds = []): ?array
    {
        $installation = $this->installation($source, $machine);
        if (!is_array($proof) || ($proof['source'] ?? null) !== $source || ($proof['node_id'] ?? null) !== $node
            || $installation === null || !self::validReceipt($proof, $at)) return null;
        $owner = ServerMachine::query()->find($machine, ['id', 'token', 'is_active']);
        if (!$owner || !$owner->is_active || !config('app.key')
            || !hash_equals((string) ($proof['authority'] ?? ''), app(MachineRiskEventService::class)->authority($owner))) return null;
        if (($shared || isset($proof['bitmap'])) && !$this->currentRuntime($owner, $installation, $node)) return null;
        if (isset($proof['bitmap'])) {
            $verified = $this->bitmapUsers($machine, $installation, $proof, $onlineIds);
            if (!$verified) return null;
            return $verified + array_intersect_key($proof, array_flip(['revision', 'sampled_at', 'run_id', 'closed_count']));
        } elseif (isset($proof['closed_count']) || isset($proof['closed_bitmap']) || !is_array($proof['users'] ?? null) || count($proof['users']) > MachineRiskActivity::USERS) {
            return null;
        }
        return array_intersect_key($proof, array_flip(['revision', 'sampled_at', 'run_id', 'users', 'closed_count']));
    }

    private function decodeMask(mixed $mask, int $count): ?string
    {
        if (!is_string($mask) || strlen($mask) > 683) return null;
        $bits = base64_decode(strtr($mask, '-_', '+/'), true);
        if ($bits === false || strlen($bits) !== intdiv($count + 7, 8)
            || rtrim(strtr(base64_encode($bits), '+/', '-_'), '=') !== $mask
            || ($count % 8 && (ord($bits[-1]) >> ($count % 8)) !== 0)) return null;
        return $bits;
    }

    // The digest binds bit positions to this authenticated request, not to a prior online list.
    private function bitmapUsers(int $machine, string $installation, array $proof, array $ids): ?array
    {
        $count = count($ids);
        $closed = $proof['closed_count'] ?? null;
        if ($count !== ($proof['count'] ?? null) || $count > self::MAX_ONLINE_USERS
            || ($closed === null && $count <= MachineRiskActivity::USERS)
            || ($closed !== null && (!is_int($closed) || $closed < 1 || $closed >= $count))) return null;
        $bits = $this->decodeMask($proof['bitmap'], $count);
        if ($bits === null) return null;
        $ended = null;
        if (isset($proof['closed_bitmap'])) {
            $ended = $this->decodeMask($proof['closed_bitmap'], $count);
            if ($closed === null || $ended === null || trim($bits & $ended, "\0") !== '') return null;
        }
        sort($ids, SORT_NUMERIC);
        $previous = 0;
        $users = [];
        $closedUsers = [];
        foreach ($ids as $i => $id) {
            if (!is_int($id) || $id <= $previous || $id > 4294967295) return null;
            $previous = $id;
            if (ord($bits[intdiv($i, 8)]) & (1 << ($i % 8))) $users[] = $id;
            if ($ended !== null && (ord($ended[intdiv($i, 8)]) & (1 << ($i % 8)))) $closedUsers[] = $id;
        }
        if (!$users) return null;
        if ($ended !== null) {
            if (count($closedUsers) !== $closed || count($users) + $closed >= $count) return null;
        } elseif ($closed !== null && count($users) + $closed !== $count) return null;
        $version = $ended !== null ? 'v4' : ($closed === null ? 'v2' : 'v3');
        $parts = [$version, $proof['run_id'], $proof['sampled_at'], $proof['revision'], $proof['node_id'], $count];
        if ($closed !== null) $parts[] = $closed;
        $parts[] = $proof['bitmap'];
        if ($ended !== null) $parts[] = $proof['closed_bitmap'];
        $prefix = implode('.', $parts);
        $digest = hash('sha256', "$machine:$installation:$prefix:" . pack('N*', ...$ids));
        if (!hash_equals($digest, $proof['digest'] ?? '')) return null;
        return $ended === null ? ['users' => $users] : ['users' => $users, 'closed_users' => $closedUsers];
    }

    public static function validReceipt(array $proof, int $receivedAt): bool
    {
        $sampledAt = $proof['sampled_at'] ?? null;
        return NodeReportSource::installation($proof['run_id'] ?? null) !== null
            && is_int($proof['revision'] ?? null) && $proof['revision'] > 0
            && is_int($sampledAt) && $sampledAt > 0 && $sampledAt <= $receivedAt + 5 && $sampledAt >= $receivedAt - self::MAX_SAMPLE_AGE;
    }
}
