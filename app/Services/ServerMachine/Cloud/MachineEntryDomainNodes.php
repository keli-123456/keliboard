<?php

declare(strict_types=1);
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverDnsSet as DnsSet;
use App\Models\MachineFailoverManagedRecord as Binding;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MachineEntryDomainNodes
{
    public const TABLE = 'v2_node_entry_domain';

    /** @return array<int,string> Current entry hostname keyed by node ID. */
    public static function hostnames(array $nodeIds): array
    {
        if (!$nodeIds || !Schema::hasTable(self::TABLE)) return [];
        return DB::table(self::TABLE)->useWritePdo()->whereIn('node_id',$nodeIds)->pluck('hostname','node_id')->all();
    }

    public static function forSubscription(array $servers): array
    {
        $hosts = self::hostnames(array_column($servers,'id'));
        if (!$hosts) return $servers;
        foreach ($servers as &$server) {
            if (!isset($hosts[$server['id']])) continue;
            $server['host'] = $hosts[$server['id']];
            // User/ServerController uses this projection for conditional GETs; the node row itself does not change.
            if (isset($server['cache_key'])) $server['cache_key'] .= ':entry:'.hash('sha256',$server['host']);
        }
        return $servers;
    }

    public function choices(int $node): array
    {
        if ($node) Server::query()->findOrFail($node,['id']);
        $choices = [];
        $bindings = Binding::query()->whereNotNull('active_service_id')->get();
        $sets = DnsSet::query()->whereIn('service_id',$bindings->pluck('active_service_id'))->get()->keyBy('id');
        $names = \App\Models\MachineFailoverService::query()->whereIn('id',$bindings->pluck('active_service_id'))->pluck('name','id');
        foreach ($bindings as $binding) {
            $pin = $binding->payload['pin'] ?? [];
            $set = $sets->get($pin['set_id'] ?? 0);
            if ($set && $set->service_id === $binding->active_service_id && isset($names[$set->service_id]) && $set->hostname === ($pin['hostname'] ?? null)) {
                $choices[] = ['id'=>$set->id,'hostname'=>$set->hostname,'revision'=>$set->revision,
                    'service'=>$names[$set->service_id]];
            }
        }
        return ['bound'=>DB::table(self::TABLE)->where('node_id',$node)->value('set_id'),'choices'=>$choices];
    }

    public function bind(int $node,int $expected,int $setId,int $revision,int $admin): array
    {
        $registry = app(MachineFailoverServiceRegistry::class);
        return $registry->locked(fn () => DB::transaction(function () use ($node,$expected,$setId,$revision,$admin,$registry) {
            $registry->actor($admin);
            Server::query()->lockForUpdate()->findOrFail($node);
            if (Schema::hasTable(\App\Services\Node\NodeAddressSource::TABLE)
                && DB::table(\App\Services\Node\NodeAddressSource::TABLE)->where('node_id',$node)->exists()) {
                throw new CloudException('config_changed');
            }
            $view = $this->choices($node);
            if ((int)$view['bound'] !== $expected) throw new CloudException('config_changed');
            $query = DB::table(self::TABLE)->where('node_id',$node);
            if (!$setId) $query->delete();
            else {
                $set = collect($view['choices'])->firstWhere('id',$setId);
                if (!$set || $set['revision'] !== $revision) throw new CloudException('config_changed');
                DB::table(self::TABLE)->updateOrInsert(['node_id'=>$node],['set_id'=>$setId,'hostname'=>$set['hostname'],'admin_id'=>$admin]);
            }
            return $this->choices($node);
        }));
    }
}
