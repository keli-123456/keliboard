<?php

declare(strict_types=1);
namespace App\Services\ServerMachine\Dns;

use App\Models\MachineDnsCredential;

final class CloudflareEntryClient extends DnsProviderClient
{
    private const PHASE = 'http_request_origin';

    private function id(mixed $id): string
    {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) throw new DnsException('provider_rejected');
        return $id;
    }

    public function checkZone(MachineDnsCredential $credential, array $cfg, bool $retire): void
    {
        $base = '/zones/'.$this->id($cfg['zone_id']);
        $zone = $this->cloudflareRequest($credential, 'GET', $base)['result'];
        if (($zone['id'] ?? null) !== $cfg['zone_id'] || ($zone['name'] ?? null) !== $cfg['zone_name']
            || (!$retire && ($zone['status'] ?? null) !== 'active')) throw new DnsException('zone_mismatch');
        if ($retire) return;
        foreach (['ssl'=>'strict','websockets'=>'on'] as $setting=>$value) {
            $result = $this->cloudflareRequest($credential, 'GET', "$base/settings/$setting")['result'];
            if (($result['value'] ?? null) !== $value) throw new DnsException($setting.'_required');
        }
    }

    public function dns(MachineDnsCredential $credential, object $entry): ?array
    {
        $records = $this->ownedRecords($credential, $entry->zone, $entry->hostname);
        if (!$records) return null;
        $row = $records[0];
        if (count($records) !== 1 || $row['locked'] || $row['private_routing'] || !$row['proxied']
            || $row['comment'] !== $entry->ref) throw new DnsException('dns_conflict');
        return ['id'=>$row['id'], 'body'=>['name'=>$row['hostname'], 'type'=>$row['type'],
            'content'=>$row['type']==='CNAME' ? strtolower(rtrim($row['content'],'.')) : $row['content'],
            'comment'=>$row['comment'], 'proxied'=>true, 'ttl'=>$row['ttl']]];
    }

    /** Obtain the actual phase, not a zone-wide ruleset to overwrite. */
    public function rule(MachineDnsCredential $credential, object $entry): ?array
    {
        $path = '/zones/'.$this->id($entry->zone).'/rulesets';
        $list = $this->cloudflareRequest($credential, 'GET', $path);
        if (!array_is_list($list['result']) || !empty($list['result_info']['cursors']['after'])
            || ($list['result_info']['total_pages'] ?? 1) > 1) throw new DnsException('rules_incomplete');
        $sets = array_values(array_filter($list['result'], static fn($s) =>
            ($s['phase'] ?? null) === self::PHASE && ($s['kind'] ?? null) === 'zone'));
        if (count($sets) > 1) throw new DnsException('rules_incomplete');
        $entry->ruleset = $sets ? $this->id($sets[0]['id'] ?? null) : null;
        if (!$sets) return null;
        $set = $this->cloudflareRequest($credential, 'GET', "$path/$entry->ruleset")['result'];
        if (($set['phase'] ?? null) !== self::PHASE || ($set['kind'] ?? null) !== 'zone'
            || ($set['id'] ?? null) !== $entry->ruleset || !is_array($set['rules'] ?? null)
            || !array_is_list($set['rules'])) throw new DnsException('rules_incomplete');
        $found = null;
        foreach ($set['rules'] as $r) {
            if (!is_string($r['expression'] ?? null)) throw new DnsException('rules_incomplete');
            if (($r['ref'] ?? null) !== $entry->ref) {
                if (str_contains(strtolower($r['expression']), $entry->hostname)) throw new DnsException('rule_conflict');
                continue;
            }
            if ($found) throw new DnsException('rule_conflict');
            $found = ['id'=>$this->id($r['id'] ?? null), 'set'=>$entry->ruleset,
                'body'=>array_intersect_key($r, array_flip(['ref','description','enabled','action','action_parameters','expression']))];
        }
        return $found;
    }

    public function change(MachineDnsCredential $credential, object $entry, string $kind, ?array $old, ?array $desired): void
    {
        $base = '/zones/'.$this->id($entry->zone);
        $method = !$desired ? 'DELETE' : ($old ? 'PATCH' : 'POST');
        if ($kind === 'rule' && !$entry->ruleset) {
            if ($old || !$desired) throw new DnsException('rule_conflict');
            $this->cloudflareRequest($credential, 'POST', "$base/rulesets",
                ['name'=>'Origin rules', 'kind'=>'zone', 'phase'=>self::PHASE, 'rules'=>[$desired]]);
            return;
        }
        $path = $kind === 'rule' ? "$base/rulesets/".$this->id($entry->ruleset).'/rules' : "$base/dns_records";
        if ($old) $path .= '/'.$this->id($old['id']);
        $this->cloudflareRequest($credential, $method, $path, $desired ?? []);
    }
}
