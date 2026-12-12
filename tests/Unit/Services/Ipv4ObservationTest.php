<?php

namespace Tests\Unit\Services;

use App\Http\Controllers\V2\Admin\ObservationController;
use App\Models\User;
use App\Protocols\General;
use App\Services\RiskCenter\Ipv4Observation as W;
use App\Services\RiskCenter\ObservationDelivery;
use App\Services\ServerService;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

final class Ipv4ObservationTest extends TestCase
{
    use InteractsWithInMemoryDatabase;
    private int $seq = 0;
    private const IP = '8.8.8.8', NEXT = '9.9.9.9';

    protected function setUp(): void
    {
        parent::setUp(); $this->setUpInMemoryDatabase(); $this->bindJsonResponseFactory(); $this->bindTestSettings([]);
        foreach ([
            'server'=>'id integer primary key, machine_id int, enabled int, show int, host text, name text, type text, group_ids text, sort int, port text, protocol_settings text',
            'machine_failover_member'=>'id int,service_id int,policy_id int,machine_id int,policy_revision int,enabled int,name text',
            'machine_failover_policy'=>'id int,revision int,machine_id int,dns_credential_id int',
            'machine_failover_service'=>'id int,name text', 'machine_failover_dns_set'=>'service_id int',
            'node_entry_domain'=>'node_id int,hostname text',
            'machine_owned_instance'=>'id int,policy_id int,active_policy_id int,ip text,task_id text,status text,installation_id text',
            'machine_provision_task'=>'id text,status text,machine_id int,installation_id text',
        ] as $table=>$definition) DB::statement("CREATE TABLE v2_$table ($definition)");
        (require database_path('migrations/2026_12_12_180000_create_ipv4_observation_rounds.php'))->up();
        $template = ['id'=>10,'machine_id'=>17,'show'=>0,'enabled'=>1,'host'=>'hidden.invalid','name'=>'watch','group_ids'=>'["1"]',
            'port'=>'443','type'=>'shadowsocks','protocol_settings'=>'{"cipher":"aes-128-gcm"}'];
        DB::table('v2_server')->insert([$template,['id'=>11,'show'=>1,'host'=>'ordinary.test']+$template]);
        DB::table('v2_machine_failover_policy')->insert(['id'=>12,'revision'=>1,'machine_id'=>17]);
        DB::table('v2_machine_failover_service')->insert(['id'=>1,'name'=>'test']);
        DB::table('v2_machine_failover_member')->insert(['id'=>2,'policy_id'=>12,'policy_revision'=>1,'service_id'=>1,'machine_id'=>17,'enabled'=>1,'name'=>'source']);
        $this->instance(1,self::IP,'a');
        W::configure(10,2,true);
    }

    private function instance($id,$ip,$install): void
    {
        DB::table('v2_machine_owned_instance')->update(['active_policy_id'=>null,'status'=>'retained']);
        DB::table('v2_machine_owned_instance')->insert(['id'=>$id,'policy_id'=>12,'active_policy_id'=>12,'task_id'=>"t$id",'ip'=>$ip,'installation_id'=>$install,'status'=>'active']);
        DB::table('v2_machine_provision_task')->insert(['id'=>"t$id",'status'=>'accepted','machine_id'=>17,'installation_id'=>$install]);
    }

    private function sample(int $at,string $reason='ipv4_reachable',string $ip=self::IP,string $install='a',string $ctx='first'): void
    {
        Carbon::setTestNow(Carbon::createFromTimestampUTC($at));
        W::sample(12,1,++$this->seq,2,['checked_at'=>$at,'valid_until'=>$at+15,'interval'=>5,
            'installation_id'=>$install,'context_key'=>hash('sha256',$ctx),'reason'=>$reason,
            'targets'=>[['source_ip'=>$ip,'status'=>$reason==='ipv4_reachable'?'reachable':'unreachable']]]);
    }

    protected function tearDown(): void { Carbon::setTestNow(); parent::tearDown(); }

    public function test_seal_only_local_contiguous_samples_and_never_recount_a_recovery_or_reused_ip(): void
    {
        $this->sample(100); $this->sample(105,'ipv4_all_failed');
        $this->sample(110,'agent_offline'); $this->sample(115,'ipv4_all_failed');
        $this->sample(115,'ipv4_all_failed'); $this->sample(120,'ipv4_all_failed',self::IP,'sibling');
        self::assertSame(1,(int)DB::table(W::B)->value('failures'));
        $this->sample(125,'probe_unknown'); self::assertNull(DB::table(W::R)->value('sealed_at'));
        $this->sample(130,'ipv4_all_failed',ctx:'changed'); $this->sample(135,'ipv4_all_failed',ctx:'changed');
        self::assertNull(DB::table(W::R)->value('sealed_at'));
        $this->sample(140,ctx:'changed'); $this->sample(145,'ipv4_all_failed',ctx:'changed'); $this->sample(150,'ipv4_all_failed',ctx:'changed');
        $round=DB::table(W::R)->first();
        self::assertSame([145,150],[(int)$round->fault_at,(int)$round->sealed_at]);
        $this->sample(155,ctx:'changed'); self::assertSame(155,(int)DB::table(W::R)->value('recovered_at'));
        self::assertSame(1,DB::table(W::R)->count());
        $this->instance(2,self::NEXT,'b'); DB::table('v2_machine_provision_task')->where('id','t2')->update(['status'=>'awaiting_acceptance']);
        $this->sample(160,'ipv4_reachable',self::NEXT,'b'); self::assertSame(1,DB::table(W::R)->count());
        DB::table('v2_machine_provision_task')->where('id','t2')->update(['status'=>'accepted']);
        $this->sample(165,'ipv4_all_failed',self::NEXT,'b'); self::assertSame(1,DB::table(W::R)->count());
        $this->sample(170,'ipv4_reachable',self::NEXT,'b'); $second=DB::table(W::R)->orderByDesc('id')->first();
        self::assertSame(self::NEXT,$second->ip); self::assertNotSame($round->seed,$second->seed);
        $this->instance(3,self::IP,'c'); $this->sample(175,'ipv4_reachable',self::IP,'c');
        self::assertSame('reused_ip',DB::table(W::B)->value('state')); self::assertSame(2,DB::table(W::R)->count());
    }

    private function account(int $id,int $group=1): User
    {
        return (new User())->forceFill(['id'=>$id,'group_id'=>$group,'uuid'=>'synthetic','token'=>'synthetic']);
    }

    public function test_hidden_subscription_projection_group_permissions_and_rendered_200_only(): void
    {
        $this->sample(100); $seed=DB::table(W::R)->value('seed');
        $id=1; while (!W::selected($seed,$id)) $id++;
        $other=1; while (W::selected($seed,$other)) $other++;
        $u=$this->account($id); $offers=W::offers($u); self::assertSame(self::IP,$offers[10]['ip']);
        self::assertSame([],W::offers($this->account($other)));
        self::assertSame([],ServerService::getAvailableServers($this->account($id,2),$offers));
        self::assertSame(['ordinary.test'],array_column(ServerService::getAvailableServers($u),'host'));
        $servers=ServerService::getAvailableServers($u,$offers);
        self::assertEqualsCanonicalizing([self::IP,'ordinary.test'],array_column($servers,'host'));
        $renderer=new General($u,$servers); $res=$renderer->handle(); $r=Request::create('/subscribe');
        $send=function ($response) use ($r,$u,$renderer,$res,$offers) {
            ObservationDelivery::rendered($r,$u,$renderer,$res,$offers);
            ObservationDelivery::finish(new RequestHandled($r,$response));
        };
        $send(response('denied',403)); self::assertSame(0,DB::table(W::D)->count());
        $send($res); $send($res); self::assertSame(1,DB::table(W::D)->count());
        self::assertSame($id,(int)DB::table(W::D)->value('user_id'));
        W::configure(10,2,false); self::assertSame([],W::offers($u));
        DB::table('v2_server')->where('id',10)->update(['show'=>1]);
        self::assertSame(['ordinary.test'],array_column(ServerService::getAvailableServers($u),'host'));
    }

    public function test_roster_freezes_at_first_failure_and_not_all_exposed_accounts_are_hits(): void
    {
        $this->sample(100); $id=DB::table(W::R)->value('id'); $q=DB::table(W::D);
        foreach ([1=>101,2=>105,3=>108] as $user=>$t) $q->insert(['user_id'=>$user,'round_id'=>$id,'first_at'=>$t]);
        $this->sample(105,'ipv4_all_failed'); $this->sample(110,'ipv4_all_failed');
        $controller=new ObservationController();
        $read=function ($view) use ($controller,$id) {
            $r=Request::create('/risk','GET',['view'=>$view,'round'=>$id]); $r->setUserResolver(fn()=>(new User())->forceFill(['is_admin'=>true]));
            return $controller->index($r)->getData(true)['data'];
        };
        self::assertSame(1,(int)$read('rounds')['rows'][0]['accounts']);
        self::assertSame([1],array_map('intval',array_column($read('roster')['rows'],'user_id')));
        $this->instance(2,self::NEXT,'b'); $this->sample(120,'ipv4_reachable',self::NEXT,'b');
        DB::table(W::D)->insert(['user_id'=>1,'round_id'=>DB::table(W::R)->max('id'),'first_at'=>121]);
        $this->sample(125,'ipv4_all_failed',self::NEXT,'b'); $this->sample(130,'ipv4_all_failed',self::NEXT,'b');
        $accounts=$read('accounts')['rows']; self::assertSame([2,0,0],array_map('intval',array_column($accounts,'hits')));
        self::assertSame(2,(int)$accounts[0]['exposed']);
    }

    public function test_no_dns_candidates_shared_public_addresses_and_legacy_automatic_actions_are_excluded(): void
    {
        $this->sample(100);
        $ref=\App\Services\ServerMachine\MachineRiskActivity::installationRef(...);
        self::assertTrue(W::reviewOnlyEpisode(17,$ref(17,'a'),100));
        self::assertFalse(W::reviewOnlyEpisode(17,$ref(17,'sibling'),100));
        self::assertFalse(W::reviewOnlyEpisode(99,$ref(17,'a'),100));
        DB::table('v2_machine_failover_dns_set')->insert(['service_id'=>1]);
        self::assertSame(0,W::candidates()->count());
        $this->sample(105,'ipv4_all_failed'); $this->sample(110,'ipv4_all_failed');
        self::assertNull(DB::table(W::R)->value('sealed_at'));
        DB::table('v2_machine_failover_dns_set')->delete();
        $this->instance(2,self::NEXT,'b');
        DB::table('v2_server')->where('id',11)->update(['host'=>self::NEXT]);
        $this->sample(115,'ipv4_reachable',self::NEXT,'b'); self::assertSame(1,DB::table(W::R)->count());
    }

    public function test_final_endpoint_fields_not_names_comments_or_routing_match(): void
    {
        self::assertTrue(ObservationDelivery::supportsRenderer(\App\Protocols\General::class));
        self::assertFalse(ObservationDelivery::supportsRenderer('Vendor\\Protocols\\General'));
        self::assertFalse(ObservationDelivery::supportsRenderer('App\\Protocols\\Custom'));
        foreach ([
            ['ClashMeta',"proxies:\n  - {name: 8.8.8.8, server: 9.9.9.9}\nrules: []"],
            ['SingBox','{"outbounds":[{"server":"9.9.9.9","tls":{"server_name":"8.8.8.8"}}]}'],
            ['KeliCore','{"outbounds":[{"server":"9.9.9.9","tag":"8.8.8.8"}]}'],
            ['Shadowsocks','{"servers":[{"server":"9.9.9.9","remarks":"8.8.8.8"}]}'],
            ['Surge',"[Proxy]\n8.8.8.8 = ss, 9.9.9.9, 443, password=test\n[Rule]\nDIRECT=ss,8.8.8.8,443"],
            ['General',base64_encode('vmess://'.base64_encode('{"add":"9.9.9.9","ps":"8.8.8.8"}'))],
            ['QuantumultX',base64_encode('shadowsocks=9.9.9.9:443, tag=8.8.8.8')],
            ['Shadowrocket',base64_encode('vmess://'.base64_encode('auto:test@9.9.9.9:443').'?remarks=8.8.8.8')],
        ] as [$format,$body]) self::assertSame([self::NEXT=>true],ObservationDelivery::hosts($format,$body),$format);
    }

    public function test_dedicated_collector_reads_without_auto_service_or_execution_and_never_touches_planner(): void
    {
        DB::statement('CREATE TABLE v2_machine_failover_service_auto (service_id int,enabled int)');
        DB::statement('CREATE TABLE v2_machine_failover_execution (service_id int,status text)');
        config(['machine_failover'=>require config_path('machine_failover.php'),
            'machine_provision'=>require config_path('machine_provision.php'),
            'machine_acceptance'=>require config_path('machine_acceptance.php'),
            'machine_failover.operator_enabled'=>true,
            'queue.connections.redis_failover_operator'=>['driver'=>'redis','retry_after'=>100,'block_for'=>null]]);
        Carbon::setTestNow(Carbon::createFromTimestampUTC(100));
        $observer=$this->createMock(\App\Services\ServerMachine\Cloud\MachineFailoverObserver::class);
        $observer->expects(self::never())->method('collectLocked');
        $observer->expects(self::once())->method('observationNodeSample')->willReturn(['checked_at'=>100,'interval'=>5,
            'valid_until'=>120,'installation_id'=>'a','context_key'=>hash('sha256','test'),'reason'=>'ipv4_reachable',
            'targets'=>[['source_ip'=>self::IP,'status'=>'reachable']]]);
        $collector=new \App\Services\ServerMachine\Cloud\MachineFailoverSourceCollector($observer,app(\App\Services\ServerMachine\Cloud\MachineFailoverServiceRegistry::class));
        self::assertSame([], $collector->tick()['errors']);
        self::assertSame([], $collector->tick()['errors']);
        self::assertSame(1,DB::table(W::R)->count());
        self::assertSame(0,DB::table('v2_machine_failover_execution')->count());
        self::assertSame(0,DB::table('v2_machine_failover_service_auto')->count());
    }

    public function test_review_endpoints_require_admin_and_pending_round_does_not_expose_seed(): void
    {
        $this->sample(100); $c=new ObservationController();
        $request=Request::create('/risk','GET'); $request->setUserResolver(fn()=>$this->account(3));
        foreach (['index','configure'] as $method) {
            try { $c->$method($request); self::fail('admin required'); }
            catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { self::assertSame(403,$e->getStatusCode()); }
        }
        $request->setUserResolver(fn()=>(new User())->forceFill(['is_admin'=>true]));
        $row=$c->index($request)->getData(true)['data']['rows'][0];
        self::assertArrayNotHasKey('seed',$row); self::assertArrayNotHasKey('installation_id',$row);
        self::assertSame(0,(int)$row['accounts']);
    }
}
