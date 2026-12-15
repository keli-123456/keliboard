<?php

namespace Tests\Unit\Services;

use App\Models\MachineDnsCredential;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverHandoverEvidence;
use App\Services\ServerMachine\Cloud\MachineFailoverMemberDns as Publisher;
use App\Services\ServerMachine\Dns\DnsProviderClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

class MachineFailoverMemberDnsTest extends TestCase
{
    use InteractsWithInMemoryDatabase;
    private array $rows, $actions = [], $set, $pin;
    private Publisher $publisher;
    private MachineDnsCredential $credential;
    private bool $lose = false, $anchorDrift = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInMemoryDatabase();
        app()->instance('encrypter',new \Illuminate\Encryption\Encrypter(str_repeat('p',32),'AES-256-CBC'));
        (require base_path('database/migrations/2026_12_04_120000_create_failover_member_a_publications.php'))->up();
        $this->credential = new MachineDnsCredential(['provider'=>'aliyun','revision'=>2]);
        $this->credential->id = 3;
        $this->set = ['id'=>4,'revision'=>5,'provider'=>'aliyun','zone'=>'example.test','hostname'=>'edge.example.test',
            'credential_id'=>3,'credential_revision'=>2,'ttl'=>600];
        $this->pin = ['id'=>'100','set_id'=>4,'set_revision'=>5,'credential_id'=>3,'credential_revision'=>2,'hostname'=>'edge.example.test',
            'member_id'=>17,'ttl'=>600,'remark_hash'=>hash('sha256','keep'),'slot_marker'=>'keli-set-'.str_repeat('a',48)];
        $this->rows = ['100'=>['id'=>'100','hostname'=>'edge.example.test','type'=>'A','line'=>'default','ttl'=>600,
            'marker'=>'keep','locked'=>false,'proxied'=>false,'content'=>'1.1.1.1']];
        $client = $this->createMock(DnsProviderClient::class);
        $client->method('inspectRecordSet')->willReturnCallback(fn () => array_reverse(array_values($this->rows)));
        $client->method('publishMemberA')->willReturnCallback(function ($credential,$set,$a,$publisher) {
            $publisher->consume($credential,$set,$a);
            $wire = (new \App\Services\ServerMachine\Dns\MachineDnsRecordSetProvider())->mutation($set,$a);
            $this->actions[] = $wire;
            $id = $a['before']['id'] ?? (string)(100 + count($this->rows));
            $this->rows[$id] = ['id'=>$id,'marker'=>''] + $a['after'];
            if ($this->anchorDrift) $this->rows[100]['marker'] = 'changed elsewhere';
            if ($this->lose) throw new CloudException('dns_outcome_unknown');
            return $id;
        });
        $this->publisher = new Publisher($client);
    }

    private function publish(int $member, string $address, ?string $requiredRecordId = null, bool $inherited=false): void
    {
        (new \ReflectionMethod(Publisher::class,'publish'))->invoke($this->publisher,9,$member,'task-'.$address,$address,
            MachineFailoverHandoverEvidence::hash(Publisher::scope($this->pin)),$this->credential,$this->set,$this->pin,'1.1.1.1',$requiredRecordId,$inherited);
    }

    public function test_record_set_enrollment_preserves_protected_records_and_rejects_ambiguous_assignments(): void
    {
        $target=['9:A'=>['member'=>9,'type'=>'A','ip'=>'8.8.8.8']];
        $host=$this->set['hostname'];
        $base=['hostname'=>$host,'type'=>'A','content'=>'9.9.9.9','marker'=>'','line'=>'default','locked'=>false,'proxied'=>false];
        $assign=fn($rows)=>\App\Services\ServerMachine\Cloud\MachineDnsEnrollmentSync::assign($target,$rows,$host);
        $manual=[['marker'=>'manual'],['locked'=>true],['proxied'=>true],['line'=>'telecom'],['type'=>'AAAA','content'=>'2606:4700::1111']];
        $rows=array_map(fn($i)=>$manual[$i]+['id'=>(string)($i+10)]+$base,array_keys($manual));
        self::assertSame($target,$assign($rows));
        $one=['id'=>'1']+$base;
        $two=['id'=>'2','content'=>'8.8.4.4']+$base;
        self::assertSame($one,$assign([...$rows,$one])['9:A']['selected']);
        $this->denied('enrollment_ambiguous',fn()=>$assign([...$rows,$one,$two]));
        $this->denied('dns_foreign_record',fn()=>$assign([$one,['id'=>'1']+$two]));
        $this->denied('dns_foreign_record',fn()=>$assign([['content'=>'8.8.8.8','marker'=>'manual']+$one]));
        $this->denied('dns_foreign_record',fn()=>$assign([['type'=>'CNAME']+$one]));
        $this->denied('entry_write_not_authorized',fn()=>app(\App\Services\ServerMachine\Cloud\MachineDnsEnrollmentSync::class)
            ->consume($this->credential,$this->set,['kind'=>'delete']));
    }

    private function denied(string $code, callable $work): void
    {
        try { $work(); self::fail('Expected '.$code); }
        catch (CloudException $e) { self::assertSame($code,$e->getMessage()); }
    }

    public function test_join_and_subsequent_replacement_preserve_all_peer_records_and_ids(): void
    {
        $anchor = $this->rows[100];
        $this->publish(21,'8.8.8.8');
        $this->publish(21,'8.8.8.8');
        $this->publish(22,'9.9.9.9');
        $other = $this->rows[102];
        $this->publish(21,'8.8.4.4');
        self::assertSame(['AddDomainRecord','AddDomainRecord','UpdateDomainRecord'],array_column($this->actions,'action'));
        self::assertSame('101',$this->actions[2]['parameters']['RecordId']);
        self::assertSame([$anchor,$other],[$this->rows[100],$this->rows[102]]);
        self::assertSame('8.8.4.4',$this->rows[101]['content']);
        self::assertSame([$anchor],Publisher::anchorRows(9,$this->pin,array_values($this->rows)));
        $binding = new \App\Models\MachineFailoverManagedRecord(['service_id'=>9,'payload'=>['pin'=>$this->pin]]);
        $managed = app(\App\Services\ServerMachine\Cloud\MachineFailoverManagedDns::class);
        $primary = $managed->applyIdentity($binding,$this->set,array_values($this->rows));
        self::assertSame('100',$primary[0]['id']);
        self::assertSame($this->pin['slot_marker'],$primary[0]['marker']);
        $this->denied('managed_dns_identity_changed',fn () => $managed->assertUpdate($binding,$this->set,
            ['kind'=>'update','member_id'=>17,'before'=>$this->rows[101],'after'=>$primary[0]]));
        self::assertSame(['A','A','A'],array_column($this->rows,'type'));
        $this->denied('dns_shared_address',fn () => $this->publish(22,'8.8.4.4'));
        unset($this->rows[101]);
        $this->denied('dns_ownership_changed',fn () => $this->publish(21,'8.8.8.9'));
        $this->publish(22,'9.9.9.10');
        self::assertSame('102',$this->actions[3]['parameters']['RecordId']);
        self::assertSame([$anchor,array_replace($other,['content'=>'9.9.9.10'])],array_values($this->rows));
        self::assertCount(4,$this->actions);
    }

    public function test_uncertain_sibling_is_read_only_without_blocking_a_pinned_writer(): void
    {
        $this->publish(22,'9.9.9.9');
        $this->lose = true;
        $this->denied('dns_outcome_unknown',fn () => $this->publish(21,'8.8.8.8'));
        $peer = $this->rows[102];
        $this->lose = false;
        $this->denied('dns_shared_address',fn () => $this->publish(22,'8.8.8.8'));
        $this->publish(22,'9.9.9.10','101');
        self::assertSame('101',$this->actions[2]['parameters']['RecordId']);
        self::assertSame($peer,$this->rows[102]);
        $this->denied('member_dns_unconfirmed',fn () => $this->publish(21,'8.8.8.8'));
        self::assertNull(DB::table(Publisher::TABLE)->where('member_id',21)->value('record_id'));
        $binding = new \App\Models\MachineFailoverManagedRecord(['service_id'=>9,'payload'=>['pin'=>$this->pin]]);
        $managed = app(\App\Services\ServerMachine\Cloud\MachineFailoverManagedDns::class);
        self::assertSame('100',$managed->applyIdentity($binding,$this->set,array_values($this->rows))[0]['id']);
        $this->denied('member_dns_unconfirmed',fn () => Publisher::anchorRows(9,$this->pin,array_values($this->rows)));
        $this->rows[] = $peer;
        $this->denied('dns_ownership_changed',fn () => $this->publish(22,'9.9.9.11'));
        self::assertCount(3,$this->actions);
    }

    public function test_unconfirmed_update_reserves_both_addresses_and_does_not_change_peer_ownership(): void
    {
        $this->publish(21,'8.8.8.8');
        $this->publish(22,'9.9.9.9');
        $this->lose = true;
        $this->denied('dns_outcome_unknown',fn () => $this->publish(21,'8.8.4.4'));
        $this->lose = false;
        foreach (['8.8.8.8','8.8.4.4'] as $ip)
            $this->denied('dns_shared_address',fn () => $this->publish(22,$ip));
        $this->publish(22,'9.9.9.10');
        self::assertSame('8.8.8.8',DB::table(Publisher::TABLE)->where('member_id',21)->value('published_ip'));
        $this->publish(21,'8.8.4.4');
        self::assertSame('8.8.4.4',DB::table(Publisher::TABLE)->where('member_id',21)->value('published_ip'));
        self::assertCount(4,$this->actions);
    }

    public function test_peer_drift_cannot_hide_a_duplicate_address_from_a_pinned_writer(): void
    {
        $this->publish(21,'8.8.8.8');
        $this->publish(22,'9.9.9.9');
        $this->rows[101]['content'] = $this->rows[100]['content'];
        $this->denied('dns_shared_address',fn () => $this->publish(22,'9.9.9.10','102'));
        $this->denied('dns_shared_address',fn () => Publisher::anchorRows(9,$this->pin,$this->rows,true));
        self::assertCount(2,$this->actions);
    }

    public function test_existing_slot_cannot_fall_back_to_creating_or_using_a_different_record(): void
    {
        $this->denied('dns_ownership_changed',fn () => $this->publish(21,'8.8.8.8','101'));
        self::assertSame([],$this->actions);
        $this->publish(21,'8.8.8.8');
        $this->denied('dns_ownership_changed',fn () => $this->publish(21,'8.8.4.4','102'));
        self::assertSame('8.8.8.8',$this->rows[101]['content']);
        self::assertCount(1,$this->actions);
    }

    public function test_lost_add_response_is_not_replayed_or_adopted_by_ip(): void
    {
        $this->lose = true;
        $this->denied('dns_outcome_unknown',fn () => $this->publish(21,'8.8.8.8'));
        $this->denied('member_dns_unconfirmed',fn () => $this->publish(21,'8.8.8.8'));
        self::assertCount(1,$this->actions);
        self::assertNull(DB::table(Publisher::TABLE)->first()->record_id);
    }

    public function test_lost_inherited_add_never_adopts_an_address_or_overwrites_a_manual_record(): void
    {
        (require base_path('database/migrations/2026_12_04_233000_track_inherited_member_a.php'))->up();
        $this->rows[150] = ['id'=>'150','content'=>'9.9.9.9','marker'=>'manual'] + $this->rows[100];
        $original = $this->rows;
        $this->lose = true;
        $add = fn () => $this->publish(21,'8.8.8.8',inherited:true);
        $this->denied('dns_outcome_unknown',$add);
        $this->denied('member_dns_unconfirmed',$add);
        self::assertCount(1,$this->actions);
        self::assertSame($original,array_intersect_key($this->rows,$original));
        $intent=DB::table(Publisher::TABLE)->sole();
        self::assertEquals(1,$intent->inherited); self::assertNull($intent->record_id);
    }

    public function test_real_client_emits_only_scoped_aliyun_a_mutations_and_verifies_both_values(): void
    {
        $this->credential->credentials = ['access_key_id'=>'fixture','access_key_secret'=>'fixture'];
        $this->publisher = new Publisher(new DnsProviderClient());
        $rows = [['RecordId'=>'100','DomainName'=>'example.test','RR'=>'edge','Type'=>'A','Line'=>'default',
            'Value'=>'1.1.1.1','Remark'=>'keep','TTL'=>600,'Status'=>'ENABLE']];
        $calls = [];
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(function ($request) use (&$rows,&$calls) {
            self::assertSame('https://alidns.aliyuncs.com/',$request->url());
            $p = $request->data();
            $calls[] = $p['Action'];
            if ($p['Action'] === 'DescribeSubDomainRecords') {
                self::assertSame('edge.example.test',$p['SubDomain']);
                return Http::response(['TotalCount'=>count($rows),'PageNumber'=>1,'PageSize'=>50,'DomainRecords'=>['Record'=>$rows]]);
            }
            self::assertSame(['edge','A','default',600],[$p['RR'],$p['Type'],$p['Line'],(int)$p['TTL']]);
            self::assertArrayNotHasKey('Remark',$p);
            if ($p['Action'] === 'AddDomainRecord') {
                self::assertSame('example.test',$p['DomainName']); self::assertCount(1,$rows);
                $rows[] = ['RecordId'=>'101','Remark'=>'','Value'=>$p['Value']] + $rows[0];
            } else {
                self::assertSame('UpdateDomainRecord',$p['Action']); self::assertSame('101',$p['RecordId']);
                $rows[1]['Value'] = $p['Value'];
            }
            return Http::response(['RequestId'=>'fixture','RecordId'=>'101']);
        });
        try {
            $this->publish(21,'8.8.8.8'); $this->publish(21,'8.8.4.4');
            self::assertSame(['DescribeSubDomainRecords','AddDomainRecord','DescribeSubDomainRecords',
                'DescribeSubDomainRecords','UpdateDomainRecord','DescribeSubDomainRecords'],$calls);
            self::assertSame(['1.1.1.1','8.8.4.4'],array_column($rows,'Value'));
        } finally { Http::clearResolvedInstance(\Illuminate\Http\Client\Factory::class); }
    }

    public function test_cloudflare_join_and_replace_only_the_verified_members_record(): void
    {
        (require base_path('database/migrations/2026_12_04_233000_track_inherited_member_a.php'))->up();
        $zone = str_repeat('c',32);
        $this->credential->provider = 'cloudflare';
        $this->credential->credentials = ['api_token'=>'fixture'];
        $this->publisher = new Publisher(new DnsProviderClient());
        $this->set = array_replace($this->set,['provider'=>'cloudflare','zone'=>$zone,'ttl'=>120]);
        $anchor = str_repeat('a',32); $manual = str_repeat('b',32);
        $this->pin = array_replace($this->pin,['provider'=>'cloudflare','zone'=>$zone,'id'=>$anchor,'ttl'=>120]);
        $row = ['id'=>$anchor,'name'=>$this->set['hostname'],'type'=>'A','ttl'=>120,'content'=>'1.1.1.1','comment'=>'keep','proxied'=>false];
        $original = $records = [$anchor=>$row,$manual=>['id'=>$manual,'content'=>'9.9.9.9','comment'=>'manual']+$row];
        $calls = [];
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::preventStrayRequests();
        Http::fake(function ($request) use (&$records,&$calls,$zone) {
            $base = '/client/v4/zones/'.$zone.'/dns_records';
            $path = parse_url($request->url(),PHP_URL_PATH);
            self::assertSame('api.cloudflare.com', parse_url($request->url(),PHP_URL_HOST));
            if ($request->method() === 'GET') {
                self::assertSame($base,$path);
                return Http::response(['success'=>true,'result_info'=>['page'=>1,'per_page'=>50,'total_pages'=>1,'total_count'=>count($records)],'result'=>array_values($records)]);
            }
            $data = $request->data();
            if ($request->method() === 'POST') {
                self::assertSame($base,$path);
                $id = sprintf('%032x',count($records));
                $records[$id] = ['id'=>$id]+$data;
            } else {
                self::assertSame('PATCH',$request->method());
                $id = basename($path);
                self::assertSame($base.'/'.$id,$path);
                self::assertArrayNotHasKey('comment',$data);
                $records[$id] = array_replace($records[$id],$data);
            }
            $calls[] = [$request->method(),$id];
            return Http::response(['success'=>true,'result'=>['id'=>$id]]);
        });
        try {
            $join = fn ($member,$ip) => $this->publish($member,$ip,inherited:true);
            $join(21,'8.8.8.8'); $join(21,'8.8.8.8'); $join(22,'8.8.4.4');
            $id = $calls[0][1]; $other = $calls[1][1];
            $peer = $records[$other]; $mark = $records[$id]['comment'];
            $join(21,'1.0.0.1');
            self::assertSame([['POST',$id],['POST',$other],['PATCH',$id]],$calls);
            self::assertSame([$original[$anchor],$original[$manual],$peer],[$records[$anchor],$records[$manual],$records[$other]]);
            self::assertSame(['1.0.0.1',120,false,$mark],[$records[$id]['content'],$records[$id]['ttl'],$records[$id]['proxied'],$records[$id]['comment']]);
            $managed = app(\App\Services\ServerMachine\Cloud\MachineFailoverManagedDns::class);
            $binding = new \App\Models\MachineFailoverManagedRecord(['service_id'=>9,'payload'=>['pin'=>$this->pin]]);
            $inventory = (new DnsProviderClient())->inspectRecordSet($this->credential,$this->set);
            $primary = $managed->applyIdentity($binding,$this->set,$inventory);
            self::assertSame([$anchor],array_column($primary,'id'));
            $action = ['kind'=>'update','member_id'=>17,'before'=>$primary[0],'after'=>['content'=>'1.1.1.2']+$primary[0]];
            $managed->assertUpdate($binding,$this->set,$action);
            $wire = (new \App\Services\ServerMachine\Dns\MachineDnsRecordSetProvider())->mutation($this->set,$action);
            self::assertSame(['content'=>'1.1.1.2','ttl'=>120],$wire['parameters']);
            self::assertStringEndsWith('/'.$anchor,$wire['path']);
            $this->denied('dns_shared_address',fn () => $managed->assertUpdate($binding,$this->set,
                array_replace($action,['after'=>['content'=>'1.0.0.1']+$primary[0]])));
            $this->denied('managed_dns_identity_changed',fn () => $managed->applyIdentity($binding,['zone'=>str_repeat('d',32)]+$this->set,$inventory));
            $records[$manual]['comment'] = $mark;
            $this->denied('dns_foreign_record',fn () => $join(21,'1.0.0.2'));
            $records[$manual] = $original[$manual];
            $records[$id]['proxied'] = true;
            $this->denied('dns_ownership_changed',fn () => $join(21,'1.0.0.2'));
            $records[$id]['proxied'] = false;
            $records[$id]['comment'] = 'edited';
            $this->denied('dns_ownership_changed',fn () => $join(21,'8.8.8.8'));
            self::assertCount(3,$calls);
        } finally { Http::clearResolvedInstance(\Illuminate\Http\Client\Factory::class); }
    }

    public function test_lost_update_response_recovers_by_id_and_exact_readback_without_a_write(): void
    {
        $this->publish(21,'8.8.8.8');
        $this->lose = true;
        $this->denied('dns_outcome_unknown',fn () => $this->publish(21,'8.8.4.4'));
        $this->publish(21,'8.8.4.4');
        self::assertCount(2,$this->actions);
        self::assertSame('8.8.4.4',DB::table(Publisher::TABLE)->value('published_ip'));
    }

    public function test_write_receipt_is_not_success_when_anchor_changes_before_readback(): void
    {
        $this->anchorDrift = true;
        $this->denied('dns_ownership_changed',fn () => $this->publish(21,'8.8.8.8'));
        $row = DB::table(Publisher::TABLE)->sole();
        self::assertSame('101',$row->record_id);
        self::assertNull($row->published_ip);
        $this->denied('managed_dns_identity_changed',fn () => $this->publish(21,'8.8.8.8'));
        self::assertCount(1,$this->actions);
        self::assertSame('changed elsewhere',$this->rows[100]['marker']);
    }

    public function test_foreign_records_anchor_drift_and_missing_acceptance_fail_closed(): void
    {
        $this->rows[102] = ['id'=>'102','content'=>'8.8.8.8'] + $this->rows[100];
        $this->denied('dns_foreign_record',fn () => $this->publish(21,'8.8.8.8'));
        unset($this->rows[102]);
        $this->rows[100]['ttl'] = 60;
        $this->denied('managed_dns_identity_changed',fn () => $this->publish(21,'8.8.8.8'));
        $this->denied('orchestration_disabled',fn () => $this->publisher->consume($this->credential,$this->set,[]));
        self::assertSame([],$this->actions);
        DB::beginTransaction();
        try { $this->denied('member_dns_unconfirmed',fn () => $this->publish(21,'8.8.8.8')); }
        finally { DB::rollBack(); }
        $e = ['reports'=>['ready'=>true],'ipv4_probe'=>'reachable','first_report_times'=>[11,14,19],'first_ipv4_checked_at'=>19];
        self::assertTrue(Publisher::accepted($e,10,20));
        foreach ([['ipv4_probe'=>'unreachable'],['first_report_times'=>[11,11,19]],['first_report_times'=>[11,19]],
            ['first_ipv4_checked_at'=>9],['first_report_times'=>[11,14,21]]] as $bad)
            self::assertFalse(Publisher::accepted($bad+$e,10,20));
    }
}
