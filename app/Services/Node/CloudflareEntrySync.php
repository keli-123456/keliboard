<?php

declare(strict_types=1);
namespace App\Services\Node;

use App\Models\MachineDnsCredential;
use App\Models\Server;
use App\Services\ServerMachine\Cloud\MachineEntryDomainNodes;
use App\Services\ServerMachine\Cloud\MachineFailoverDnsRegistry;
use App\Services\ServerMachine\Cloud\MachineIntentJson;
use App\Services\ServerMachine\Dns\CloudflareEntryClient;
use App\Services\ServerMachine\Dns\DnsException;
use App\Services\ServerMachine\Dns\DnsRequestFailure;
use Illuminate\Support\Facades\DB;

final class CloudflareEntrySync
{
    public function __construct(private CloudflareEntryClient $client, private CloudflareWsProbe $probe) {}

    public function sync(int $id): void
    {
        $lease = time()+300;
        if (!DB::table(NodeCloudflare::TABLE)->where('id',$id)->where('lease_until','<=',time())
            ->where('due_at','<=',time())->update(['lease_until'=>$lease])) return;
        $entry = DB::table(NodeCloudflare::TABLE)->useWritePdo()->where('id',$id)->first();
        $delay = 60;
        try {
            $cfg = json_decode($entry->config,true,flags:JSON_THROW_ON_ERROR);
            $entry->zone = $cfg['zone_id'];
            $entry->ref = 'keli_ws_'.$entry->marker;
            $entry->journal = json_decode($entry->receipts ?? '{}',true,flags:JSON_THROW_ON_ERROR);
            $lock = MachineFailoverDnsRegistry::credentialLock((int)$entry->credential_id,300);
            if (!$lock->get()) return;
            try {
                $this->advance($entry,$cfg);
            } finally {
                $lock->release();
            }
        } catch (\Throwable $e) {
            $reason = $e instanceof DnsException && preg_match('/^[a-z_]{1,60}$/D',$e->getMessage())
                ? $e->getMessage() : 'sync_error';
            $delay = $e instanceof DnsRequestFailure ? max(60,$e->retryAfterSeconds) : 120;
            $failure = ['state'=>$reason];
            if (in_array($reason, ['zone_mismatch','rule_conflict','dns_conflict','ssl_required','websockets_required',
                'node_changed','outcome_unknown','origin_tls_failed','ws_failed','tls_failed','edge_pending'], true)) {
                $failure['verified_at'] = null;
            }
            DB::table(NodeCloudflare::TABLE)->where('id',$id)->where('lease_until',$lease)->update($failure);
        } finally {
            DB::table(NodeCloudflare::TABLE)->where('id',$id)->where('lease_until',$lease)
                ->update(['lease_until'=>0,'due_at'=>time()+$delay]);
        }
    }

    private function desired(object $entry): array
    {
        $node = Server::find($entry->node_id);
        if (!$node || !$node->enabled) throw new DnsException('node_inactive');
        $values = $node->only(['id','type','port','server_port','host','machine_id','protocol_settings']);
        $origin = NodeAddressSource::project(MachineEntryDomainNodes::forSubscription([$values]));
        $target = NodeCloudflare::target($origin[0]['host'] ?? '',$entry->hostname);
        if (!$target) throw new DnsException('origin_unavailable');
        $path = NodeCloudflare::wsPath($values);
        if ($path === null) throw new DnsException('node_changed');
        return [
            'dns'=>$target+['name'=>$entry->hostname,'comment'=>$entry->ref,'proxied'=>true,'ttl'=>1],
            'rule'=>['ref'=>$entry->ref,'description'=>'Keli WS '.$entry->hostname,'action'=>'route','enabled'=>true,
                'expression'=>'(http.host eq "'.$entry->hostname.'" and http.request.uri.path eq "'.$path.'")',
                'action_parameters'=>['origin'=>['port'=>(int)$node->server_port]]],
            'path'=>$path,
        ];
    }

    private function advance(object $entry, array $cfg): void
    {
        $retire = !$entry->node_id || !$entry->enabled;
        $desired = $retire ? [] : $this->desired($entry);
        if ($retire && !$entry->journal) {
            $this->leased($entry)->delete();
            return;
        }
        // Check the selected source every minute; unchanged healthy entries need no API poll each minute.
        if (!$retire && $entry->state === 'active' && $entry->verified_at > time()-900
            && !isset($entry->journal['pending'])
            && MachineIntentJson::same($entry->journal['dns']['body'] ?? null, $desired['dns'])
            && MachineIntentJson::same($entry->journal['rule']['body'] ?? null, $desired['rule'])) return;
        $credential = MachineDnsCredential::whereKey($entry->credential_id)->where('provider','cloudflare')->firstOrFail();
        $this->client->checkZone($credential,$cfg,$retire);
        $order = $retire ? ['dns','rule'] : ['rule','dns'];
        $remote = [];
        // Inspect both resources before touching either. A missing receipt is never permission to adopt.
        foreach ($order as $kind) {
            if ($retire && !isset($entry->journal[$kind]) && ($entry->journal['pending']['kind'] ?? '') !== $kind) continue;
            $actual = $this->client->$kind($credential,$entry);
            $this->matchReceipt($entry,$kind,$actual);
            $remote[$kind] = $actual;
        }
        foreach ($remote as $kind=>$actual) {
            $want = $desired[$kind] ?? null;
            if (MachineIntentJson::same($actual['body'] ?? null, $want)) continue;
            // Write-ahead intent: after timeout or process death only a matching read-back can advance.
            $entry->journal['pending'] = ['kind'=>$kind,'body'=>$want];
            if ($kind === 'rule' && $want && $entry->ruleset) $entry->journal['pending']['set'] = $entry->ruleset;
            $this->record($entry);
            try {
                $this->client->change($credential,$entry,$kind,$actual,$want);
            } catch (DnsException $e) {
                if (in_array($e->getMessage(),['provider_forbidden','provider_rate_limited'],true)) {
                    unset($entry->journal['pending']);
                    $this->record($entry);
                }
                throw $e;
            }
            $this->matchReceipt($entry,$kind,$this->client->$kind($credential,$entry));
        }
        if ($retire) {
            if (!$entry->journal) $this->leased($entry)->delete();
            return;
        }
        if ($this->desired($entry) !== $desired) throw new DnsException('node_changed');
        $this->probe->verify($entry->hostname,$desired['path']);
        $this->leased($entry)->update(['state'=>'active','verified_at'=>time()]);
    }

    private function leased(object $entry): \Illuminate\Database\Query\Builder
    {
        return DB::table(NodeCloudflare::TABLE)->where('id',$entry->id)->where('node_id',$entry->node_id)
            ->where('lease_until',$entry->lease_until)->where('lease_until','>',time()+15);
    }

    private function record(object $entry): void
    {
        if ($this->leased($entry)->update(['receipts'=>json_encode($entry->journal,JSON_THROW_ON_ERROR)]) !== 1) {
            throw new DnsException('node_changed');
        }
    }

    private function matchReceipt(object $entry, string $kind, ?array $actual): void
    {
        $old = $entry->journal[$kind] ?? null;
        $pending = $entry->journal['pending'] ?? null;
        if (($pending['kind'] ?? null) !== $kind) {
            if (!MachineIntentJson::same($actual, $old)) throw new DnsException($kind.'_conflict');
            return;
        }
        if (!MachineIntentJson::same($actual['body'] ?? null, $pending['body'])
            || (isset($pending['set']) && ($actual['set'] ?? null) !== $pending['set'])
            || ($actual && $old && ($actual['id'] !== $old['id'] || ($actual['set'] ?? null) !== ($old['set'] ?? null)))) {
            throw new DnsException('outcome_unknown');
        }
        unset($entry->journal['pending'],$entry->journal[$kind]);
        if ($actual) $entry->journal[$kind] = $actual;
        $this->record($entry);
    }
}
