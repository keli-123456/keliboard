<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineDnsCredential;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Called under the service, hostname and credential locks, with an independently verified owner. */
final class MachineManagedDnsTtl
{
    public const PENDING = 'v2_failover_dns_ttl_pending';

    public static function assertSettled(int $set, ?string $record = null): void
    {
        if (Schema::hasTable(self::PENDING) && DB::table(self::PENDING)->useWritePdo()->where('set_id',$set)
            ->when($record !== null, fn ($q) => $q->where('record_id',$record))->exists())
            throw new CloudException('dns_ttl_readback_unconfirmed');
    }

    public static function reconcile(DnsProviderClient $provider, MachineDnsCredential $credential, array $set,
        string $owner, string $id, string $family, string $address, string $remarkHash, int $oldTtl,
        string $wireMarker, callable $write, callable $receipt): void
    {
        if (DB::transactionLevel() !== 0 || !in_array($family,['A','AAAA'],true)) throw new CloudException('member_dns_unconfirmed');
        $inventory = $provider->inspectRecordSet($credential,$set);
        $records = array_column($inventory,null,'id');
        $before = $records[$id] ?? null;
        if (count($records) !== count($inventory) || !$before || $before['type'] !== $family || $before['hostname'] !== $set['hostname']
            || $before['line'] !== 'default' || $before['content'] !== $address || !hash_equals($remarkHash,hash('sha256',$before['marker']))
            || $before['locked'] || $before['proxied']) throw new CloudException('dns_ownership_changed');
        foreach ($records as $row) {
            if ($row['type'] === 'CNAME' || ($row['id'] !== $id && $row['type'] === $family && $row['line'] === 'default'
                && $row['content'] === $address)) throw new CloudException('dns_foreign_record');
        }
        $key = ['set_id'=>$set['id'],'record_id'=>$id];
        $table = DB::table(self::PENDING)->useWritePdo()->where($key);
        $expected = array_replace($before,['ttl'=>$set['ttl']]);
        $records[$id] = $expected;
        $digest = MachineFailoverHandoverEvidence::hash($records);
        $identity = MachineFailoverHandoverEvidence::hash([$owner,$key,$set['revision'],$credential->id,$credential->revision,
            $family,$address,$remarkHash,$oldTtl,$set['ttl']]);
        $pending = (clone $table)->first();
        if ($pending) {
            // After a lost reply only confirm the exact intended inventory. Never replay the write.
            if ($pending->scope_hash !== $identity || $pending->after_hash !== $digest || $before !== $expected)
                throw new CloudException('dns_ttl_readback_unconfirmed');
        } else {
            if ($before['ttl'] !== $oldTtl) throw new CloudException('dns_ownership_changed');
            if ($before === $expected) return;
            self::assertSettled($set['id'], $id);
            if ($set['provider'] === 'aliyun' && $set['ttl'] < DnsProviderClient::ALIYUN_STANDARD_TTL) {
                $min = $provider->aliyunDomainMinTtl($credential,$set['zone']);
                if ($min === null) throw new CloudException('dns_ttl_unverified');
                if ($set['ttl'] < $min) throw new CloudException('dns_ttl_below_minimum');
            }
            if (!DB::table(self::PENDING)->insertOrIgnore($key + ['scope_hash'=>$identity,'after_hash'=>$digest]))
                throw new CloudException('dns_ttl_readback_unconfirmed');
            $action = ['kind'=>'update','before'=>$before,'after'=>array_replace($expected,['marker'=>$wireMarker])];
            if ($write($action) !== $id) throw new CloudException('dns_ownership_changed');
            $after = $provider->inspectRecordSet($credential,$set);
            $indexed = array_column($after,null,'id');
            if (count($indexed) !== count($after) || MachineFailoverHandoverEvidence::hash($indexed) !== $digest)
                throw new CloudException('dns_ttl_readback_unconfirmed');
        }
        DB::transaction(function () use ($receipt,$table,$identity,$digest) {
            $receipt();
            if ($table->where('scope_hash',$identity)->where('after_hash',$digest)->delete() !== 1)
                throw new CloudException('dns_ttl_readback_unconfirmed');
        });
    }
}
