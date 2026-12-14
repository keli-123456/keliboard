<?php

declare(strict_types=1);

namespace App\Services\Node;

use App\Models\Server;
use App\Models\ServerRoute;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class SmtpBlockRoute
{
    private const NAME = '禁止 SMTP';
    private const PORTS = ['25', '465', '587', '2525'];

    public function __construct(private ServerConfigHistoryService $history) {}

    /** A preview never allocates a route or publishes an invalidation. */
    public function bind(?string $expected = null): array
    {
        return DB::transaction(function () use ($expected) {
            $this->history->available();
            $routes = ServerRoute::query()->orderBy('id');
            $servers = Server::query()->orderBy('id');
            if ($expected !== null) {
                $routes->lockForUpdate();
                $servers->lockForUpdate();
            }
            $routes = $routes->get();
            $servers = $servers->get();
            $named = $routes->whereStrict('remarks', self::NAME);
            $rule = $named->first();
            $ports = $rule?->match;
            if ($rule && ($named->count() !== 1 || $rule->action !== 'block_port' ||
                !in_array($rule->action_value, [null, ''], true) || !is_array($ports) || !array_is_list($ports) ||
                count($ports) !== count(self::PORTS) || array_filter(self::PORTS, fn ($port) => !in_array($port, $ports, true)))) {
                throw new RuntimeException('禁止 SMTP 同名规则重复或内容不符，未执行。');
            }
            $fingerprint = hash('sha256', json_encode([
                self::PORTS, $routes->map(fn ($r) => $r->getAttributes()),
                $servers->map(fn ($s) => [$s->id, $s->getRawOriginal('route_ids')]),
            ], JSON_THROW_ON_ERROR));
            if ($expected !== null) {
                if (!hash_equals($fingerprint, $expected)) {
                    throw new RuntimeException('路由或节点已变化，请重新预览。');
                }
                $rule ??= ServerRoute::create(['remarks' => self::NAME, 'match' => self::PORTS,
                    'action' => 'block_port', 'action_value' => null]);
            }

            $changed = 0;
            foreach ($servers as $server) {
                $ids = $server->route_ids ?? [];
                if ((!is_array($ids) || !array_is_list($ids)) ||
                    ($server->getRawOriginal('route_ids') !== null && $server->route_ids === null)) {
                    throw new RuntimeException('节点路由列表异常，未执行。');
                }
                if (!$rule) {
                    ++$changed;
                    continue;
                }
                // Keep the existing BT block first, and both blocks ahead of forwarding rules.
                $next = array_values(array_filter($ids, fn ($id) => (int) $id !== (int) $rule->id));
                $first = $routes->firstWhere('id', $next[0] ?? null);
                $offset = $first?->action === 'protocol' && $first->match === ['bittorrent'] ? 1 : 0;
                $id = is_string($ids[0] ?? null) ? (string) $rule->id : (int) $rule->id;
                array_splice($next, $offset, 0, [$id]);
                if ($next === $ids) continue;
                ++$changed;
                if ($expected === null) continue;
                $payload = ['route_ids' => $next];
                $preview = $this->history->preview($server, $payload);
                if (array_column($preview['changes'], 'field') !== ['route_ids']) {
                    throw new RuntimeException('检测到非路由变更，已停止。');
                }
                $saved = $this->history->persist((int) $server->id, $payload + [
                    'expected_config_hash' => $preview['base_hash'], 'expected_draft_hash' => $preview['draft_hash'],
                ], null);
                if ($saved->fresh()->route_ids !== $next) {
                    throw new RuntimeException('节点路由读回不一致，已停止。');
                }
            }
            return ['route' => $rule?->id, 'nodes' => $servers->count(), 'changed' => $changed, 'plan' => $fingerprint];
        });
    }
}
