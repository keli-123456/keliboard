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
        (require database_path('migrations/2026_12_12_230000_add_ipv4_observation_evidence.php'))->up();
        Carbon::setTestNow(Carbon::createFromTimestampUTC(30));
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

    private function warm(int $start=40, string $ip=self::IP, string $install='a'): void
    {
        for ($t=$start;$t<=$start+60;$t+=5) $this->sample($t,'ipv4_reachable',$ip,$install);
    }

    private function read(string $view, int $round=1): array
    {
        $r=Request::create('/risk','GET',compact('view','round'));
        $r->setUserResolver(fn()=>(new User())->forceFill(['is_admin'=>true]));
        return (new ObservationController())->index($r)->getData(true)['data'];
    }

    public function test_seal_only_local_contiguous_samples_and_never_recount_a_recovery_or_reused_ip(): void
    {
        $this->sample(100); $this->sample(105,'ipv4_all_failed');
        $this->sample(110,'agent_offline'); $this->sample(115,'ipv4_all_failed');
        $this->sample(115,'ipv4_all_failed'); $this->sample(120,'ipv4_all_failed',self::IP,'sibling');
        self::assertSame(0,(int)DB::table(W::B)->value('failures'));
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
        $this->warm(); $seed=DB::table(W::R)->value('seed');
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
        DB::table(W::D)->delete();
        $send($res); self::assertSame(0,DB::table(W::D)->count());
        DB::table('v2_server')->where('id',10)->update(['show'=>1]);
        self::assertSame(['ordinary.test'],array_column(ServerService::getAvailableServers($u),'host'));
    }

    public function test_roster_freezes_at_first_failure_and_not_all_exposed_accounts_are_hits(): void
    {
        $this->warm(); $id=DB::table(W::R)->value('id'); $q=DB::table(W::D);
        foreach ([1=>101,2=>105,3=>108] as $user=>$t) $q->insert(['user_id'=>$user,'round_id'=>$id,'first_at'=>$t]);
        $this->sample(105,'ipv4_all_failed'); $this->sample(110,'ipv4_all_failed');
        $controller=new ObservationController();
        $read=function ($view) use ($controller,$id) {
            $r=Request::create('/risk','GET',['view'=>$view,'round'=>$id]); $r->setUserResolver(fn()=>(new User())->forceFill(['is_admin'=>true]));
            return $controller->index($r)->getData(true)['data'];
        };
        self::assertSame(1,(int)$read('rounds')['rows'][0]['accounts']);
        self::assertSame([1],array_map('intval',array_column($read('roster')['rows'],'user_id')));
        $this->instance(2,self::NEXT,'b'); $this->warm(120,self::NEXT,'b');
        DB::table(W::D)->insert(['user_id'=>1,'round_id'=>DB::table(W::R)->max('id'),'first_at'=>181]);
        $this->sample(185,'ipv4_all_failed',self::NEXT,'b'); $this->sample(190,'ipv4_all_failed',self::NEXT,'b');
        $accounts=$read('accounts')['rows']; self::assertSame([2,0,0],array_map('intval',array_column($accounts,'hits')));
        self::assertSame(2,(int)$accounts[0]['exposed']);
        self::assertSame(185,(int)$accounts[0]['last_hit']);
    }

    public function test_blank_control_has_no_delivery_and_early_failure_is_excluded_even_after_recovery(): void
    {
        for ($t=40;$t<=95;$t+=5) $this->sample($t);
        $seed=DB::table(W::R)->value('seed');
        $id=1; while (!W::selected($seed,$id)) $id++;
        self::assertSame([],W::offers($this->account($id)));
        self::assertSame('control',$this->read('monitor')['bindings'][0]['state']);
        $this->sample(100,'ipv4_all_failed'); $this->sample(105,'ipv4_all_failed');
        self::assertSame('before_delivery',$this->read('integrity')['rows'][0]['evidence_issue']);
        $this->sample(110); $this->sample(115,'ipv4_all_failed'); $this->sample(120,'ipv4_all_failed');
        self::assertSame('repeat_fault',DB::table(W::B)->value('state'));
        self::assertSame(100,(int)DB::table(W::R)->value('fault_at'));
        self::assertSame(110,(int)DB::table(W::R)->value('recovered_at'));
        $this->sample(125);
        self::assertSame([],W::offers($this->account($id)));
        self::assertSame([], $this->read('accounts')['rows']);
    }

    public function test_stale_baseline_does_not_confirm_failure_or_link_incomplete_rounds(): void
    {
        $this->warm();
        DB::table(W::D)->insert(['round_id'=>1,'user_id'=>4,'first_at'=>101]);
        $this->sample(86500,'ipv4_all_failed'); $this->sample(86505,'ipv4_all_failed');
        self::assertNull(DB::table(W::R)->value('fault_at'));
        $this->sample(86510); $this->sample(86515,'ipv4_all_failed'); $this->sample(86520,'ipv4_all_failed');
        self::assertSame(86515,(int)DB::table(W::R)->value('fault_at'));
        self::assertSame('probe_gap',$this->read('integrity')['rows'][0]['evidence_issue']);
        $row=$this->read('accounts')['rows'][0];
        self::assertSame([1,0,0],[(int)$row['exposed'],(int)$row['hits'],(int)$row['normal_rounds']]);
    }

    public function test_missing_sample_before_any_delivery_restarts_control_in_the_same_round(): void
    {
        $this->warm();
        $this->sample(105,'agent_offline');
        self::assertNull(DB::table(W::R)->value('ready_at'));
        $this->sample(110);
        self::assertSame('control',DB::table(W::B)->value('state'));
        $this->warm(110);
        self::assertSame(1,DB::table(W::R)->count());
        self::assertSame(170,(int)DB::table(W::R)->value('ready_at'));
        self::assertNull(DB::table(W::R)->value('evidence_issue'));
    }

    public function test_pause_ends_review_only_scope_and_resume_does_not_recycle_distributed_ip(): void
    {
        $this->warm(); $ref=\App\Services\ServerMachine\MachineRiskActivity::installationRef(17,'a');
        DB::table(W::D)->insert(['round_id'=>1,'user_id'=>4,'first_at'=>100]);
        Carbon::setTestNow(Carbon::createFromTimestampUTC(101));
        W::configure(10,2,false);
        self::assertSame(101,(int)DB::table(W::R)->value('ended_at'));
        self::assertTrue(W::reviewOnlyEpisode(17,$ref,100));
        self::assertFalse(W::reviewOnlyEpisode(17,$ref,101));
        Carbon::setTestNow(Carbon::createFromTimestampUTC(110));
        W::configure(10,2,true); $this->sample(115);
        self::assertFalse(W::reviewOnlyEpisode(17,$ref,105));
        self::assertSame('reused_ip',DB::table(W::B)->value('state'));
        self::assertSame(1,DB::table(W::R)->count());
    }

    public function test_pause_before_distribution_restarts_control_without_regrouping_or_covering_the_pause(): void
    {
        $this->warm();
        $seed=DB::table(W::R)->value('seed');
        $ref=\App\Services\ServerMachine\MachineRiskActivity::installationRef(17,'a');
        Carbon::setTestNow(Carbon::createFromTimestampUTC(101));
        W::configure(10,2,false);
        Carbon::setTestNow(Carbon::createFromTimestampUTC(110));
        W::configure(10,2,true);
        for ($t=115;$t<=170;$t+=5) $this->sample($t);
        self::assertSame('control',DB::table(W::B)->value('state'));
        self::assertNull(DB::table(W::R)->value('ready_at'));
        $this->sample(175);
        self::assertSame(1,DB::table(W::R)->count());
        self::assertSame($seed,DB::table(W::R)->value('seed'));
        self::assertSame(175,(int)DB::table(W::R)->value('ready_at'));
        self::assertTrue(W::reviewOnlyEpisode(17,$ref,100));
        self::assertFalse(W::reviewOnlyEpisode(17,$ref,105));
        self::assertTrue(W::reviewOnlyEpisode(17,$ref,115));
    }

    public function test_paused_address_cannot_be_claimed_by_another_installation_or_reopened_after_sealing(): void
    {
        $this->sample(40); W::configure(10,2,false);
        $this->instance(2,self::IP,'b'); W::configure(10,2,true);
        $this->sample(45,'ipv4_reachable',self::IP,'b');
        self::assertSame('reused_ip',DB::table(W::B)->value('state'));
        $this->instance(3,self::NEXT,'c');
        $this->sample(50,'ipv4_reachable',self::NEXT,'c');
        $this->sample(55,'ipv4_all_failed',self::NEXT,'c');
        $this->sample(60,'ipv4_all_failed',self::NEXT,'c');
        W::configure(10,2,false); W::configure(10,2,true);
        $this->sample(65,'ipv4_reachable',self::NEXT,'c');
        self::assertSame('reused_ip',DB::table(W::B)->value('state'));
        self::assertSame(2,DB::table(W::R)->count());
    }

    public function test_fast_failure_is_not_another_period_and_healthy_sample_still_breaks_a_streak(): void
    {
        $this->warm();
        $this->sample(105,'ipv4_all_failed'); $this->sample(106,'ipv4_all_failed');
        self::assertSame(1,(int)DB::table(W::B)->value('failures'));
        self::assertSame(105,(int)DB::table(W::B)->value('last_check'));
        self::assertNull(DB::table(W::R)->value('sealed_at'));
        $this->sample(107);
        self::assertSame(0,(int)DB::table(W::B)->value('failures'));
        $this->sample(112,'ipv4_all_failed'); $this->sample(116,'ipv4_all_failed');
        self::assertNull(DB::table(W::R)->value('sealed_at'));
        $this->sample(117,'ipv4_all_failed');
        self::assertSame(112,(int)DB::table(W::R)->value('fault_at'));
        self::assertSame(117,(int)DB::table(W::R)->value('sealed_at'));
    }

    public function test_a_silent_missing_period_resets_failure_and_requires_new_healthy_baseline(): void
    {
        $this->warm();
        DB::table(W::D)->insert(['round_id'=>1,'user_id'=>4,'first_at'=>101]);
        $this->sample(105,'ipv4_all_failed'); $this->sample(115,'ipv4_all_failed'); $this->sample(120,'ipv4_all_failed');
        self::assertSame('waiting',DB::table(W::B)->value('state'));
        self::assertSame(0,(int)DB::table(W::B)->value('failures'));
        self::assertNull(DB::table(W::R)->value('sealed_at'));
        self::assertSame('probe_gap',DB::table(W::R)->value('evidence_issue'));
        self::assertSame(1,DB::table(W::G)->count());
        $this->warm(125);
        self::assertSame('healthy',DB::table(W::B)->value('state'));
        $this->sample(190,'ipv4_all_failed'); $this->sample(195,'ipv4_all_failed');
        self::assertSame('before_delivery',DB::table(W::R)->value('evidence_issue'));
        self::assertSame(0,(int)$this->read('accounts')['rows'][0]['hits']);
    }

    public function test_new_window_requires_fresh_render_and_online_proof_and_keeps_old_receipts(): void
    {
        $this->warm();
        $seed=DB::table(W::R)->value('seed'); $id=1;
        while (!W::selected($seed,$id)) $id++;
        $u=$this->account($id);
        $prepare=function () use ($u) {
            $offers=W::offers($u);
            $renderer=new General($u,ServerService::getAvailableServers($u,$offers));
            $res=$renderer->handle(); $r=Request::create('/subscribe');
            ObservationDelivery::rendered($r,$u,$renderer,$res,$offers);
            return new RequestHandled($r,$res);
        };
        $late=$prepare();
        ObservationDelivery::finish($prepare());
        $proof=['run_id'=>str_repeat('a',32),'revision'=>1,'users'=>[$id],'sampled_at'=>101];
        ObservationDelivery::online(17,10,'a',$proof,102);
        $this->sample(105,'agent_offline'); $this->sample(110,'probe_unknown');
        $this->sample(115);
        self::assertSame('control',DB::table(W::B)->value('state'));
        self::assertSame([],W::offers($u));
        $this->warm(115);
        self::assertSame('healthy',DB::table(W::B)->value('state'));
        self::assertSame(1,(int)$this->read('integrity')['rows'][0]['resumptions']);
        self::assertSame(1,DB::table(W::G)->count());
        self::assertSame(105,(int)DB::table(W::G)->value('started_at'));
        self::assertSame(175,(int)DB::table(W::G)->value('resumed_at'));
        self::assertSame($seed,DB::table(W::R)->value('seed'));
        ObservationDelivery::finish($late);
        self::assertNull(DB::table(W::D)->value('renewed_at'));
        self::assertNull($this->read('roster')['rows'][0]['online_at']);
        ObservationDelivery::online(17,10,'a',['sampled_at'=>176]+$proof,177);
        self::assertNull(DB::table(W::D)->value('renewed_online_at'));
        Carbon::setTestNow(Carbon::createFromTimestampUTC(177));
        ObservationDelivery::finish($prepare());
        self::assertNull($this->read('roster')['rows'][0]['online_at']);
        ObservationDelivery::online(17,10,'a',['sampled_at'=>178]+$proof,179);
        $this->sample(180);
        ObservationDelivery::finish($prepare());
        $d=DB::table(W::D)->first();
        self::assertSame([100,102,177,179],[(int)$d->first_at,(int)$d->online_at,(int)$d->renewed_at,(int)$d->renewed_online_at]);
        $this->sample(185,'ipv4_all_failed'); $this->sample(190,'ipv4_all_failed');
        $row=$this->read('accounts')['rows'][0];
        self::assertSame([1,1,1],[(int)$row['exposed'],(int)$row['hits'],(int)$row['online_hits']]);
    }

    public function test_only_verified_same_installation_online_after_delivery_and_before_fault_counts(): void
    {
        $this->warm();
        DB::table(W::D)->insert(['round_id'=>1,'user_id'=>4,'first_at'=>101]);
        $proof=['run_id'=>str_repeat('a',32),'revision'=>1,'users'=>[4,5],'sampled_at'=>102];
        ObservationDelivery::online(17,10,'sibling',$proof,103);
        ObservationDelivery::online(17,11,'a',$proof,103);
        ObservationDelivery::online(99,10,'a',$proof,103);
        ObservationDelivery::online(17,10,'a',['run_id'=>'invalid']+$proof,103);
        ObservationDelivery::online(17,10,'a',['sampled_at'=>101]+$proof,103);
        self::assertNull(DB::table(W::D)->value('online_at'));
        ObservationDelivery::online(17,10,'a',$proof,103);
        ObservationDelivery::online(17,10,'a',$proof,104);
        self::assertSame(1,DB::table(W::D)->count());
        self::assertSame(103,(int)$this->read('roster')['rows'][0]['online_at']);
        DB::table(W::D)->insert(['round_id'=>1,'user_id'=>5,'first_at'=>102,'online_at'=>105]);
        $this->sample(105,'ipv4_all_failed'); $this->sample(110,'ipv4_all_failed');
        self::assertSame([1,0],array_map('intval',array_column($this->read('accounts')['rows'],'online_hits')));
        self::assertNull($this->read('roster')['rows'][1]['online_at']);
        self::assertSame(1,(int)$this->read('integrity')['rows'][0]['verified_online']);
    }

    public function test_normal_comparison_requires_full_day_for_each_account_not_just_ip_age(): void
    {
        $this->warm();
        foreach ([4=>101,5=>102] as $user=>$t) DB::table(W::D)->insert(['user_id'=>$user,'round_id'=>1,'first_at'=>$t]);
        // Move to the final two samples of a continuous 24-hour sequence.
        DB::table(W::B)->update(['last_check'=>86495,'baseline'=>86495,'valid_until'=>86510]);
        $this->sample(86500);
        self::assertSame(0,(int)$this->read('integrity')['rows'][0]['normal_accounts']);
        $this->sample(86501);
        self::assertSame([1,0],array_map('intval',array_column($this->read('accounts')['rows'],'normal_rounds')));
        self::assertSame(['normal','unknown'],array_column($this->read('roster')['rows'],'outcome'));
        $this->sample(86506,'ipv4_all_failed'); $this->sample(86511,'ipv4_all_failed');
        self::assertSame([0,0],array_map('intval',array_column($this->read('accounts')['rows'],'normal_rounds')));
    }

    public function test_legacy_history_survives_migration_and_rollback_but_is_never_complete_evidence(): void
    {
        $this->warm();
        DB::table(W::D)->insert(['round_id'=>1,'user_id'=>4,'first_at'=>101]);
        $this->sample(105,'ipv4_all_failed'); $this->sample(110,'ipv4_all_failed');
        self::assertSame(1,(int)$this->read('accounts')['rows'][0]['hits']);
        $migration = require database_path('migrations/2026_12_12_230000_add_ipv4_observation_evidence.php');
        $migration->down();
        self::assertTrue(W::supported());
        self::assertFalse(W::auditReady());
        self::assertSame([],W::offers($this->account(4)));
        self::assertSame(1,DB::table(W::D)->count());
        $migration->up();
        self::assertSame('legacy',$this->read('integrity')['rows'][0]['evidence_issue']);
        self::assertSame(0,(int)$this->read('accounts')['rows'][0]['hits']);
        self::assertSame('unknown',$this->read('roster')['rows'][0]['outcome']);
    }

    public function test_rendered_response_survives_failed_delivery_write_and_incomplete_round_cannot_be_linked(): void
    {
        $this->warm();
        $id=1; $seed=DB::table(W::R)->value('seed');
        while (!W::selected($seed,$id)) $id++;
        $u=$this->account($id); $offers=W::offers($u);
        $renderer=new General($u,ServerService::getAvailableServers($u,$offers));
        $res=$renderer->handle(); $r=Request::create('/subscribe');
        ObservationDelivery::rendered($r,$u,$renderer,$res,$offers);
        DB::statement("CREATE TRIGGER reject_receipt BEFORE INSERT ON ".W::D." BEGIN SELECT RAISE(FAIL,'unavailable'); END");
        ObservationDelivery::finish(new RequestHandled($r,$res));
        self::assertSame(200,$res->getStatusCode());
        self::assertSame('delivery_unconfirmed',DB::table(W::R)->value('evidence_issue'));
        self::assertSame([],W::offers($u));
        $this->sample(105,'ipv4_all_failed'); $this->sample(110,'ipv4_all_failed');
        self::assertSame('excluded',DB::table(W::B)->value('state'));
        self::assertSame([],$this->read('accounts')['rows']);
    }

    public function test_collector_excludes_other_node_address_sources_without_autoloading_web_editors(): void
    {
        $autoload = static function (string $class): void {
            if (in_array($class, [\App\Services\Node\NodeCloudflare::class,\App\Services\Node\NodeAddressSource::class], true)) {
                throw new \LogicException('Web class not available in collector');
            }
        };
        spl_autoload_register($autoload,true,true);
        try {
            foreach (['v2_node_cf_entry','v2_node_report_address'] as $table) {
                DB::statement("CREATE TABLE $table (node_id int)");
                self::assertSame(1,W::candidates()->count());
                DB::table($table)->insert(['node_id'=>10]);
                self::assertSame(0,W::candidates()->count());
                DB::table($table)->delete();
            }
        } finally {
            spl_autoload_unregister($autoload);
        }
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
        $observer->expects(self::exactly(3))->method('observationNodeSample')->willReturnCallback(static function () {
            $at = now()->timestamp;
            return ['checked_at'=>$at,'interval'=>5, 'valid_until'=>120,'installation_id'=>'a',
                'context_key'=>hash('sha256','test'),'reason'=>$at === 100 ? 'ipv4_reachable' : 'ipv4_all_failed',
                'targets'=>[['source_ip'=>self::IP,'status'=>$at === 100 ? 'reachable' : 'unreachable']]];
        });
        $collector=new \App\Services\ServerMachine\Cloud\MachineFailoverSourceCollector($observer,app(\App\Services\ServerMachine\Cloud\MachineFailoverServiceRegistry::class));
        $guard = $collector->databaseGuard('');
        $writes = 0;
        DB::connection()->beforeExecuting(function ($sql) use ($guard, &$writes) {
            if (!preg_match('/^(insert|update|delete)/i', $sql)) return;
            $writes++;
            $guard(str_replace('"', chr(96), $sql));
            foreach (['delete from `v2_risk_observer_round`', 'update `v2_risk_observer` set `enabled` = ? where `id` = ?',
                'insert into `v2_risk_observer_delivery` (id) values (?)', 'update `v2_machine_failover_plan` set status = ?',
                'update `v2_user` set `uuid` = ? where `id` = ?'] as $forbidden) {
                try { $guard($forbidden); self::fail($forbidden); }
                catch (\LogicException $e) { self::assertSame('collector_database_scope_rejected', $e->getMessage()); }
            }
        });
        self::assertSame([], $collector->tick()['errors']);
        self::assertSame([], $collector->tick()['errors']);
        foreach ([105, 110] as $at) {
            Carbon::setTestNow(Carbon::createFromTimestampUTC($at));
            self::assertSame([], $collector->tick()['errors']);
        }
        self::assertGreaterThan(3, $writes);
        self::assertSame(110, DB::table(W::R)->value('sealed_at'));
        $guard('update `v2_machine_failover_plan` set status = ?');
        try { $guard('update `v2_risk_observer` set `state` = ? where `id` = ?'); self::fail('review guard leaked'); }
        catch (\LogicException $e) { self::assertSame('collector_database_scope_rejected', $e->getMessage()); }
        self::assertSame(1,DB::table(W::R)->count());
        self::assertSame(0,DB::table('v2_machine_failover_execution')->count());
        self::assertSame(0,DB::table('v2_machine_failover_service_auto')->count());
    }

    public function test_policy_lock_skips_busy_rows_on_supported_engines(): void
    {
        $method = new \ReflectionMethod(\App\Services\ServerMachine\Cloud\MachineFailoverSourceCollector::class, 'policyRead');
        foreach ([['8.0.36', false, true], ['5.7.44', false, false], ['10.11.6', true, true], ['10.2.9', true, false]] as [$version,$maria,$skip]) {
            $db = $this->createMock(\Illuminate\Database\MySqlConnection::class);
            $db->method('getDriverName')->willReturn('mysql');
            $db->method('getServerVersion')->willReturn($version);
            $db->method('isMaria')->willReturn($maria);
            [$lock, $select] = $method->invoke(null, $db);
            self::assertSame($skip ? 'for update nowait' : true, $lock);
            self::assertSame($version === '5.7.44' ? '/*+ MAX_EXECUTION_TIME(75) */ *' : null, $select);
        }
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
