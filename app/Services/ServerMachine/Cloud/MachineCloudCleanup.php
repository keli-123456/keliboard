<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount as Account;
use App\Models\MachineCloudResource as Resource;
use App\Models\MachineCloudTask;
use App\Models\MachineDnsBinding;
use App\Models\MachineOwnedDns;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

final class MachineCloudCleanup
{
    private const POLICY = 'v2_machine_cleanup_policy';
    private const EVENTS = 'v2_machine_cleanup_event';

    public function __construct(private MachineCloudService $cloud, private MachineFailoverServiceRegistry $registry) {}

    public static function policy(): ?array
    {
        if (!Schema::hasTable(self::POLICY)) return null;
        $p = DB::table(self::POLICY)->find(1);
        return $p ? ['enabled' => (bool) $p->enabled, 'revision' => (int) $p->revision,
            'wait_hours' => (int) $p->wait_hours, 'enabled_since' => (int) $p->enabled_since] : null;
    }

    private static function event(string $action, ?Resource $r = null, ?int $admin = null, ?int $at = null): void
    {
        DB::table(self::EVENTS)->insert(['resource_id' => $r?->id, 'account_id' => $r?->account_id,
            'provider' => $r?->provider, 'external_id' => $r?->external_id, 'admin_id' => $admin,
            'action' => $action, 'created_at' => $at ?? now()->timestamp]);
    }

    public function settings(bool $enabled, int $hours, int $revision, int $admin): void
    {
        if (!self::policy() || $hours < 1 || $hours > 720) throw new CloudException('invalid_cleanup_policy');
        $this->registry->locked(fn () => DB::transaction(function () use ($enabled, $hours, $revision, $admin) {
            $p = DB::table(self::POLICY)->lockForUpdate()->find(1);
            if ((int) $p->revision !== $revision) throw new CloudException('config_changed');
            DB::table(self::POLICY)->where('id', 1)->update(['enabled' => $enabled, 'revision' => $revision + 1,
                'wait_hours' => $hours, 'enabled_since' => !$enabled ? null : ($p->enabled ? $p->enabled_since : now()->timestamp)]);
            self::event($enabled ? 'policy_enabled_or_updated' : 'policy_disabled', null, $admin);
        }));
    }

    public function mark(int $id, int $revision, bool $retire, int $admin): void
    {
        if (!self::policy()) throw new CloudException('migration_required');
        $this->registry->locked(fn () => $this->cloud->withResource($id, function ($r, $a) use ($revision, $retire, $admin) {
            if ($r->revision !== $revision) throw new CloudException('config_changed');
            $m = $r->cleanup_meta ?? [];
            if (isset($m['sent_at']) || $r->cleanup_archived_at) throw new CloudException('cleanup_already_sent');
            if ($retire && ($this->referenced($r) || isset($m['missing_at']))) throw new CloudException('resource_in_use');
            $marked = clone $r; $marked->revision = $r->revision + 1;
            $meta = $retire ? ['retired_at' => now()->timestamp, 'pin' => MachineCloudRetirement::pin($marked, $a)] : ['keep' => true];
            DB::transaction(function () use ($r, $retire, $meta, $admin, $m) {
                $r->forceFill(['cleanup_meta' => $meta + array_intersect_key($m, array_flip(['missing_at','missing_revision'])),
                    'revision' => $r->revision + 1, 'cleanup_state' => isset($m['missing_at']) ? $r->cleanup_state : ($retire ? 'retiring' : 'keep')])->save();
                self::event($retire ? 'retired_by_admin' : 'kept_by_admin', $r, $admin);
            });
        }));
    }
    // Only the second successful absence observation writes the terminal event.
    // Reappearance clears missing_at and invalidates earlier events.
    public static function confirmedMissing(\Illuminate\Support\Collection $resources): array
    {
        $missing = $resources->filter(fn ($row) => in_array($row->cleanup_state, ['missing', 'archived'], true)
            && !$row->active_task_id && is_int($row->cleanup_meta['missing_at'] ?? null)
            && is_int($row->cleanup_meta['missing_revision'] ?? null));
        if ($missing->isEmpty() || !Schema::hasTable(self::EVENTS)) return [];
        $closed = $first = [];
        foreach (DB::table(self::EVENTS)->whereIn('resource_id', $missing->keys())
            ->whereIn('action', ['first_absence','missing','archived'])->orderBy('id')->get() as $event) {
            $r = $missing->get($event->resource_id);
            if (!$r || (int) $event->account_id !== $r->account_id
                || $event->provider !== $r->provider || $event->external_id !== $r->external_id) continue;
            if ($event->action === 'first_absence' && (int) $event->created_at === $r->cleanup_meta['missing_at'])
                $first[$r->id] = true;
            if (isset($first[$r->id]) && $event->action === $r->cleanup_state
                && $event->created_at >= $r->cleanup_meta['missing_at'] + 3600 && $event->created_at <= now()->timestamp)
                $closed[$r->id] = $r;
        }
        return $closed;
    }


    // Called under the inventory identity lock. A positive read invalidates absence, never a delete intent.
    public static function seen(Resource $r): void
    {
        $m = $r->cleanup_meta ?? [];
        if (!isset($m['missing_at']) && !$r->cleanup_archived_at) return;
        if (isset($m['retired_at']) && !isset($m['sent_at'])) {
            unset($m['retired_at'], $m['pin']);
            $m['keep'] = true;
        }
        unset($m['missing_at'], $m['missing_revision']);
        $r->cleanup_meta = $m;
        $r->cleanup_archived_at = null;
        $r->cleanup_state = isset($m['sent_at']) ? 'delete_pending' : (isset($m['retired_at']) ? 'retiring' : (!empty($m['keep']) ? 'keep' : null));
        self::event('seen_again', $r);
    }

    private function referenced(Resource $r): bool
    {
        return $r->machine_id || $r->installation_id || $r->armed || $r->auto_boot || $r->dns_hold || $r->active_task_id
            || MachineOwnedInstance::query()->where('resource_id', $r->id)->exists()
            || MachineCloudTask::query()->where('resource_id', $r->id)->whereNotIn('status', MachineCloudTask::TERMINAL)->exists()
            || MachineProvisionTask::query()->where('account_id', $r->account_id)->where('external_id', $r->external_id)
                ->whereNotIn('status', ['failed','cancelled'])->exists()
            || self::addressReferenced($r);
    }

    public static function addressReferenced(Resource $r): bool
    {
        $ips = $r->public_ips ?? [];
        return DB::table('v2_server')->whereIn('host', $ips)->exists()
            || MachineDnsBinding::query()->whereIn('last_ip', $ips)->exists()
            || MachineOwnedDns::query()->whereIn('ip', $ips)->exists();
    }

    public function run(): array
    {
        $counts = ['accounts' => 0, 'errors' => 0];
        if (!self::policy()) return $counts;
        Account::query()->orderBy('id')->eachById(function ($a) use (&$counts) {
            try {
                if (!Resource::query()->where('account_id', $a->id)->exists()) return;
                $inventory = $this->inventory($a);
                ++$counts['accounts'];
                Resource::query()->where('account_id', $a->id)->where(fn ($q) => $q->whereNull('cleanup_archived_at')
                    ->orWhereIn('external_id', array_keys($inventory)))->eachById(function ($r) use ($a, $inventory, &$counts) {
                    try {
                        $listed = $inventory[$r->external_id] ?? null;
                        // Normal listed, unmarked machines need no per-instance GET or mutation.
                        if ($listed && !$r->cleanup_state && !$r->dns_hold) return;
                        $this->cloud->withResource($r->id, function ($current, $account) use ($listed, $a) {
                            if ($account->id !== $a->id || $account->revision !== $a->revision) throw new CloudException('config_changed');
                            $this->reconcile($current, $account, $listed);
                        });
                    } catch (\Throwable) {
                        ++$counts['errors'];
                        Log::warning('Cloud cleanup: resource check incomplete', ['account' => $a->id, 'resource' => $r->id]);
                    }
                });
            } catch (\Throwable) {
                ++$counts['errors'];
                Log::warning('Cloud cleanup: inventory incomplete', ['account' => $a->id]);
            }
        });
        return $counts;
    }

    private function inventory(Account $account): array
    {
        $client = $this->cloud->provider($account); $rows = []; $pages = $total = null;
        for ($i = 1; $i <= max(1, $pages ?? 1); ++$i) {
            $data = $client->inventory($account, $i);
            $total ??= $data['total']; $pages ??= $data['pages'];
            if (!is_int($total) || $total < 0 || !is_int($pages) || $pages < 0 || $pages > 100
                || ($total === 0 ? $pages > 1 : $pages !== (int) ceil($total / 100)) || $data['total'] !== $total || $data['pages'] !== $pages)
                throw new CloudException('inventory_incomplete');
            foreach ($data['resources'] as $s) {
                if (isset($rows[$s['external_id']])) throw new CloudException('inventory_incomplete');
                $rows[$s['external_id']] = $s;
            }
        }
        if (count($rows) !== $total) throw new CloudException('inventory_incomplete');
        return $rows;
    }

    private function reconcile(Resource $r, Account $a, ?array $listed): void
    {
        if (!$listed || isset($r->cleanup_meta['sent_at'])) {
            try { $listed = $this->cloud->provider($a)->instance($a, $r->external_id); }
            catch (CloudRequestFailure $e) {
                if ($listed || ($e->decision['kind'] ?? '') !== 'resource_missing' || ($e->decision['http_status'] ?? null) !== 404) throw $e;
                $this->absent($r, $a);
                return;
            }
        }
        if ($listed['provider_created_at'] !== $r->provider_created_at || $listed['external_id'] !== $r->external_id)
            throw new CloudException('identity_changed');
        DB::transaction(function () use ($r) { self::seen($r); if ($r->isDirty()) $r->save(); });
        $m = $r->cleanup_meta ?? []; $p = self::policy();
        if (!$p['enabled'] || isset($m['sent_at']) || !empty($m['keep'])) return;
        $retirement = app(MachineCloudRetirement::class);
        $native = $r->dns_hold ? $retirement->switchedSource($r, $a) : null;
        if ($native === null && (!isset($m['retired_at']) || $this->referenced($r))) return;
        if ($native !== null && self::addressReferenced($r)) return;
        $at = $native['completed_at'] ?? $m['retired_at'];
        if (!$at || !$p['enabled_since'] || now()->timestamp < max($at, $p['enabled_since']) + $p['wait_hours'] * 3600) return;
        $pin = $native['pin'] ?? $m['pin'] ?? '';
        $retirement->dispatch($a, $r, $pin, $native, function () use ($r, $a, $p, $native) {
            if (DB::transactionLevel() || self::policy() !== $p || $a->fresh()?->revision !== $a->revision
                || $r->fresh()?->revision !== $r->revision || ($native === null ? $this->referenced($r)
                    : app(MachineCloudRetirement::class)->switchedSource($r->fresh(), $a) !== $native)
                || self::addressReferenced($r)) throw new CloudException('config_changed');
            DB::transaction(function () use ($r, $native) {
                $row = Resource::query()->lockForUpdate()->findOrFail($r->id);
                $m = $row->cleanup_meta ?? [];
                if (!empty($m['keep']) || isset($m['sent_at'])) throw new CloudException('cleanup_already_sent');
                if ($row->revision !== $r->revision) throw new CloudException('identity_changed');
                $at = now()->timestamp;
                if ($native !== null) $m['owner_seal'] = $native['owner_seal'];
                $row->forceFill(['cleanup_meta' => ['sent_at' => $at] + $m,
                    'cleanup_state' => 'delete_pending', 'revision' => $row->revision + 1])->save();
                self::event('delete_intent', $row, at: $at);
            });
        });
    }

    private function absent(Resource $r, Account $a): void
    {
        DB::transaction(function () use ($r, $a) {
            $current = Resource::query()->lockForUpdate()->findOrFail($r->id);
            $identity = ['account_id', 'provider', 'external_id', 'provider_created_at', 'revision'];
            if ($current->only($identity) !== $r->only($identity)
                || $current->account_id !== $a->id || $current->provider !== $a->provider
                || Account::query()->lockForUpdate()->find($a->id)?->revision !== $a->revision)
                throw new CloudException('identity_changed');
            $r = $current;
            $m = $r->cleanup_meta ?? []; $now = now()->timestamp;
            if (($m['missing_revision'] ?? null) !== $a->revision || !isset($m['missing_at'])) {
                $r->forceFill(['cleanup_meta' => ['missing_at' => $now, 'missing_revision' => $a->revision] + $m,
                    'cleanup_state' => 'checking'])->save();
                self::event('first_absence', $r, at: $now);
                return;
            }
            if ($now - $m['missing_at'] < 3600) return;
            $protected = !empty($m['keep']) || $this->referenced($r);
            $state = $protected ? 'missing' : 'archived';
            if ($r->cleanup_state !== $state) {
                $r->forceFill(['cleanup_state' => $state, 'cleanup_archived_at' => $protected ? null : $now])->save();
                self::event($state, $r, at: $now);
            }
            if ($state !== 'missing' || !is_int($m['sent_at'] ?? null) || isset($m['retirement_receipt'])
                || !is_int($m['missing_at']) || $m['sent_at'] <= 0 || $m['sent_at'] > $m['missing_at'] || !$r->dns_hold) return;
            $events = DB::table(self::EVENTS)->where('resource_id', $r->id)->where('account_id', $a->id)
                ->where('provider', $a->provider)->where('external_id', $r->external_id);
            $intent = (clone $events)->where('action', 'delete_intent')->where('created_at', $m['sent_at'])->value('id');
            if (!$intent || !$events->where('id', '>', $intent)->where('action', 'first_absence')
                ->where('created_at', $m['missing_at'])->exists()) return;
            $old = app(MachineCloudRetirement::class)->confirmedOwner($r, $a);
            if (!$old) return;
            $old->forceFill(['status' => 'absent'])->saveOrFail();
            $m['retirement_receipt'] = ['owner_id' => $old->id, 'task_id' => $old->task_id, 'account_revision' => $a->revision,
                'sent_at' => $m['sent_at'], 'first_absence' => $m['missing_at'], 'second_absence' => $now];
            $r->forceFill(['cleanup_meta' => $m])->saveOrFail();
            self::event('retirement_closed', $r, at: $now);
        });
    }
}
