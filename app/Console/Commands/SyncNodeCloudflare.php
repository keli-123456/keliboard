<?php

namespace App\Console\Commands;

use App\Services\Node\CloudflareEntrySync;
use App\Services\Node\NodeCloudflare;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SyncNodeCloudflare extends Command
{
    protected $signature = 'nodes:sync-cloudflare';
    protected $description = 'Reconcile opted-in WebSocket entries and retire owned resources';

    public function handle(CloudflareEntrySync $worker): int
    {
        if (!Schema::hasTable(NodeCloudflare::TABLE)) return self::SUCCESS;
        $ids = DB::table(NodeCloudflare::TABLE)->where('due_at','<=',time())->where('lease_until','<=',time())
            ->orderBy('due_at')->orderBy('id')->limit(100)->pluck('id');
        $deadline = microtime(true)+45;
        foreach ($ids as $id) {
            $worker->sync((int)$id);
            if (microtime(true)>$deadline) break;
        }
        return self::SUCCESS;
    }
}
