<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class CloudEgressTransport
{
    private const HOSTS = ['linode'=>'api.linode.com', 'digitalocean'=>'api.digitalocean.com', 'vultr'=>'api.vultr.com'];
    private const PROBE = 'https://api64.ipify.org?format=json';

    public function __construct(private CloudEgressSettings $settings) {}

    public function account(MachineCloudAccount $account, string $method, string $url, array $data = [], array $headers = [], int $timeout = 5): Response
    {
        $host = self::HOSTS[$account->provider] ?? null;
        if (!$host || !str_starts_with($url, 'https://'.$host.'/') || array_diff(array_keys($data), ['query','json'])
            || array_diff(array_keys($headers), ['X-Filter'])) throw new CloudException('invalid_provider_origin');
        $headers['Authorization'] = 'Bearer '.$account->credentials['api_token'];
        $mode = 'direct';
        return $this->send($this->settings->read(true), $method, $url, $data, $headers, $timeout, $mode);
    }

    public function probe(array $config): array
    {
        $mode = $config['enabled'] ? 'proxy' : 'direct';
        try {
            $r = $this->send($config, 'GET', self::PROBE, [], [], 5, $mode);
            $ip = $r->ok() && strlen($r->body()) <= 1024 ? $r->json('ip') : null;
            if (is_string($ip) && CloudEgressSettings::publicIp($ip)) return ['mode'=>$mode, 'ip'=>$ip, 'ok'=>true];
        } catch (\Throwable) {
            // Proxy URLs, credentials and upstream response bodies must not enter the UI or logs.
        }
        return ['mode'=>$mode, 'ip'=>null, 'ok'=>false];
    }

    private function send(array $config, string $method, string $url, array $data, array $headers, int $timeout, string &$mode): Response
    {
        $read = $method === 'GET';
        $request = function (array $network) use ($read, $headers, $data, $method, $url, $timeout) {
            if (!$read) {
                // Guzzle's curl handler otherwise retries a failed body rewind below Laravel's retry layer.
                $network['_curl_retries'] = 2;
                $network['curl'][CURLOPT_FRESH_CONNECT] = true;
            }
            return Http::withHeaders($headers)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout($timeout)
                ->withOptions($network)->send($method, $url, $data);
        };
        $mode = $config['enabled'] ? 'proxy' : 'direct';
        if ($config['enabled']) {
            $network = $this->proxy($config);
            if ($network !== null) {
                try {
                    $response = $request($network);
                    if ($response->status() !== 407) return $response;
                } catch (ConnectionException $e) {
                    if (!$this->proxyUnavailable($e)) throw new CloudException('egress_connection_failed');
                }
            }
            if (!$read || !$config['fallback']) throw new CloudException('egress_connection_failed');
            $mode = 'direct_fallback';
        }
        return $request(['proxy'=>'']);
    }

    private function proxyUnavailable(ConnectionException $e): bool
    {
        for ($cause = $e; $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof \GuzzleHttp\Exception\ConnectException || $cause instanceof \GuzzleHttp\Exception\RequestException) {
                $ctx = $cause->getHandlerContext();
                return in_array($ctx['errno'] ?? null, [5,7,28,97], true) || ($ctx['http_connectcode'] ?? 0) === 407
                    || preg_match('/CONNECT tunnel failed(?:,| with) response 407/i', $ctx['error'] ?? '');
            }
        }
        return false;
    }

    private function proxy(array $c): ?array
    {
        $host = $c['host'];
        if (!CloudEgressSettings::validHost($host)) throw new CloudException('egress_invalid_host');
        $scheme = match ($c['scheme']) { 'socks5'=>'socks5h', 'http'=>'http', 'https'=>'https', default=>throw new CloudException('egress_invalid_host') };
        $curl = [CURLOPT_NOPROXY=>'', CURLOPT_PROXYUSERNAME=>$c['username'], CURLOPT_PROXYPASSWORD=>$c['password']];
        if ($scheme === 'https') {
            $curl[CURLOPT_PROXY_SSL_VERIFYHOST] = 2;
            $curl[CURLOPT_PROXY_SSL_VERIFYPEER] = true;
        }
        if (!filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = dns_get_record($host, DNS_A | DNS_AAAA);
            $addresses = [];
            foreach ($ips ?: [] as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if ($ip === null) continue;
                if (!CloudEgressSettings::publicIp($ip)) throw new CloudException('egress_invalid_host');
                $addresses[] = str_contains($ip, ':') ? '['.$ip.']' : $ip;
            }
            if (!$addresses) return null;
            // Pin the checked proxy IP while retaining the hostname for HTTPS certificate verification.
            $curl[CURLOPT_RESOLVE] = [$host.':'.$c['port'].':'.$addresses[0]];
        } elseif (str_contains($host, ':')) {
            $host = '['.$host.']';
        }
        return ['proxy'=>$scheme.'://'.$host.':'.$c['port'], 'curl'=>$curl, 'verify'=>true];
    }
}
