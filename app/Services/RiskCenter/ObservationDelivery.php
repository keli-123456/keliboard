<?php

namespace App\Services\RiskCenter;

use App\Models\User;
use App\Services\ServerMachine\MachineRiskNodeSync;
use App\Support\AbstractProtocol;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;

final class ObservationDelivery
{
    /** Shared by the observation roster and account review. Aliases: delivery d, round r. */
    public static function reviewExpressions(): array
    {
        $delivery = 'COALESCE(d.renewed_at,d.first_at)';
        $verified = '(CASE WHEN d.renewed_at IS NULL THEN d.online_at ELSE d.renewed_online_at END)';
        $inWindow = "$delivery >= r.ready_at AND (r.fault_at IS NULL OR $delivery < r.fault_at)";
        $online = "$inWindow AND $verified > $delivery AND (r.fault_at IS NULL OR $verified < r.fault_at)";
        $valid = "r.evidence_issue IS NULL AND $inWindow";
        $fault = "$valid AND r.sealed_at IS NOT NULL AND r.fault_at IS NOT NULL";
        $normal = "$valid AND r.fault_at IS NULL AND r.healthy_through >= $delivery + ".Ipv4Observation::NORMAL_SECONDS;
        return compact('delivery', 'verified', 'online', 'fault', 'normal');
    }

    public static function supportsRenderer(string $class): bool
    {
        return $class === 'App\\Protocols\\'.class_basename($class)
            && in_array(class_basename($class), ['Clash','ClashMeta','Stash','Shadowsocks','KeliCore','SingBox',
                'General','Shadowrocket','QuantumultX','Loon','Surfboard','Surge'], true);
    }

    public static function rendered(Request $request, User $user, $renderer, $response, array $offers): void
    {
        if (!$renderer instanceof AbstractProtocol || !$response instanceof Response) return;
        $nodes = $renderer->observationNodes();
        $matched = array_filter($offers,fn ($offer,$node) => isset($offer['ready_at'])
            && ($nodes[$node] ?? null) === ['id'=>$offer['id'],'ip'=>$offer['ip']], ARRAY_FILTER_USE_BOTH);
        if ($matched) {
            $response->setPrivate()->headers->set('Cache-Control','private, no-store');
            $request->attributes->set('observation.output', [$response,class_basename($renderer),(int)$user->id,$matched]);
        }
    }

    public static function finish(RequestHandled $event): void
    {
        $packet = $event->request->attributes->get('observation.output');
        if (!$packet) return;
        $event->request->attributes->remove('observation.output');
        [$response,$format,$user,$offers] = $packet;
        if ($response !== $event->response || $response->getStatusCode() !== 200 || !$event->request->isMethod('GET')) return;
        $at = now()->timestamp;
        try {
            $hosts = self::hosts($format,(string)$response->getContent());
        } catch (\Throwable) {
            foreach ($offers as $offer) self::unconfirmed($offer);
            return;
        }
        foreach ($offers as $node=>$offer) {
            if (!isset($hosts[$offer['ip']])) continue;
            try {
                DB::transaction(function () use ($node,$offer,$user,$at) {
                    $round = self::openRound((int)$node,$at)->where('r.id',$offer['id'])->where('r.ip',$offer['ip'])
                        ->where('r.ready_at',$offer['ready_at'])
                        ->lockForUpdate()->first(['r.id','r.seed']);
                    if (!$round || !Ipv4Observation::selected($round->seed,$user)) return;
                    $key = ['round_id'=>$round->id,'user_id'=>$user];
                    $delivery = DB::table(Ipv4Observation::D)->where($key);
                    $old = $delivery->first(['first_at','renewed_at']);
                    if ($old === null) DB::table(Ipv4Observation::D)->insert($key + ['first_at'=>$at]);
                    elseif (($old->renewed_at ?? $old->first_at) < $offer['ready_at']) {
                        // Keep the original receipt, but only the new window can support a new association.
                        $delivery->update(['renewed_at'=>$at,'renewed_online_at'=>null]);
                    } elseif (($old->renewed_at ?? $old->first_at) > $at) {
                        $delivery->update([($old->renewed_at ? 'renewed_at' : 'first_at')=>$at]);
                    }
                },3);
            } catch (\Throwable) { self::unconfirmed($offer); }
        }
    }

    private static function unconfirmed(array $offer): void
    {
        try {
            DB::table(Ipv4Observation::R)->where('id',$offer['id'])->where('ready_at',$offer['ready_at'])
                ->whereNull('ended_at')->whereNull('sealed_at')->whereNull('evidence_issue')
                ->update(['evidence_issue'=>'delivery_unconfirmed']);
        } catch (\Throwable) {
            logger()->warning('observation_delivery_unconfirmed',['round'=>$offer['id']]);
        }
    }

    private static function openRound(int $node, int $at)
    {
        return DB::table(Ipv4Observation::B.' as b')->useWritePdo()
            ->join(Ipv4Observation::R.' as r','r.id','=','b.round_id')->whereColumn('r.observer_id','b.id')
            ->where('b.node_id',$node)->where('b.enabled',true)->where('b.state','healthy')->where('b.valid_until','>=',$at)
            ->where('r.ready_at','<=',$at)->whereNull('r.sealed_at')->whereNull('r.ended_at')->whereNull('r.evidence_issue');
    }

    /** Only the already authenticated and intersected online proof, never a connection-start inference. */
    public static function online(int $machine, int $node, string $installation, array $applied, int $received): void
    {
        if (!MachineRiskNodeSync::validReceipt($applied,$received) || $applied['sampled_at'] > $received || empty($applied['users'])) return;
        try {
            if (!Ipv4Observation::supported() || !DB::table(Ipv4Observation::B)->useWritePdo()->where('node_id',$node)
                ->where('enabled',true)->exists() || !Ipv4Observation::auditReady()) return;
            DB::transaction(function () use ($machine,$node,$installation,$applied,$received) {
                $round = self::openRound($node,$received)->where('b.machine_id',$machine)->where('r.installation_id',$installation)
                    ->lockForUpdate()->first(['r.id','r.ready_at']);
                if (!$round) return;
                $deliveries = DB::table(Ipv4Observation::D)->where('round_id',$round->id)->whereIn('user_id',$applied['users']);
                (clone $deliveries)->whereNull('renewed_at')->where('first_at','>=',$round->ready_at)
                    ->where('first_at','<',$applied['sampled_at'])->whereNull('online_at')->update(['online_at'=>$received]);
                $deliveries->where('renewed_at','>=',$round->ready_at)->where('renewed_at','<',$applied['sampled_at'])
                    ->whereNull('renewed_online_at')->update(['renewed_online_at'=>$received]);
            },3);
        } catch (\Throwable) {
            logger()->warning('observation_online_unconfirmed');
        }
    }

    /** Read endpoint fields, never comments, SNI, rules or a string appearing elsewhere in a profile. */
    public static function hosts(string $format, string $body): array
    {
        $ips = [];
        $add = static function ($host) use (&$ips) {
            if (is_string($host) && filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)) $ips[$host] = true;
        };
        if (in_array($format,['Clash','ClashMeta','Stash'],true)) {
            foreach (Yaml::parse($body)['proxies'] ?? [] as $node) $add($node['server'] ?? null);
        } elseif (in_array($format,['Shadowsocks','KeliCore','SingBox'],true)) {
            foreach (json_decode($body,true,512,JSON_THROW_ON_ERROR)[$format === 'Shadowsocks' ? 'servers' : 'outbounds'] ?? [] as $node) $add($node['server'] ?? null);
        } elseif (in_array($format,['General','Shadowrocket','QuantumultX','Loon','Surfboard','Surge'],true)) {
            if (in_array($format,['General','Shadowrocket','QuantumultX'],true)) $body = base64_decode($body,true) ?: '';
            $section = '';
            foreach (preg_split('/\r?\n/', $body) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#') continue;
                if ($line[0] === '[') { $section = strtolower($line); continue; }
                if ($format === 'QuantumultX') {
                    if (preg_match('/^[a-z0-9-]+\s*=\s*([\d.]+):\d+\s*,/i',$line,$m)) $add($m[1]);
                } elseif ($format === 'Loon' || in_array($format,['Surfboard','Surge'],true)) {
                    if (($format === 'Loon' || $section === '[proxy]') && preg_match('/^[^=]+?=\s*[a-z0-9-]+\s*,\s*([\d.]+)\s*,\s*\d+/i',$line,$m)) $add($m[1]);
                } elseif (preg_match('~^([a-z0-9]+)://([^?#]+)~i',$line,$m)) {
                    $add(parse_url($line,PHP_URL_HOST));
                    $packed = base64_decode(strtr($m[2],'-_','+/'),true);
                    if ($packed !== false && $m[1] === 'vmess' && str_starts_with($packed,'{')) $add(json_decode($packed,true)['add'] ?? null);
                    elseif ($packed !== false && in_array($m[1],['ss','socks','vmess','vless'],true)
                        && preg_match('/@([\d.]+):\d+$/D',$packed,$parts)) $add($parts[1]);
                }
            }
        }
        return $ips;
    }
}
