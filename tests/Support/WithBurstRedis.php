<?php

namespace Tests\Support;

use Illuminate\Cache\CacheManager;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Cache;

trait WithBurstRedis
{
    private function withBurstRedis(callable $run): void
    {
        $binary = getenv('KELI_BURST_REDIS_SERVER');
        if (!$binary || !extension_loaded('redis')) $this->markTestSkipped('Requires phpredis and an isolated Redis executable.');
        $reservation = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) explode(':', stream_socket_get_name($reservation, false))[1];
        $dir = sys_get_temp_dir().'/ua-burst-'.bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        $password = bin2hex(random_bytes(20));
        fclose($reservation);
        $proc = proc_open([$binary, '--bind', '127.0.0.1', '--port', (string) $port, '--save', '', '--appendonly', 'no',
            '--requirepass', $password, '--dir', $dir], [1 => ['file', $dir.'/out', 'w'], 2 => ['file', $dir.'/err', 'w']], $pipes, $dir);
        try {
            $client = new \Redis();
            $ready = false;
            for ($i = 0; $i < 100 && proc_get_status($proc)['running']; ++$i) {
                try {
                    if (@$client->connect('127.0.0.1', $port, 0.1) && $client->auth($password)) { $ready = true; break; }
                } catch (\RedisException) {}
                usleep(30000);
            }
            self::assertTrue($ready, 'Disposable Redis failed to start.');
            app()->instance('redis', new RedisManager(app(), 'phpredis', ['burst-test' => [
                'host' => '127.0.0.1', 'port' => $port, 'password' => $password, 'timeout' => 1,
            ]]));
            config(['cache.default' => 'array', 'cache.stores.array' => ['driver' => 'array'],
                'cache.prefix' => 'ua-test:', 'cache.stores.redis' => ['driver' => 'redis', 'connection' => 'burst-test']]);
            Cache::swap(new CacheManager(app()));
            $run($client, $port, $password);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            foreach (glob($dir.'/*') as $file) unlink($file);
            rmdir($dir);
        }
    }
}
