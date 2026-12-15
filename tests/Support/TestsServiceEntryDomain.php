<?php

namespace Tests\Support;

use App\Models\MachineCloudResource;
use App\Models\MachineFailoverDnsSet;
use App\Models\MachineFailoverMember;
use App\Models\MachineFailoverService;
use App\Models\MachineOwnedInstance;
use App\Services\ServerMachine\Cloud\MachineEntryDomainChange;
use App\Services\ServerMachine\Cloud\MachineEntryDomainNodes;
use App\Services\ServerMachine\Cloud\MachineFailoverManagedDns;
use App\Services\ServerMachine\Cloud\MachineFailoverMemberDns;
use App\Services\ServerMachine\Cloud\MachineFailoverServiceRegistry;
use App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

trait TestsServiceEntryDomain
{
    public function test_entry_domain_uses_existing_dns_writer_lock_keys(): void
    {
        $host='entry.example.test';
        foreach ([
            ['machine-dns:hostname:'.hash('sha256',$host), fn () => \App\Services\ServerMachine\Cloud\MachineFailoverDnsRegistry::hostnameLock($host)],
            ['machine-dns:credential:19', fn () => \App\Services\ServerMachine\Cloud\MachineFailoverDnsRegistry::credentialLock(19)],
        ] as [$key,$make]) {
            $existing=\Illuminate\Support\Facades\Cache::lock($key,120);
            self::assertTrue($existing->get());
            try { self::assertFalse($make()->get()); }
            finally { $existing->release(); }
        }
    }

    public static function cfEntryModes(): array {return [[false],[true]];}

    #[DataProvider('cfEntryModes')]
    public function test_entry_domain_for_enrolled_cloudflare_a_without_ipv6(bool $adopt): void
    {
        $this->fixtures=[$this->fixture(2,sampleAge:48)];
        [$service,,$operator,$member]=$this->plannedOperator(healthyAt:time()-3,dnsProvider:'cloudflare');
        $this->handoverSchema();
        $this->enrollManualRecord($service,$operator,$member,true);
        foreach (['2026_12_03_000001_create_machine_failover_service_auto','2026_12_03_230000_scope_failover_members_to_independent_policies',
            '2026_12_04_000001_add_failover_member_auto_enrollment','2026_12_04_120000_create_failover_member_a_publications',
            '2026_12_04_180000_add_failover_member_ipv6','2026_12_04_233000_track_inherited_member_a',
            '2026_12_05_010000_track_managed_dns_ttl','2026_12_11_180000_create_failover_entry_domains'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        $sid=$service['id']; $admin=$this->admin->id;
        $pin=app(MachineFailoverManagedDns::class)->find($sid)->payload['pin'];
        config(['machine_failover.member_a_sets'=>[$sid=>MachineFailoverMemberDns::scope($pin)]]);
        $set=MachineFailoverDnsSet::findOrFail($pin['set_id']);
        $this->mode='entry_domain';
        $change=app(MachineEntryDomainChange::class);
        $args=[$admin,$sid,$service['revision'],$set->id,$set->revision,'cf-new',true];
        if ($adopt) {
            $id=md5('cf-existing');
            $this->records[$id]=array_replace($this->records[$pin['id']],['id'=>$id,'name'=>'cf-new.example.test','content'=>'1.1.1.1','comment'=>'','ttl'=>3600]);
            $manual=md5('cf-proxied');
            $untouched=$this->records[$manual]=array_replace($this->records[$id],['id'=>$manual,'content'=>'1.0.0.1','proxied'=>true]);
            $preview=$change->preview(...$args);
            self::assertSame('proxied',array_column($preview['records'],'reason','id')[$manual]);
            $this->code('entry_selection_invalid',fn()=>$change->start(...$args,previewToken:$preview['token'],selection:[$member.':A'=>$manual]));
            $r=$change->start(...$args,previewToken:$preview['token'],selection:[$member.':A'=>$id]);
        } else $r=$change->start(...$args);
        for($i=0;$i<4;$i++) $r=$change->step($admin,$r['id']);
        self::assertSame('complete',$r['state']);
        self::assertSame(2,$this->dnsWrites);
        self::assertArrayNotHasKey($pin['id'],$this->records);
        $updated=app(MachineFailoverManagedDns::class)->find($sid)->payload['pin'];
        self::assertSame('cf-new.example.test',$this->records[$updated['id']]['name']);
        self::assertSame(60,$this->records[$updated['id']]['ttl']);
        if ($adopt) {
            self::assertSame($id,$updated['id']);
            self::assertSame($pin['slot_marker'],$this->records[$id]['comment']);
            self::assertSame($untouched,$this->records[$manual]);
        }
        self::assertFalse((bool)DB::table(MachineMemberIpv6Sync::SETTINGS)->value('enabled'));
    }

    public static function entryModes(): array {return [['retain'],['withdraw'],['wrong_ttl'],['missing_aaaa'],['wrong_line'],['old_record_changed'],['cross_zone'],['lost_ack'],['end_transition'],
        ['linjp11'],['linjp11_lost'],['linjp11_drift'],['linjp11_stale'],['linjp11_same']];}

    #[DataProvider('entryModes')]
    public function test_service_123_entry_domain(string $mode): void
    {
        $this->fixtures = [$this->fixture(2,sampleAge:48)];
        [$service,$source,$operator,$member] = $this->plannedOperator(healthyAt:time()-3);
        $sid=$service['id']; $admin=$this->admin->id;
        $task=$source['source']->fresh();
        $inst=MachineOwnedInstance::where('task_id',$task->id)->firstOrFail();
        $res=MachineCloudResource::findOrFail($inst->resource_id);
        $ips=[$source['sourceIp'],'2606:4700::1112'];
        $task->update(['public_ips'=>$ips]); $res->update(['public_ips'=>$ips]);
        $this->dualStack=true;
        $this->report($source,$task,$ips[0],true,time(),true);
        $this->handoverSchema();
        $this->enrollManualRecord($service,$operator,$member);
        $pin=app(MachineFailoverManagedDns::class)->find($sid)->payload['pin'];
        config(['machine_failover.member_a_sets'=>[$sid=>MachineFailoverMemberDns::scope($pin)]]);
        $this->addPublishedDualStackPeer($service,$source,$member,'9.9.9.11');
        foreach (['2026_12_03_000001_create_machine_failover_service_auto','2026_12_04_233000_track_inherited_member_a',
            '2026_12_05_010000_track_managed_dns_ttl','2026_12_11_180000_create_failover_entry_domains'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        $svc=MachineFailoverService::findOrFail($sid);
        $svc->update(['name'=>'123']);
        $peer=MachineFailoverMember::where('service_id',$sid)->where('id','!=',$member)->firstOrFail();
        $peer->update(['name'=>'1231']);
        $set=MachineFailoverDnsSet::findOrFail($pin['set_id']);
        $t2=$task->replicate();
        $t2->forceFill(['id'=>(string)Str::uuid(),'slot'=>'peer','external_id'=>'99002','installation_id'=>str_repeat('7',32),
            'marker'=>'fixture-peer','request_key'=>hash('sha256','fixture-peer'),'public_ips'=>['9.9.9.11','2606:4700::1113']])->save();
        $r2=$res->replicate(); $r2->fill(['external_id'=>$t2->external_id,'installation_id'=>$t2->installation_id,'public_ips'=>$t2->public_ips])->save();
        $inst->replicate()->fill(['policy_id'=>$peer->policy_id,'active_policy_id'=>$peer->policy_id,'installation_id'=>$t2->installation_id,
            'resource_id'=>$r2->id,'task_id'=>$t2->id,'ip'=>'9.9.9.11'])->save();
        DB::table(MachineFailoverMemberDns::TABLE)->update(['task_id'=>$t2->id,'publication_ttl'=>1]);
        $this->report($source,$t2,'9.9.9.11',true,time(),true);
        $b=app(MachineFailoverManagedDns::class)->find($sid);
        $b->update(['payload'=>array_replace($b->payload,['publication_ttl'=>1])]);
        $this->records[$pin['id']]['TTL']=$this->records['70001']['TTL']=1;
        $this->records['95555']=array_replace($this->records[$pin['id']],['RecordId'=>'95555','Type'=>'TXT','Value'=>'manual']);
        $manual=$this->records['95555'];
        $this->mode='entry_domain';
        $prefs=DB::table(\App\Services\ServerMachine\Cloud\MachineFailoverServiceAuto::TABLE);
        $prefs->insert(['service_id'=>$sid,'enabled'=>true,'generation'=>7,'changed_at'=>time(),'admin_id'=>$admin,
            'service_revision'=>$svc->revision,'context_hash'=>$b->context_hash,'binding_id'=>$b->id]);
        DB::table('v2_server')->insert(['id'=>101,'machine_id'=>$source['machine']->id,'enabled'=>true,'type'=>'hysteria','port'=>8443,'server_port'=>8443]);
        self::assertNull(app(MachineEntryDomainNodes::class)->choices(101)['bound']);
        if ($mode==='retain') {
            (require database_path('migrations/2026_12_12_210000_create_node_report_address.php'))->up();
            $node=\App\Models\Server::findOrFail(101);
            DB::table('v2_node_report_address')->insert(['node_id'=>101,'machine_id'=>$source['machine']->id,'installation_id'=>str_repeat('a',32),'family'=>'ipv4']);
            DB::transaction(fn()=>\App\Services\Node\NodeAddressSource::apply($node,['mode'=>'service','set_id'=>$set->id,'revision'=>$set->revision],$admin));
            self::assertSame(0,DB::table('v2_node_report_address')->count());
        } else app(MachineEntryDomainNodes::class)->bind(101,0,$set->id,$set->revision,$admin);
        $subscriptions=fn()=>MachineEntryDomainNodes::forSubscription([['id'=>101,'host'=>'manual.test','sni'=>'fixed.test'],['id'=>102,'host'=>$set->hostname]]);
        $keys=fn()=>array_column(MachineEntryDomainNodes::forSubscription([['id'=>101,'host'=>'manual.test','cache_key'=>'101'],
            ['id'=>102,'host'=>$set->hostname,'cache_key'=>'102']]),'cache_key');
        $beforeKeys=$keys();
        $change=app(MachineEntryDomainChange::class);
        $zone=$mode==='cross_zone'?'other.test':'example.test';
        $adopt=str_starts_with($mode,'linjp11');
        $label=$adopt?'linjp11':'next';
        $args=[$admin,$sid,$svc->revision,$set->id,$set->revision,$label,!$adopt && !in_array($mode,['retain','end_transition'],true),$zone,$zone];
        if ($adopt) {
            $old=$this->records;
            $selection=[$member.':A'=>'81001',$peer->id.':A'=>'81002',$member.':AAAA'=>'81003',$peer->id.':AAAA'=>'81004'];
            foreach (['81002'=>'1.0.0.1','81001'=>'1.1.1.1','81004'=>'2606:4700::1191','81003'=>'2606:4700::1190',
                '91001'=>'8.8.4.4','91002'=>'8.8.4.5','91003'=>'8.8.4.6','91004'=>'8.8.4.7','91005'=>'manual'] as $rid=>$value) {
                $this->records[$rid]=['RecordId'=>(string)$rid,'DomainName'=>$zone,'RR'=>$label,'Type'=>$rid===91005?'TXT':(str_contains($value,':')?'AAAA':'A'),
                    'Value'=>$value,'TTL'=>600,'Line'=>$rid===91003?'telecom':'default','Status'=>'ENABLE','Locked'=>$rid===91004,'Remark'=>$rid===91002?'private remark':''];
            }
            $extras=array_diff_key($this->records,$old,array_flip($selection));
            if ($mode==='linjp11_same') {
                $this->records['81001']['Value']=$ips[0];
                $this->records['81001']['TTL']=1;
            }
            $controller=app(\App\Http\Controllers\V2\Admin\Server\MachineFailoverDnsController::class);
            $form=['service_id'=>$sid,'service_revision'=>$svc->revision,'set_id'=>$set->id,'set_revision'=>$set->revision,
                'hostname'=>$label,'withdraw'=>false,'zone'=>$zone,'zone_name'=>$zone];
            $request=fn($data)=>\Illuminate\Http\Request::create('/','POST',$data)->setUserResolver(fn()=>$this->admin);
            $response=$controller->entryPreview($request($form),$change);
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            $preview=$response->getData(true)['data'];
            self::assertSame(9,$preview['total']);
            self::assertCount(8,$preview['records']);
            self::assertStringNotContainsString('private remark',json_encode($preview));
            self::assertSame($ips[0],array_column($preview['slots'],'to','key')[$member.':A']);
            self::assertSame('2606:4700::1113',array_column($preview['slots'],'to','key')[$peer->id.':AAAA']);
            $confirm=fn($ids,$token=null)=>$change->start(...$args,previewToken:$token??$preview['token'],selection:$ids);
            if ($mode==='linjp11') {
                $this->code('dns_foreign_record',fn()=>$change->start(...$args));
                $this->code('entry_inventory_changed',fn()=>$confirm($selection,'tampered'));
                $this->code('entry_inventory_changed',fn()=>$change->start(...array_replace($args,[6=>true]),previewToken:$preview['token'],selection:$selection));
                $this->code('entry_selection_invalid',fn()=>$confirm([]));
                foreach (['81002','81003','91002','91003','91004','91005','99999'] as $wrong)
                    $this->code('entry_selection_invalid',fn()=>$confirm([$member.':A'=>$wrong]+$selection));
                $this->records['91001']['TTL']=601;
                $this->code('entry_inventory_changed',fn()=>$confirm($selection));
                $this->records['91001']['TTL']=600;
            } elseif ($mode==='linjp11_same') {
                $this->code('entry_address_conflict',fn()=>$confirm([$member.':A'=>'91001']+$selection));
            }
            self::assertNull($change->status($admin,$set->id));
            self::assertSame(0,$this->dnsWrites);
            $this->records=array_reverse($this->records,true);
            $confirmed=$form+['confirmed'=>true,'preview_token'=>$preview['token'],'selection'=>$selection];
            $job=$controller->entryStart($request($confirmed),$change)->getData(true)['data'];
            self::assertSame($job,$confirm($selection));
            self::assertSame(0,$this->dnsWrites);
            if ($mode==='linjp11_stale') {
                $this->records['91001']['TTL']=601;
                $this->code('entry_inventory_changed',fn()=>$change->step($admin,$job['id']));
                self::assertNull($change->status($admin,$set->id));
                self::assertSame(9,$change->preview(...$args)['total']);
                self::assertSame(0,$this->dnsWrites);
                return;
            }
            if ($mode==='linjp11_lost') {
                $this->duringDnsWrite=function () {
                    $this->duringDnsWrite=null;
                    throw new \Illuminate\Http\Client\ConnectionException('synthetic update receipt loss');
                };
                try { $change->step($admin,$job['id']); self::fail('missing update receipt'); }
                catch (\App\Services\ServerMachine\Dns\DnsException $e) { self::assertSame('provider_unavailable',$e->getMessage()); }
                self::assertSame(1,$this->dnsWrites);
            }
            if ($mode==='linjp11_drift') {
                $change->step($admin,$job['id']);
                $this->records['81002']['TTL']=601;
                $this->code('dns_ownership_changed',fn()=>$change->step($admin,$job['id']));
                self::assertSame(1,$this->dnsWrites);
                self::assertSame($set->hostname,$subscriptions()[0]['host']);
                return;
            }
        } else $job=$change->start(...$args);
        if ($mode==='lost_ack') {
            $this->mode='entry_lost_ack';
            try { $change->step($admin,$job['id']); self::fail('missing receipt accepted'); }
            catch (\App\Services\ServerMachine\Dns\DnsException $e) {self::assertSame('dns_outcome_unknown',$e->getMessage());}
            $this->code('entry_write_unconfirmed',fn()=>$change->step($admin,$job['id']));
            self::assertSame(1,$this->dnsWrites); self::assertSame($set->hostname,$subscriptions()[0]['host']); return;
        }
        for ($i=$mode==='linjp11_lost'?1:0;$i<4;$i++) {
            $job=$change->step($admin,$job['id']);
            self::assertSame($set->hostname,$subscriptions()[0]['host']);
        }
        if (in_array($mode,['wrong_ttl','missing_aaaa','wrong_line'],true)) {
            if ($mode==='wrong_ttl') $this->records['81001']['TTL']=600;
            elseif ($mode==='wrong_line') $this->records['81001']['Line']='telecom';
            else unset($this->records['81004']);
            $this->code('dns_ownership_changed',fn()=>$change->step($admin,$job['id']));
            self::assertSame($set->hostname,$subscriptions()[0]['host']); self::assertSame(4,$this->dnsWrites); return;
        }
        $job=$change->step($admin,$job['id']);
        self::assertSame([['id'=>101,'host'=>$label.'.'.$zone,'sni'=>'fixed.test'],['id'=>102,'host'=>$set->hostname]],$subscriptions());
        self::assertNotSame($beforeKeys[0],$keys()[0]); self::assertSame($beforeKeys[1],$keys()[1]); self::assertSame('102',$keys()[1]);
        $snap=app(MachineFailoverServiceRegistry::class)->latestSnapshot($sid);
        self::assertSame($label.'.'.$zone,$snap['member_dns_scope']['saved_set']['hostname']);
        self::assertEqualsCanonicalizing(['81001','81002'],array_values($snap['member_dns_scope']['owners']));
        if ($adopt) {
            foreach ($old+$extras as $rid=>$record) self::assertSame($record,$this->records[$rid]);
            foreach ($selection as $key=>$rid) {
                self::assertSame(array_column($preview['slots'],'to','key')[$key],$this->records[$rid]['Value']);
                self::assertSame(1,$this->records[$rid]['TTL']);
            }
            self::assertEqualsCanonicalizing(['81003','81004'],DB::table(MachineMemberIpv6Sync::RECORDS)->pluck('record_id')->all());
        } else self::assertSame(['81001','81002','81003','81004'],array_values(array_column(array_filter($this->records,fn($r)=>($r['RR']??'')==='next'),'RecordId')));
        $binding=app(MachineFailoverManagedDns::class)->find($sid);
        self::assertSame($binding->payload['pin']['hostname'], MachineFailoverManagedDns::memberAllowance($sid)['hostname']);
        app(MachineFailoverManagedDns::class)->assertCurrent($binding,$snap,$admin,$member,initiating:true);
        app(MachineFailoverManagedDns::class)->assertCurrent($binding,$snap,$admin,$member,initiating:true,settingsOnly:true,automaticGeneration:7);
        $wire=$snap['dns_sets'][0];
        $raw=app(\App\Services\ServerMachine\Dns\DnsProviderClient::class)->inspectRecordSet(
            \App\Models\MachineDnsCredential::findOrFail($wire['credential_id']),$wire);
        $managed=app(MachineFailoverManagedDns::class);
        $prior=$managed->applyIdentity($binding,$wire,$raw)[0];
        $planned=['kind'=>'update','member_id'=>$member,'before'=>$prior,'after'=>array_replace($prior,['content'=>'8.8.8.8'])];
        $managed->assertUpdate($binding,array_replace($wire,['ttl'=>1]),$planned,$prior['id']);
        self::assertSame('81001',$prior['id']); self::assertSame($label.'.'.$zone,$prior['hostname']);
        $this->code('managed_dns_identity_changed',fn()=>$managed->assertUpdate($binding,array_replace($wire,['ttl'=>1]),$planned,$pin['id']));
        self::assertSame(7,(int)(clone $prefs)->value('generation'));
        self::assertTrue(\App\Services\ServerMachine\Cloud\MachineMemberDnsExecutionScope::allowsChild($snap,$peer));
        if ($mode==='end_transition') {
            self::assertSame('retained',$job['state']); self::assertSame(4,$this->dnsWrites);
            $job=$change->retire($admin,$job['id']);
        }
        if ($mode==='old_record_changed') {
            $this->records[$pin['id']]['Remark']='now manually managed';
            $this->code('dns_ownership_changed',fn()=>$change->step($admin,$job['id']));
            self::assertSame(4,$this->dnsWrites);return;
        }
        for ($i=0;$i<5;$i++) $job=$change->step($admin,$job['id']);
        self::assertSame($adopt || $mode==='retain'?'retained':'complete',$job['state']);
        self::assertSame($mode==='linjp11_same'?3:($adopt || $mode==='retain'?4:8),$this->dnsWrites);
        self::assertSame($manual,$this->records['95555']);
        self::assertSame($adopt || $mode==='retain',isset($this->records[$pin['id']]));
        if ($mode==='linjp11') {
            $after=$this->records;
            $set->refresh();
            $credential=\App\Models\MachineDnsCredential::findOrFail($set->credential_id);
            $newPin=$binding->payload['pin'];
            $scopeHash=\App\Services\ServerMachine\Cloud\MachineFailoverHandoverEvidence::hash(MachineFailoverMemberDns::scope($newPin));
            $nextTask=(string)Str::uuid();
            for ($n=0;$n<2;$n++) {
                (new \ReflectionMethod(MachineFailoverMemberDns::class,'publish'))->invoke(app(MachineFailoverMemberDns::class),
                    $sid,$peer->id,$nextTask,'9.9.9.12',$scopeHash,$credential,$set->toArray(),$newPin,$ips[0],null,false,null,1);
                (new \ReflectionMethod(MachineMemberIpv6Sync::class,'reconcile'))->invoke(app(MachineMemberIpv6Sync::class),
                    $set,$credential,$peer->id,'2606:4700::1114');
            }
            $after['81002']['Value']='9.9.9.12';
            $after['81004']['Value']='2606:4700::1114';
            self::assertSame($after,$this->records);
            self::assertSame(6,$this->dnsWrites);
        }
        self::assertEmpty($this->posts);
    }
}
