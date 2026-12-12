<?php

declare(strict_types=1);

namespace App\Services\Node;

use App\Models\MachineDnsCredential;
use App\Models\Server;
use App\Services\RiskCenter\Ipv4Observation;
use App\Services\ServerMachine\Cloud\MachineIntentJson;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class NodeCloudflare
{
    public const TABLE = 'v2_node_cf_entry';

    private static function find(int $id): ?object
    {
        return $id && Schema::hasTable(self::TABLE)
            ? DB::table(self::TABLE)->useWritePdo()->where('node_id', $id)->first() : null;
    }

    public static function settings(int $id): ?array
    {
        $row = self::find($id);
        return $row?->enabled ? json_decode($row->config, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    public static function view(int $id): ?array
    {
        $row = self::find($id);
        if (!$row) return null;
        return ['config'=>json_decode($row->config, true, flags: JSON_THROW_ON_ERROR),
            'enabled'=>(bool)$row->enabled, 'state'=>$row->state, 'verified_at'=>$row->verified_at];
    }

    public static function hostname(array $cfg): string
    {
        return $cfg['label'].'.'.$cfg['zone_name'];
    }

    /** The token and runtime receipts never become part of a node or its config history. */
    public static function propose(array $node, array $input): array
    {
        if (!isset($input['cf_entry']) && !isset($node['cf_entry'])) return $node;
        abort_unless(Schema::hasTable(self::TABLE), 503, '请先完成 Cloudflare 入口迁移');
        if (isset($input['cf_entry'])) {
            $draft = $input['cf_entry'];
            abort_unless(($draft['confirmed'] ?? null) === true && is_bool($draft['enabled'] ?? null), 422, '请确认入口托管变更');
            if (!$draft['enabled']) {
                unset($node['cf_entry']);
                return $node;
            }
            $cfg = [
                'credential_id'=>(int)$draft['credential_id'], 'zone_id'=>$draft['zone_id'],
                'zone_name'=>strtolower($draft['zone_name']), 'label'=>strtolower($draft['label']),
            ];
            abort_unless(self::validDomain(self::hostname($cfg)) && self::validDomain($cfg['zone_name'])
                && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $cfg['label']), 422, '入口子域名无效');
            abort_if(isset($node['cf_entry']) && !MachineIntentJson::same($node['cf_entry'], $cfg), 409, '更换入口前请先关闭并等待原入口清理');
            $node['cf_entry'] = $cfg;
        }
        abort_unless(self::wsPath($node) !== null,
            422, 'Cloudflare 入口需要 Trojan + WS、客户端端口 443、有效服务端口和固定 WS 路径');
        if (($node['address_source']['mode'] ?? 'custom') === 'custom') {
            abort_unless(self::target((string)$node['host'], self::hostname($node['cf_entry'])), 422, '请使用不同于入口的回源域名或公网 IP');
        }
        return $node;
    }

    public static function wsPath(array $node): ?string
    {
        $path = data_get($node, 'protocol_settings.network_settings.path');
        return ($node['type'] ?? null) === 'trojan' && data_get($node, 'protocol_settings.network') === 'ws'
            && (string)($node['port'] ?? '') === '443' && ($node['server_port'] ?? 0) >= 1 && $node['server_port'] <= 65535
            && is_string($path) && preg_match('~^/[A-Za-z0-9_./-]{0,254}$~D', $path) && !str_contains($path, '..')
            ? $path : null;
    }

    private static function validDomain(string $name): bool
    {
        return strlen($name) <= 253 && str_contains($name, '.') && preg_match('/\.[a-z][a-z0-9-]+$/D', $name)
            && filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    public static function target(string $origin, string $entry): ?array
    {
        if ($ip = MachineEntryProbe::publicIp($origin)) {
            return ['type'=>str_contains($ip, ':') ? 'AAAA' : 'A', 'content'=>$ip];
        }
        $name = strtolower(rtrim($origin, '.'));
        return self::validDomain($name) && $name !== $entry ? ['type'=>'CNAME', 'content'=>$name] : null;
    }

    public static function save(Server $server, array $after, int $admin): void
    {
        $row = DB::table(self::TABLE)->where('node_id', $server->id)->lockForUpdate()->first();
        abort_if($row && (!$row->enabled || $row->lease_until > time()), 409, '入口正在同步或撤回，请稍后保存');
        $cfg = $after['cf_entry'] ?? null;
        $patch = ['admin_id'=>$admin, 'enabled'=>(bool)$cfg, 'state'=>$cfg ? 'pending' : 'withdrawing',
            'due_at'=>0, 'verified_at'=>null];
        if ($cfg) {
            $host = self::hostname($cfg);
            abort_if(Schema::hasTable(Ipv4Observation::B) && DB::table(Ipv4Observation::B)->where('node_id',$server->id)->exists(),
                422, '观察节点仅支持独立 IPv4 直连');
            abort_unless($admin && MachineDnsCredential::whereKey($cfg['credential_id'])->where('provider','cloudflare')->exists(),
                422, 'Cloudflare 凭证不可用');
            foreach (['v2_machine_dns_binding'=>'hostname','v2_machine_failover_dns_set'=>'hostname',
                'v2_machine_owned_dns'=>'hostname','v2_machine_failover_policy'=>'dns_hostname'] as $table=>$field) {
                abort_if(Schema::hasTable($table) && DB::table($table)->where($field,$host)->exists(), 409, '入口域名已被其他服务使用');
            }
            abort_if(DB::table(self::TABLE)->where('hostname',$host)->where('id','!=',$row->id ?? 0)->exists(),409,'该入口已由其他节点托管');
            $patch += ['hostname'=>$host,'credential_id'=>$cfg['credential_id'],'config'=>json_encode($cfg, JSON_THROW_ON_ERROR)];
        }
        if ($row) DB::table(self::TABLE)->where('id',$row->id)->update($patch);
        elseif ($cfg) DB::table(self::TABLE)->insert($patch+['node_id'=>$server->id,'marker'=>bin2hex(random_bytes(16))]);
    }

    public static function project(array $servers): array
    {
        if (!$servers || !Schema::hasTable(self::TABLE)) return $servers;
        $entries = DB::table(self::TABLE)->useWritePdo()->whereIn('node_id',array_column($servers,'id'))->where('enabled',true)
            ->get(['node_id','hostname','verified_at'])->keyBy('node_id');
        if ($entries->isEmpty()) return $servers;
        $output = [];
        foreach ($servers as $s) {
            if ($e = $entries->get($s['id'])) {
                // Never fall back to publishing a protected origin while waiting for verification.
                if (!$e->verified_at || self::wsPath($s) === null) continue;
                $s['host'] = $e->hostname;
                $s['protocol_settings']['server_name'] = $e->hostname;
                $network = $s['protocol_settings']['network_settings'];
                $headers = is_array($network['headers'] ?? null) ? $network['headers'] : [];
                $network['headers'] = ['Host'=>$e->hostname] + array_filter($headers,
                    static fn ($key) => strtolower((string)$key) !== 'host', ARRAY_FILTER_USE_KEY);
                unset($network['host'], $network['Host']);
                $s['protocol_settings']['network_settings'] = $network;
                $s['protocol_settings']['allow_insecure'] = false;
                if (isset($s['cache_key'])) $s['cache_key'] .= ':cf:'.$e->hostname;
            }
            $output[] = $s;
        }
        return $output;
    }
}
