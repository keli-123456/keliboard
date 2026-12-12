<?php

namespace App\Services\RiskCenter;

use App\Models\User;
use App\Support\AbstractProtocol;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;

final class ObservationDelivery
{
    public static function supportsRenderer(string $class): bool
    {
        return $class === 'App\\Protocols\\'.class_basename($class)
            && in_array(class_basename($class), ['Clash','ClashMeta','Stash','Shadowsocks','KeliCore','SingBox',
                'General','Shadowrocket','QuantumultX','Loon','Surfboard','Surge'], true);
    }

    public static function rendered(Request $request, User $user, $renderer, $response, array $offers): void
    {
        if (!$renderer instanceof AbstractProtocol || !$response instanceof Response) return;
        $matched = array_filter($renderer->observationNodes(),fn ($r,$n) => ($offers[$n] ?? null) === $r, ARRAY_FILTER_USE_BOTH);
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
            foreach ($offers as $offer) {
                if (!isset($hosts[$offer['ip']])) continue;
                $key = ['round_id'=>$offer['id'],'user_id'=>$user];
                DB::table(Ipv4Observation::D)->insertOrIgnore($key + ['first_at'=>$at]);
                DB::table(Ipv4Observation::D)->where($key)->where('first_at','>',$at)->update(['first_at'=>$at]);
            }
        } catch (\Throwable) { logger()->warning('observation_delivery_unconfirmed'); }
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
