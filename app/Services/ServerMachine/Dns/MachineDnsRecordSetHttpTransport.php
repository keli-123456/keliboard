<?php
namespace App\Services\ServerMachine\Dns;

use App\Models\MachineDnsCredential;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverDnsRegistry;
use App\Services\ServerMachine\Cloud\MachineFailoverDomainState;
use App\Services\ServerMachine\Cloud\MachineFailoverExecutionGate;
use App\Services\ServerMachine\Cloud\MachineFailoverManagedDns;

class MachineDnsRecordSetHttpTransport implements MachineDnsRecordSetTransport
{
    public function __construct(private DnsProviderClient $client, private MachineFailoverExecutionGate $gate) {}
    public function inventory(string $run, array $set): array
    {
        $this->gate->assertAllowed('dns_set_read');
        $records = $this->client->recordSetInventory($this->credential($set), $set);
        $managed = app(MachineFailoverManagedDns::class);
        return ($binding = $managed->forRun($run)) ? $managed->applyIdentity($binding, $set, $records) : $records;
    }
    public function write(string $run, array $set, array $action, ?string $knownId = null): string
    {
        if (!MachineFailoverDomainState::enabled()) return $this->writeRecord($run, $set, $action, $knownId);
        $this->gate->assertAllowed('dns_set_write');
        $hostname = strtolower(rtrim((string) ($set['hostname'] ?? ''), '.'));
        if (!$hostname || !is_int($set['credential_id'] ?? null) || $set['credential_id'] < 1)
            throw new DnsException('invalid_record');
        return MachineFailoverDnsRegistry::hostnameLock($hostname)->block(2,
            fn () => MachineFailoverDnsRegistry::credentialLock($set['credential_id'])->block(2,
                fn () => $this->writeRecord($run, $set, $action, $knownId)));
    }

    private function writeRecord(string $run, array $set, array $action, ?string $knownId): string
    {
        $this->gate->assertAllowed('dns_set_write');
        $managed = app(MachineFailoverManagedDns::class);
        $credential = $this->credential($set);
        if ($binding = $managed->forRun($run)) {
            $managed->assertUpdate($binding, $set, $action, $knownId);
            if ($set['provider'] === 'cloudflare') {
                $rows = $this->client->recordSetInventory($credential,$set);
                $current = $managed->applyIdentity($binding,$set,$rows)[0];
                if ($current['content'] !== ($action['before']['content'] ?? null)) throw new CloudException('dns_ownership_changed');
                foreach ($rows as $row) {
                    if ($row['id'] !== $current['id'] && $row['type'] === 'A' && $row['content'] === $action['after']['content'])
                        throw new CloudException('dns_shared_address');
                }
            }
        }
        return $this->client->recordSetWrite($credential, $set, $action, $knownId);
    }
    public function verifyTtl(array $set, array $wire): void
    {
        if ($set['provider'] !== 'aliyun' || ($wire['parameters']['TTL'] ?? DnsProviderClient::ALIYUN_STANDARD_TTL) >= DnsProviderClient::ALIYUN_STANDARD_TTL) return;
        $this->gate->assertAllowed('dns_set_write');
        $minimum = $this->client->aliyunDomainMinTtl($this->credential($set), $set['zone']);
        if ($minimum === null) throw new DnsException('dns_ttl_unverified');
        if ($wire['parameters']['TTL'] < $minimum) throw new DnsException('dns_ttl_below_minimum');
    }
    private function credential(array $set): MachineDnsCredential
    {
        $row = MachineDnsCredential::query()->find($set['credential_id']);
        if (!$row || $row->revision !== $set['credential_revision'] || $row->provider !== $set['provider']) throw new CloudException('dns_credential_changed');
        return $row;
    }
}
