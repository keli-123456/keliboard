<?php

namespace App\Services\Node;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Services\ServerMachine\Cloud\MachineEntryDomainNodes as Domains;
use App\Services\ServerMachine\MachineAddressInventory;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class NodeAddressSource
{
    public const TABLE = 'v2_node_report_address';
    public const CUSTOM = ['mode'=>'custom'];

    public static function current(int $node): array
    {
        if (!$node) return self::CUSTOM;
        if (Schema::hasTable(self::TABLE) && ($r = DB::table(self::TABLE)->useWritePdo()->where('node_id',$node)->first())) {
            return ['mode'=>'report','machine_id'=>(int)$r->machine_id,'installation_id'=>$r->installation_id,'family'=>$r->family];
        }
        $set = Schema::hasTable(Domains::TABLE) ? DB::table(Domains::TABLE)->useWritePdo()->where('node_id',$node)->value('set_id') : null;
        return $set ? ['mode'=>'service','set_id'=>(int)$set] : self::CUSTOM;
    }

    public static function canonical(array $draft): array
    {
        return match ($draft['mode'] ?? null) {
            'custom' => self::CUSTOM,
            'service' => ['mode'=>'service','set_id'=>(int)($draft['set_id'] ?? 0)],
            'report' => ['mode'=>'report','machine_id'=>(int)($draft['machine_id'] ?? 0),
                'installation_id'=>$draft['installation_id'] ?? '', 'family'=>$draft['family'] ?? ''],
            default => abort(422,'未知的节点地址来源'),
        };
    }

    private static function reports(array $machineIds): array
    {
        if (!$machineIds) return [];
        $machines = ServerMachine::query()->whereIn('id',array_unique($machineIds))->where('is_active',true)->get(['id','token']);
        return app(MachineAddressInventory::class)->snapshots($machines);
    }

    private static function address(array $rows, string $install, string $family): ?string
    {
        $r = $rows[$install] ?? [];
        if (!NodeReportSource::installation($install) || ($r['installation_id'] ?? null) !== $install
            || !in_array($family,['ipv4','ipv6'],true) || ($r['at'] ?? 0) < now()->timestamp - 86400) return null;
        $ip = MachineEntryProbe::publicIp($r['reported_public']['public_'.$family] ?? null);
        return $ip && str_contains($ip,':') === ($family === 'ipv6') ? $ip : null;
    }

    public static function options(int $node, int $machine): array
    {
        $domains = app(Domains::class)->choices($node);
        $rows = self::reports($machine ? [$machine] : [])[$machine] ?? [];
        $ips = [];
        foreach (array_keys($rows) as $id) foreach (['ipv4','ipv6'] as $family) {
            if ($ip = self::address($rows,(string)$id,$family)) {
                $ips[] = ['installation_id'=>(string)$id,'family'=>$family,'ip'=>$ip,'reported_at'=>$rows[$id]['at']];
            }
        }
        $source = self::current($node);
        return ['source'=>$source,'expected'=>self::fingerprint($source),'choices'=>$domains['choices'],'reports'=>$ips,
            'cf_entry'=>NodeCloudflare::view($node),
            'cf_credentials'=>Schema::hasTable(NodeCloudflare::TABLE)
                ? \App\Models\MachineDnsCredential::where('provider','cloudflare')->orderBy('id')->get(['id','name']) : null];
    }

    public static function fingerprint(array $source): string
    {
        return hash('sha256',json_encode(self::canonical($source),JSON_THROW_ON_ERROR));
    }

    /** Caller holds the node row and, for domain changes, the failover configuration lock. */
    public static function apply(Server $node, array $draft, int $actor): void
    {
        abort_unless(Schema::hasTable(self::TABLE) && Schema::hasTable(Domains::TABLE),503,'节点地址来源迁移尚未就绪');
        $src = self::canonical($draft);
        $id = (int)$node->id;
        $report = DB::table(self::TABLE)->where('node_id',$id);
        $domain = DB::table(Domains::TABLE)->where('node_id',$id);
        if ($src['mode'] !== 'custom' && Schema::hasTable(\App\Services\RiskCenter\Ipv4Observation::B)) {
            abort_if(DB::table(\App\Services\RiskCenter\Ipv4Observation::B)->where('node_id',$id)->exists(),422,'观察节点使用独立验收的 IPv4 地址');
        }
        if ($src['mode'] === 'service') {
            $choice = collect(app(Domains::class)->choices($id)['choices'])->firstWhere('id',$src['set_id']);
            abort_unless($choice && isset($draft['revision']) && (int)$choice['revision'] === (int)$draft['revision'],409,'托管记录集已变化，请重新选择');
            $domain->updateOrInsert(['node_id'=>$id],['set_id'=>$src['set_id'],'hostname'=>$choice['hostname'],'admin_id'=>$actor]);
            $report->delete();
        } elseif ($src['mode'] === 'report') {
            $mid = $src['machine_id'];
            abort_unless($mid && (int)$node->machine_id === $mid && self::address(self::reports([$mid])[$mid] ?? [],$src['installation_id'],$src['family']),
                422,'所选机器没有该 Agent 的有效公网地址');
            unset($src['mode']);
            $report->updateOrInsert(['node_id'=>$id],$src);
            $domain->delete();
        } else {
            $report->delete();
            $domain->delete();
        }
    }

    public static function project(array $servers): array
    {
        if (!$servers || !Schema::hasTable(self::TABLE)) return $servers;
        $bindings = DB::table(self::TABLE)->useWritePdo()->whereIn('node_id',array_column($servers,'id'))->get()->keyBy('node_id');
        if ($bindings->isEmpty()) return $servers;
        $reports = self::reports($bindings->pluck('machine_id')->all());
        $out = [];
        foreach ($servers as $s) {
            if ($b = $bindings->get($s['id'])) {
                if ((int)($s['machine_id'] ?? 0) !== (int)$b->machine_id
                    || !($ip = self::address($reports[$b->machine_id] ?? [],$b->installation_id,$b->family))) continue;
                $s['host'] = $ip;
                if (isset($s['cache_key'])) $s['cache_key'] .= ':report:'.hash('sha256',$ip);
            }
            $out[] = $s;
        }
        return $out;
    }
}
