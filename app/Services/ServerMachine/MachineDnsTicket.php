<?php

namespace App\Services\ServerMachine;

use App\Models\ServerMachine;
use App\Models\User;
use App\Services\Auth\AdminSessionPolicy;
use App\Services\NodeRealtime\NodeRealtimeSettings;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

final class MachineDnsTicket
{
    public function allowed(PersonalAccessToken $token, int $id): bool
    {
        $user = $token->tokenable;
        $ttl = (int) config('sanctum.expiration', 0);
        return $user instanceof User && $user->is_admin && !$user->banned && (int) $user->id === $id
            && $token->can('server:diagnostics') && AdminSessionPolicy::allows($token, $user)
            && $token->expires_at->isFuture()
            && ($ttl <= 0 || $token->created_at->gt(now()->subMinutes($ttl)));
    }

    public function issue(ServerMachine $machine, string $installation, PersonalAccessToken $token, string $origin): array
    {
        $url = app(NodeRealtimeSettings::class)->resolvedPublicUrl();
        $parts = parse_url($url);
        abort_unless(($parts['scheme'] ?? '') === 'wss' && !empty($parts['host'])
            && !array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts)), 503);
        $ticket = bin2hex(random_bytes(32));
        $record = [
            'machine_id' => (int) $machine->id, 'installation' => $installation,
            'machine_hash' => hash('sha256', $machine->token),
            'admin' => (int) $token->tokenable_id, 'token_id' => $token->id,
            'token_hash' => hash('sha256', $token->token), 'origin' => $origin, 'expires' => time() + 15,
        ];
        // Only a short-lived routing grant is shared between Web and WSS. No DNS results.
        abort_unless(Cache::put('machine-dns-top:' . hash('sha256', $ticket), $record, 15), 503);
        return ['websocket_url' => $url . '?channel=admin-dns-top', 'ticket' => $ticket];
    }

    public function consume(string $ticket, string $origin): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $ticket)) return null;
        $key = 'machine-dns-top:' . hash('sha256', $ticket);
        $record = Cache::lock($key . ':lock', 5)->get(fn () => Cache::pull($key));
        return is_array($record) && $record['origin'] === $origin && $this->valid($record) ? $record : null;
    }

    public function valid(array $record): bool
    {
        if ($record['expires'] <= time()) return false;
        $token = PersonalAccessToken::find($record['token_id']);
        $machine = ServerMachine::find($record['machine_id']);
        return $token && $this->allowed($token, $record['admin'])
            && hash_equals($record['token_hash'], hash('sha256', $token->token))
            && $machine?->is_active && hash_equals($record['machine_hash'], hash('sha256', $machine->token));
    }
}
