<?php

namespace App\Services\ServerMachine;

use App\Models\ServerMachine;
use App\Models\User;
use App\Services\NodeRealtime\NodeRealtimeSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Laravel\Sanctum\PersonalAccessToken;

class MachineTerminalService
{
    public function cache() { return Cache::store(config('agent_terminal.cache_store')); }
    public function enabled(): bool { return (bool) config('agent_terminal.enabled', false); }

    public function authorizeAdmin(User $user, PersonalAccessToken $access): void
    {
        $token = PersonalAccessToken::find($access->id); $owner = $token?->tokenable;
        $expiration = (int) config('sanctum.expiration', 0);
        if (!$token || !$owner instanceof User || (int) $owner->id !== (int) $user->id || !$owner->is_admin || $owner->banned
            || !$token->can('server:terminal') || !hash_equals($access->token, $token->token)
            || ($token->expires_at && $token->expires_at->isPast())
            || ($expiration > 0 && $token->created_at->lte(now()->subMinutes($expiration)))) throw new SshTerminalException('session_revoked', 403);
    }

    protected function connections(int $machineId): ?array
    {
        $path = storage_path('app/ws-server/connections.json');
        clearstatcache(true, $path);
        if (!is_readable($path) || !is_file($path) || time() - filemtime($path) > 45 || filesize($path) > 2097152) return null;
        $snapshot = json_decode((string) @file_get_contents($path), true);
        if (!is_array($snapshot['connections'] ?? null)) return null;
        return array_values(array_filter($snapshot['connections'], fn ($row) => is_array($row) && (int) ($row['machine_id'] ?? 0) === $machineId));
    }

    private static function selectConnection(array $rows, ?string $installation): array
    {
        $matches = $installation === null ? $rows : array_values(array_filter($rows, fn ($row) => ($row['installation_id'] ?? null) === $installation));
        if (count($matches) > 1 || ($installation !== null && $matches && array_filter($rows, fn ($row) => empty($row['installation_id']))))
            throw new SshTerminalException('instance_ambiguous', 409);
        return $matches[0] ?? [];
    }

    public function profile(ServerMachine $machine, ?string $installation = null): array
    {
        $rows = $this->connections((int) $machine->id);
        $conflict = $installation === null && app(MachineIdentityGuard::class)->conflicted((int) $machine->id);
        try { $agent = $rows === null ? null : self::selectConnection($rows, $installation); }
        catch (SshTerminalException) { $agent = null; $conflict = true; }
        $state = !$agent ? 'offline' : (($agent['terminal_protocol'] ?? 0) !== 1 ? 'upgrade_required'
            : (!(bool) ($agent['terminal_enabled'] ?? false) ? 'local_disabled' : 'ready'));
        $ref = $agent['terminal_connection_ref'] ?? null;
        if ($installation !== null) {
            if ($rows === null) $state = 'instance_unverified';
            elseif (!$agent) $state = 'instance_offline';
            elseif (!is_string($ref) || !preg_match('/^[a-f0-9]{32}$/D', $ref)) $state = 'instance_unverified';
        }
        if ($conflict) $state = $installation === null ? 'identity_conflict' : 'instance_ambiguous';
        if (!$this->enabled()) $state = 'global_disabled';
        return ['machine_id' => $machine->id, 'enabled' => (bool) $machine->terminal_enabled,
            'installation_id' => $installation, 'connection_ref' => $installation !== null && $state === 'ready' ? $ref : null,
            'report_status' => $installation === null ? $machine->reportStatus() : null, 'wss_connected' => $agent === null ? null : $agent !== [],
            'local_terminal_enabled' => !$conflict && ($agent['terminal_protocol'] ?? 0) === 1
                ? ($agent['terminal_consent'] ?? (($agent['terminal_enabled'] ?? false) === true ? true : null)) : null,
            'agent_state' => $state, 'runtime_ready' => $state === 'ready' && (bool) $machine->terminal_enabled && (bool) $machine->is_active,
            'session_seconds' => 1200, 'idle_seconds' => 600, 'cpu_percent' => 10, 'memory_mib' => 64];
    }

    public function resolveControl(array $connections, int $machineId, ?string $installation, ?string $ref): ?object
    {
        if ($installation === null && app(MachineIdentityGuard::class)->conflicted($machineId)) return null;
        $rows = [];
        foreach ($connections as $connection) {
            if (($connection->xboard_authenticated ?? false) && (int) ($connection->xboard_machine_id ?? 0) === $machineId)
                $rows[] = ['connection' => $connection, 'installation_id' => $connection->xboard_installation_id ?? null];
        }
        $control = self::selectConnection($rows, $installation)['connection'] ?? null;
        if ($installation !== null && $control && (!$ref || ($control->xboard_terminal_ref ?? null) !== $ref))
            throw new SshTerminalException('instance_changed', 409);
        return ($control->xboard_terminal_protocol ?? 0) === 1 && ($control->xboard_terminal_enabled ?? false) ? $control : null;
    }

    public function socketUrl(): string
    {
        $url = app(NodeRealtimeSettings::class)->resolvedPublicUrl();
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'wss' || empty($parts['host']) || isset($parts['user'])
            || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) throw new SshTerminalException('secure_websocket_required', 503);
        return $url . '?channel=admin-terminal';
    }

    public function issue(ServerMachine $machine, User $admin, PersonalAccessToken $token, string $origin, ?string $installation = null, ?string $ref = null): array
    {
        $record = ['admin_id' => (int) $admin->id, 'token_id' => (int) $token->id, 'token_hash' => $token->token,
            'machine_id' => (int) $machine->id, 'machine_token_hash' => hash('sha256', (string) $machine->token),
            'origin' => $origin, 'issued_at' => time()];
        if ($installation !== null) {
            if (!preg_match('/^[a-f0-9]{32}$/D', $installation) || !is_string($ref) || !preg_match('/^[a-f0-9]{32}$/D', $ref))
                throw new SshTerminalException('instance_unverified', 409);
            $record += ['installation_id' => $installation, 'connection_ref' => $ref];
        }
        $this->authorize($record);
        $profile = $this->profile($machine, $installation);
        if (!$profile['runtime_ready']) throw new SshTerminalException($installation !== null ? $profile['agent_state'] : 'unavailable', $installation !== null ? 409 : 503);
        if ($installation !== null && $profile['connection_ref'] !== $ref) throw new SshTerminalException('instance_changed', 409);
        $url = $this->socketUrl();
        // A legacy machine-only bridge must never be able to consume an instance ticket.
        $ticket = ($installation === null ? '' : 'i1.') . bin2hex(random_bytes(32));
        $this->cache()->put('terminal:ticket:' . hash('sha256', $ticket), Crypt::encryptString(json_encode($record, JSON_THROW_ON_ERROR)), 45);
        return ['ticket' => $ticket, 'websocket_url' => $url, 'expires_in' => 45, 'session_seconds' => 1200];
    }

    public function consume(string $ticket, string $origin): array
    {
        if (!preg_match('/^(?:i1\.)?[a-f0-9]{64}$/D', $ticket)) throw new SshTerminalException('ticket_expired', 401);
        $key = 'terminal:ticket:' . hash('sha256', $ticket);
        $record = $this->cache()->lock($key . ':lock', 5)->block(1, function () use ($key, $origin) {
            try { $record = json_decode(Crypt::decryptString((string) $this->cache()->get($key)), true, 16, JSON_THROW_ON_ERROR); }
            catch (\Throwable) { throw new SshTerminalException('ticket_expired', 401); }
            if (!hash_equals($record['origin'], $origin) || $record['issued_at'] + 45 < time()) throw new SshTerminalException('ticket_expired', 401);
            $this->authorize($record);
            $this->cache()->forget($key);
            return $record;
        });
        return $record;
    }

    public function authorize(array $record): void
    {
        if (!$this->enabled()) throw new SshTerminalException('session_revoked', 403);
        $token = PersonalAccessToken::find($record['token_id']);
        $user = $token?->tokenable;
        $expiration = (int) config('sanctum.expiration', 0);
        $machine = ServerMachine::find($record['machine_id']);
        if (!$token || !$user instanceof User || (int) $user->id !== $record['admin_id'] || !$user->is_admin || $user->banned
            || !$token->can('server:terminal') || !hash_equals($record['token_hash'], $token->token)
            || ($token->expires_at && $token->expires_at->isPast())
            || ($expiration > 0 && $token->created_at->lte(now()->subMinutes($expiration)))
            || !$machine || !$machine->is_active || !$machine->terminal_enabled
            || !hash_equals($record['machine_token_hash'], hash('sha256', (string) $machine->token))) {
            throw new SshTerminalException('session_revoked', 403);
        }
        if (!isset($record['installation_id']) && app(MachineIdentityGuard::class)->conflicted((int) $machine->id)) throw new SshTerminalException('unavailable', 409);
    }

    public function authenticateAgent(array $record, array $frame): bool
    {
        $this->authorize($record);
        return (int) ($frame['machine_id'] ?? 0) === $record['machine_id'] && is_string($frame['token'] ?? null)
            && hash_equals($record['machine_token_hash'], hash('sha256', $frame['token']));
    }

    public function acquire(array $record, string $owner): void
    {
        $this->cache()->lock('terminal:leases:lock', 5)->block(1, function () use ($record, $owner) {
            $keys = ['terminal:admin:' . $record['admin_id'], 'terminal:machine:' . $record['machine_id']];
            foreach ($keys as $key) if ($this->cache()->has($key)) throw new SshTerminalException('session_busy', 409);
            foreach ($keys as $key) $this->cache()->put($key, $owner, 1230);
        });
    }

    public function release(array $record, string $owner): void
    {
        $this->cache()->lock('terminal:leases:lock', 5)->block(1, function () use ($record, $owner) {
            foreach (['terminal:admin:' . $record['admin_id'], 'terminal:machine:' . $record['machine_id']] as $key) {
                if ($this->cache()->get($key) === $owner) $this->cache()->forget($key);
            }
        });
    }
}
