<?php

declare(strict_types=1);
namespace Tests\Unit\Services;

use App\Http\Requests\Admin\ServerSave;
use App\Models\MachineDnsCredential;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Protocols\General;
use App\Services\Node\CloudflareEntrySync;
use App\Services\Node\CloudflareWsProbe;
use App\Services\Node\NodeCloudflare;
use App\Services\Node\ServerConfigHistoryService;
use App\Services\NodeRealtime\NodeRealtimePublisher;
use App\Services\ServerMachine\Cloud\MachineFailoverDnsRegistry;
use App\Services\ServerMachine\Cloud\MachineFailoverServiceRegistry;
use App\Services\ServerMachine\Dns\DnsException;
use App\Services\ServerMachine\MachineAddressInventory;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

final class NodeCloudflareTest extends TestCase
{
    use InteractsWithInMemoryDatabase;

    private array $writes = [];
    private array $rules = [];
    private array $records = [];
    private bool $phase = true;
    private bool $lost = false;
    private bool $tls = true;
    private bool $ws = true;
    private array $input;
    private const ZONE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const SET = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const RULE = 'cccccccccccccccccccccccccccccccc';
    private const RECORD = 'dddddddddddddddddddddddddddddddd';
    private ServerConfigHistoryService $history;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInMemoryDatabase();
        $this->bindJsonResponseFactory();
        config(['app.key'=>str_repeat('k',32)]);
        app()->instance('encrypter',new Encrypter(str_repeat('k',32),'AES-256-CBC'));
        app()->instance(NodeRealtimePublisher::class,$this->createMock(NodeRealtimePublisher::class));
        DB::statement('PRAGMA foreign_keys=ON');
        DB::statement('CREATE TABLE v2_server(id integer primary key, runtime text, machine_id integer, type text, name text, host text, port text, rate float, server_port integer, enabled integer default 1, protocol_settings text, created_at int, updated_at int)');
        DB::statement('CREATE TABLE v2_user(id integer primary key, is_admin integer,banned integer)');
        DB::table('v2_user')->insert(['id'=>9,'is_admin'=>1,'banned'=>0]);
        foreach (['2026_10_27_000001_create_server_config_revisions','2026_11_05_160000_create_machine_dns_tables',
            '2026_12_12_220000_create_node_cloudflare_entries'] as $name) {
            (require database_path("migrations/$name.php"))->up();
        }
        $credential=MachineDnsCredential::create(['name'=>'demo','provider'=>'cloudflare','credentials'=>['api_token'=>'fixture-only']]);
        $this->input=['type'=>'trojan','host'=>'origin.example.test','name'=>'Test','port'=>'443','server_port'=>15555,'rate'=>1,
            'protocol_settings'=>['network'=>'ws','network_settings'=>['path'=>'/live'],'allow_insecure'=>false],
            'cf_entry'=>['confirmed'=>true,'enabled'=>true,'credential_id'=>$credential->id,'zone_id'=>self::ZONE,
                'zone_name'=>'example.test','label'=>'edge']];
        $this->history=new ServerConfigHistoryService();
        Http::swap(new Factory());
        Http::preventStrayRequests();
        Http::fake(fn($r)=>$this->api($r));
        $probe=$this->createMock(CloudflareWsProbe::class);
        $probe->method('verify')->willReturnCallback(function($name,$path){
            self::assertSame(['edge.example.test','/live'],[$name,$path]);
            if (!$this->ws) throw new DnsException('ws_failed');
        });
        app()->instance(CloudflareWsProbe::class,$probe);
    }

    private function api($request)
    {
        $base='https://api.cloudflare.com/client/v4/zones/'.self::ZONE;
        if (!str_starts_with($request->url(),$base)) return Http::response([],403);
        $path=explode('?',substr($request->url(),strlen($base)))[0];
        $method=$request->method();
        $set=['id'=>self::SET,'phase'=>'http_request_origin','kind'=>'zone'];
        $meta=[];
        if ($method==='GET') {
            $result=match ($path) {
                ''=>['id'=>self::ZONE,'name'=>'example.test','status'=>'active'],
                '/settings/ssl'=>['value'=>$this->tls?'strict':'flexible'],
                '/settings/websockets'=>['value'=>'on'],
                '/rulesets'=>$this->phase?[$set]:[],
                '/rulesets/'.self::SET=>$set+['rules'=>array_values($this->rules)],
                '/dns_records'=>array_values($this->records),
            };
            if ($path==='/dns_records') $meta=['result_info'=>['page'=>1,'per_page'=>50,'total_pages'=>1,'total_count'=>count($result)]];
        } else {
            $body=$request->data();
            $this->writes[]=[$method,$path];
            if (str_starts_with($path,'/rulesets')) {
                if ($path==='/rulesets') {
                    $this->phase=true;
                    $body=$body['rules'][0];
                }
                if ($method==='DELETE') unset($this->rules[self::RULE]);
                else $this->rules[self::RULE]=['id'=>self::RULE]+$body;
            } else {
                if ($method==='DELETE') unset($this->records[self::RECORD]);
                else $this->records[self::RECORD]=['id'=>self::RECORD]+$body;
            }
            if ($this->lost) {
                $this->lost=false;
                return Http::response([],503);
            }
            $result=['id'=>self::SET];
        }
        return Http::response(['success'=>true,'result'=>$result]+$meta);
    }

    private function create(): Server
    {
        return $this->history->persist(null,ServerSave::validateSnapshot($this->input),9);
    }

    private function tick(): ?string
    {
        DB::table(NodeCloudflare::TABLE)->update(['due_at'=>0]);
        app(CloudflareEntrySync::class)->sync(1);
        return DB::table(NodeCloudflare::TABLE)->value('state');
    }

    public function test_create_verify_update_port_and_withdraw_only_owned_resources(): void
    {
        $this->rules['manual']=['expression'=>'(http.host eq "other.example.test")','ref'=>'manual'];
        $node=$this->create();
        $servers=[$node->toArray(),['id'=>8,'host'=>'other.example.test']];
        self::assertSame([], $this->writes);
        self::assertSame([$servers[1]],NodeCloudflare::project($servers));
        self::assertSame('active',$this->tick());
        $entry=NodeCloudflare::project($servers)[0];
        self::assertSame('edge.example.test',$entry['host']);
        self::assertSame($entry['host'],$entry['protocol_settings']['server_name']);
        self::assertSame($entry['host'],$entry['protocol_settings']['network_settings']['headers']['Host']);
        $uri = General::buildTrojan('test', $entry);
        self::assertSame('edge.example.test', parse_url($uri, PHP_URL_HOST));
        self::assertSame(443, parse_url($uri, PHP_URL_PORT));
        parse_str(parse_url($uri, PHP_URL_QUERY), $params);
        self::assertSame(['edge.example.test','edge.example.test','ws','/live','0'],
            [$params['sni'],$params['host'],$params['type'],$params['path'],$params['allowInsecure']]);
        self::assertStringNotContainsString('origin.example.test', $uri);
        self::assertSame('origin.example.test',$node->fresh()->host);
        $rule=$this->rules[self::RULE];
        self::assertSame(15555,$rule['action_parameters']['origin']['port']);
        self::assertSame('(http.host eq "edge.example.test" and http.request.uri.path eq "/live")',$rule['expression']);
        self::assertTrue($this->records[self::RECORD]['proxied']);
        self::assertSame('CNAME',$this->records[self::RECORD]['type']);
        self::assertStringNotContainsString('fixture-only',json_encode(NodeCloudflare::view($node->id)));
        self::assertSame('active',$this->tick());
        self::assertCount(2,$this->writes);
        $this->history->persist($node->id,['server_port'=>16666],9);
        self::assertSame('active',$this->tick());
        self::assertSame(['PATCH','/rulesets/'.self::SET.'/rules/'.self::RULE],$this->writes[2]);
        self::assertSame(16666,$this->rules[self::RULE]['action_parameters']['origin']['port']);
        $this->history->persist($node->id,['cf_entry'=>['enabled'=>false,'confirmed'=>true]],9);
        self::assertSame($servers,NodeCloudflare::project($servers));
        self::assertNull($this->tick());
        self::assertSame([['DELETE','/dns_records/'.self::RECORD],['DELETE','/rulesets/'.self::SET.'/rules/'.self::RULE]],array_slice($this->writes,3));
        self::assertSame(['manual'],array_keys($this->rules));
    }

    public function test_lost_reply_and_new_phase_are_reconciled_without_duplicate_creation(): void
    {
        $this->phase=false;
        $this->lost=true;
        $this->input['host']='8.8.8.8';
        $node=$this->create();
        self::assertSame('provider_unavailable',$this->tick());
        self::assertSame('active',$this->tick());
        self::assertSame([['POST','/rulesets'],['POST','/dns_records']],$this->writes);
        self::assertSame('A',$this->records[self::RECORD]['type']);
        $this->history->persist($node->id,['host'=>'1.1.1.1'],9);
        self::assertSame('active',$this->tick());
        self::assertSame(['PATCH','/dns_records/'.self::RECORD],$this->writes[2]);
        $this->records[self::RECORD]['content']='9.9.9.9';
        $node->delete();
        self::assertSame('dns_conflict',$this->tick());
        self::assertCount(3,$this->writes);
    }

    public function test_zone_without_strict_tls_and_existing_manual_record_never_write(): void
    {
        $this->tls=false;
        $this->create();
        self::assertSame('ssl_required',$this->tick());
        $this->tls=true;
        $this->records[]=['name'=>'edge.example.test','type'=>'A','id'=>self::RECORD,'content'=>'1.1.1.1','ttl'=>1,'proxied'=>true];
        self::assertSame('dns_conflict',$this->tick());
        self::assertSame([],$this->writes);
    }

    public function test_only_selected_agent_updates_origin_and_missing_samples_never_publish_the_stored_host(): void
    {
        DB::statement('CREATE TABLE v2_server_machine(id integer primary key, token text, is_active integer)');
        DB::table('v2_server_machine')->insert(['id'=>17,'token'=>'local-fixture','is_active'=>1]);
        DB::statement('CREATE TABLE v2_node_entry_domain(node_id integer primary key,set_id integer,hostname text,admin_id integer)');
        (require database_path('migrations/2026_12_12_210000_create_node_report_address.php'))->up();
        app()->instance(MachineFailoverServiceRegistry::class,$this->createMock(MachineFailoverServiceRegistry::class));
        $a = str_repeat('a',32);
        $inventory = app(MachineAddressInventory::class);
        $machine = ServerMachine::findOrFail(17);
        $time = now()->timestamp;
        $inventory->record($machine,$a,['public_ipv4'=>'8.8.8.8'],$time);
        $this->input['machine_id'] = 17;
        $this->input['address_source'] = ['mode'=>'report','machine_id'=>17,'installation_id'=>$a,'family'=>'ipv4'];
        $this->create();
        self::assertSame('active',$this->tick());
        self::assertSame('8.8.8.8',$this->records[self::RECORD]['content']);
        $inventory->record($machine,str_repeat('b',32),['public_ipv4'=>'9.9.9.9'],$time+1);
        self::assertSame('active',$this->tick());
        self::assertCount(2,$this->writes);
        $inventory->record($machine,$a,['public_ipv4'=>'1.1.1.1'],$time+2);
        self::assertSame('active',$this->tick());
        self::assertSame('1.1.1.1',$this->records[self::RECORD]['content']);
        self::assertSame(['PATCH','/dns_records/'.self::RECORD],$this->writes[2]);
        $inventory->record($machine,$a,['public_ipv4'=>'10.0.0.1'],$time+3);
        self::assertSame('origin_unavailable',$this->tick());
        self::assertCount(3,$this->writes);
    }

    public function test_follows_rotated_service_address_without_modifying_the_managed_service(): void
    {
        DB::statement('CREATE TABLE v2_node_entry_domain(node_id integer primary key,set_id integer,hostname text,admin_id integer)');
        $node = $this->create();
        DB::table('v2_node_entry_domain')->insert(['node_id'=>$node->id,'set_id'=>4,'hostname'=>'first.example.test']);
        self::assertSame('active',$this->tick());
        self::assertSame('first.example.test',$this->records[self::RECORD]['content']);
        DB::table('v2_node_entry_domain')->update(['hostname'=>'next.example.test']);
        self::assertSame('active',$this->tick());
        self::assertSame('next.example.test',$this->records[self::RECORD]['content']);
        self::assertSame(['PATCH','/dns_records/'.self::RECORD],$this->writes[2]);
        self::assertSame('edge.example.test',NodeCloudflare::project([$node->toArray()])[0]['host']);
        self::assertSame('origin.example.test',$node->fresh()->host);
    }

    public function test_out_of_band_rule_edit_stops_publication_and_is_never_overwritten(): void
    {
        $node = $this->create();
        self::assertSame('active',$this->tick());
        $this->rules[self::RULE]['action_parameters']['origin']['port'] = '15555';
        DB::table(NodeCloudflare::TABLE)->update(['verified_at'=>time()-1000]);
        self::assertSame('rule_conflict',$this->tick());
        self::assertSame([],NodeCloudflare::project([$node->toArray()]));
        self::assertCount(2,$this->writes);
    }

    public function test_ambiguous_creation_without_matching_receipt_does_not_retry_or_publish(): void
    {
        $this->lost = true;
        $node = $this->create();
        self::assertSame('provider_unavailable',$this->tick());
        $this->rules = [];
        self::assertSame('outcome_unknown',$this->tick());
        self::assertSame('outcome_unknown',$this->tick());
        self::assertCount(1,$this->writes);
        self::assertSame([],NodeCloudflare::project([$node->toArray()]));
    }

    public function test_failed_handshake_does_not_publish_or_reissue_writes(): void
    {
        $this->ws=false;
        $node=$this->create();
        self::assertSame('ws_failed',$this->tick());
        self::assertSame([],NodeCloudflare::project([$node->toArray()]));
        $this->ws=true;
        self::assertSame('active',$this->tick());
        self::assertCount(2,$this->writes);
    }

    public function test_requires_explicit_opt_in_and_different_origin(): void
    {
        unset($this->input['cf_entry']);
        $node=$this->create();
        self::assertNull(NodeCloudflare::view($node->id));
        self::assertNull(NodeCloudflare::target('127.0.0.1','edge.example.test'));
        self::assertNull(NodeCloudflare::target('edge.example.test','edge.example.test'));
        self::assertSame('AAAA',NodeCloudflare::target('2606:4700::1111','edge.example.test')['type']);
        $this->expectException(HttpException::class);
        $this->history->persist($node->id,['cf_entry'=>['enabled'=>true,'confirmed'=>false]],9);
    }

    public function test_occupied_service_dns_credential_lock_defers_all_api_requests(): void
    {
        $this->create();
        $lock = MachineFailoverDnsRegistry::credentialLock($this->input['cf_entry']['credential_id']);
        self::assertTrue($lock->get());
        try {
            self::assertSame('pending', $this->tick());
            Http::assertNothingSent();
            self::assertSame(0, DB::table(NodeCloudflare::TABLE)->value('lease_until'));
        } finally {
            $lock->release();
        }
        self::assertSame('active', $this->tick());
        self::assertCount(2, $this->writes);
    }

    public function test_hostname_reservation_and_existing_ownership_block_duplicate_saves(): void
    {
        $lock = MachineFailoverDnsRegistry::hostnameLock('edge.example.test');
        self::assertTrue($lock->get());
        try {
            $this->create();
            self::fail('Concurrent hostname save accepted');
        } catch (HttpException $error) {
            self::assertSame(409, $error->getStatusCode());
        } finally {
            $lock->release();
        }
        self::assertSame(0,Server::count());
        $this->create();
        try {
            $this->create();
            self::fail('Duplicate hostname accepted');
        } catch (HttpException $error) {
            self::assertSame(409, $error->getStatusCode());
        }
        self::assertSame(1,Server::count());
        self::assertSame(1,DB::table(NodeCloudflare::TABLE)->count());
        Http::assertNothingSent();
    }

    public function test_preview_does_not_apply_and_non_admin_cannot_enable_hosting(): void
    {
        $cfg = $this->input['cf_entry'];
        unset($this->input['cf_entry']);
        $node = $this->create();
        $preview = $this->history->preview($node,['cf_entry'=>$cfg]);
        self::assertSame('panel_subscription',$preview['impact']);
        self::assertStringNotContainsString('fixture-only',json_encode($preview));
        self::assertNull(NodeCloudflare::view($node->id));
        try {
            $this->history->persist($node->id,['cf_entry'=>$cfg],88);
            self::fail('Non-admin enabled hosting');
        } catch (HttpException $error) {
            self::assertSame(403,$error->getStatusCode());
        }
        self::assertNull(NodeCloudflare::view($node->id));
        Http::assertNothingSent();
    }

    public function test_requires_websocket_accept_for_this_nonce_not_just_http_101(): void
    {
        $reply="HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK+xOo=\r\n\r\n";
        CloudflareWsProbe::checkReply($reply,'dGhlIHNhbXBsZSBub25jZQ==');
        $this->expectException(DnsException::class);
        CloudflareWsProbe::checkReply($reply,'other');
    }
}
