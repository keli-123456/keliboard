<?php

declare(strict_types=1);
namespace App\Services\Node;

use App\Services\ServerMachine\Dns\DnsException;
use App\Services\ServerMachine\MachineEntryProbe;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\IpUtils;

class CloudflareWsProbe
{
    private function edge(string $host): string
    {
        $ranges = Cache::remember('node-cf-edge-networks:v1', 3600, static function () {
            $response = Http::withoutRedirecting()->connectTimeout(3)->timeout(5)->get('https://api.cloudflare.com/client/v4/ips');
            $ranges = $response->json('result.ipv4_cidrs');
            if (!$response->successful() || !is_array($ranges) || !$ranges) throw new DnsException('edge_pending');
            return $ranges;
        });
        foreach (@gethostbynamel($host) ?: [] as $ip) {
            if (MachineEntryProbe::publicIp($ip) && IpUtils::checkIp($ip, $ranges)) return $ip;
        }
        throw new DnsException('edge_pending');
    }

    public function verify(string $host, string $path): void
    {
        // Pin the checked Cloudflare address. Never dial the configured origin, follow redirects or send credentials.
        $ip = $this->edge($host);
        $ctx = stream_context_create(['ssl'=>['peer_name'=>$host,'verify_peer'=>true,'verify_peer_name'=>true,'SNI_enabled'=>true]]);
        $socket = @stream_socket_client("tls://$ip:443", $errno, $err, 5, STREAM_CLIENT_CONNECT, $ctx);
        if (!$socket) throw new DnsException('tls_failed');
        try {
            stream_set_timeout($socket, 4);
            $key = base64_encode(random_bytes(16));
            $request = "GET $path HTTP/1.1\r\nHost: $host\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: $key\r\n\r\n";
            if (fwrite($socket,$request) !== strlen($request)) throw new DnsException('ws_failed');
            $reply = '';
            $end = microtime(true)+5;
            while (strlen($reply)<16384 && microtime(true)<$end && ($line = fgets($socket,4096)) !== false) {
                $reply .= $line;
                if ($line === "\r\n") break;
            }
            self::checkReply($reply,$key);
        } finally {
            fclose($socket);
        }
    }

    public static function checkReply(string $reply, string $key): void
    {
        $accept = base64_encode(sha1($key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11',true));
        if (preg_match('~^HTTP/1\.1 52[56]\b~', $reply)) throw new DnsException('origin_tls_failed');
        if (!str_ends_with($reply,"\r\n\r\n") || !preg_match('~^HTTP/1\.1 101\b~',$reply)
            || !preg_match('/^Upgrade:\h*websocket\h*\r$/mi',$reply)
            || !preg_match('/^Connection:[^\r\n]*\bupgrade\b/mi',$reply)
            || !preg_match('/^Sec-WebSocket-Accept:\h*(\S+)\h*\r$/mi',$reply,$m)
            || !hash_equals($accept,$m[1])) throw new DnsException('ws_failed');
    }
}
