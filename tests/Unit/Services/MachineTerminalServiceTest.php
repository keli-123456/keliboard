<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\ServerMachine;
use App\Models\User;
use App\Services\NodeRealtime\NodeRealtimeSettings;
use App\Services\ServerMachine\MachineTerminalBridge;
use App\Services\ServerMachine\MachineTerminalService;
use App\Services\ServerMachine\SshTerminalException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

class TerminalTestService extends MachineTerminalService
{
    public ?array $agent = ['terminal_protocol' => 1, 'terminal_enabled' => true];
    public ?array $peers = null;
    protected function connections(int $machineId): ?array { return $this->peers ?? ($this->agent ? [$this->agent] : $this->agent); }
}
class TerminalTestBridge extends MachineTerminalBridge
{
    public float $clock = 100;
    protected function ensureTimer(): void {}
    protected function now(): float { return $this->clock; }
}
#[\AllowDynamicProperties]
class TerminalTestPeer
{
    public array $messages = [];
    public bool $closed = false;
    public int $buffer = 0;
    public function __construct(public int $id) {}
    public function send(string $message, bool $raw = false): bool { $this->messages[] = $raw ? $message : json_decode($message, true); return true; }
    public function close(): void { $this->closed = true; }
    public function getSendBufferQueueSize(): int { return $this->buffer; }
}
class TerminalTestRequest
{
    public function __construct(private string $channel, private string $origin = 'https://panel.example.test') {}
    public function get(string $key): string { return $this->channel; }
    public function header(string $key, string $fallback): string { return $this->origin; }
}

final class MachineTerminalServiceTest extends TestCase
{
    use InteractsWithInMemoryDatabase;
    private TerminalTestService $service;
    private TerminalTestBridge $bridge;
    private User $admin;
    private PersonalAccessToken $token;
    private ServerMachine $machine;
    private TerminalTestPeer $control;

    protected function setUp(): void
    {
        parent::setUp(); $this->setUpInMemoryDatabase(); $this->bindJsonResponseFactory();
        app()->instance('log', new class { public function info(...$args): void {} public function warning(...$args): void {} });
        app()->instance('encrypter', new Encrypter(str_repeat('t', 32), 'AES-256-CBC'));
        config(['agent_terminal.enabled' => true, 'agent_terminal.cache_store' => 'array']);
        Schema::create('v2_user', function (Blueprint $t) { $t->id(); $t->string('email'); $t->boolean('is_admin')->default(false); $t->boolean('banned')->default(false); $t->timestamps(); });
        Schema::create('personal_access_tokens', function (Blueprint $t) { $t->id(); $t->morphs('tokenable'); $t->string('name'); $t->string('token',64); $t->text('abilities')->nullable(); $t->timestamp('expires_at')->nullable(); $t->timestamps(); });
        Schema::create('v2_server_machine', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('token'); $t->boolean('is_active'); $t->boolean('terminal_enabled'); $t->timestamps(); });
        $this->admin = User::create(['email'=>'terminal@example.invalid','is_admin'=>true]);
        $this->token = $this->admin->tokens()->create(['name'=>'fixture','token'=>hash('sha256','synthetic-admin'),'abilities'=>['*'],'expires_at'=>now()->addHour()]);
        $this->admin->withAccessToken($this->token);
        $this->machine = ServerMachine::create(['name'=>'Synthetic machine','token'=>str_repeat('m',64),'is_active'=>true,'terminal_enabled'=>true]);
        $settings = $this->createMock(NodeRealtimeSettings::class); $settings->method('resolvedPublicUrl')->willReturn('wss://panel.example.test/ws/node');
        app()->instance(NodeRealtimeSettings::class,$settings);
        $this->service = new TerminalTestService(); $this->bridge = new TerminalTestBridge($this->service);
        $this->control = new TerminalTestPeer(900);
        $this->bridge->controls(fn ($id) => $id === (int) $this->machine->id ? $this->control : null);
    }

    protected function tearDown(): void { $this->bridge->shutdown(); parent::tearDown(); }
    private function packet(): array { return $this->service->issue($this->machine,$this->admin,$this->token,'https://panel.example.test'); }
    private function rejected(string $reason, callable $call): void
    {
        try { $call(); $this->fail('Expected rejection'); }
        catch (SshTerminalException $e) { $this->assertSame($reason,$e->getMessage()); }
    }
    private function browser(int $id = 1): TerminalTestPeer
    {
        $browser = new TerminalTestPeer($id); $this->bridge->connect($browser,new TerminalTestRequest('admin-terminal'));
        $this->bridge->message($browser,json_encode(['type'=>'connect','ticket'=>$this->packet()['ticket'],'cols'=>80,'rows'=>24]));
        $this->assertFalse($browser->closed); return $browser;
    }
    private function agent(int $id = 2, ?array $replace = null): TerminalTestPeer
    {
        $invite = $this->control->messages[array_key_last($this->control->messages)]['terminal'];
        $agent = new TerminalTestPeer($id); $this->bridge->connect($agent,new TerminalTestRequest('agent-terminal',''));
        $this->bridge->message($agent,json_encode(array_replace(['type'=>'agent_connect','session_id'=>$invite['session_id'],
            'capability'=>$invite['capability'],'machine_id'=>$this->machine->id,'token'=>$this->machine->token],$replace ?? [])));
        return $agent;
    }
    private function ready(): array
    {
        $browser=$this->browser(); $agent=$this->agent(); $this->bridge->message($agent,'{"type":"ready"}');
        return [$browser,$agent];
    }

    public function test_report_control_connection_and_local_consent_are_distinct_from_panel_permission(): void
    {
        $this->machine->last_seen_at = time();
        $this->machine->terminal_enabled = false;
        foreach ([[null, null, null], [[], false, null], [['terminal_protocol' => 0], true, null],
            [['terminal_protocol' => 1, 'terminal_enabled' => false], true, null],
            [['terminal_protocol' => 1, 'terminal_enabled' => false, 'terminal_consent' => false], true, false],
            [['terminal_protocol' => 1, 'terminal_enabled' => false, 'terminal_consent' => true], true, true],
            [['terminal_protocol' => 1, 'terminal_enabled' => true], true, true]] as [$snapshot, $wss, $local]) {
            $this->service->agent = $snapshot;
            $p = $this->service->profile($this->machine);
            self::assertSame('online', $p['report_status']);
            self::assertSame($wss, $p['wss_connected']);
            self::assertSame($local, $p['local_terminal_enabled']);
            self::assertFalse($p['runtime_ready']);
        }
        $this->machine->last_seen_at = time() - ServerMachine::ONLINE_WINDOW_SECONDS - 1;
        self::assertSame('offline', $this->service->profile($this->machine)['report_status']);
        $this->machine->last_seen_at = null;
        self::assertSame('never', $this->service->profile($this->machine)['report_status']);
    }

    public function test_unbound_candidate_control_authentication_does_not_grant_an_admin_terminal(): void
    {
        $this->machine->update(['terminal_enabled' => false]);
        $auth = new \App\Services\NodeRealtime\NodeRealtimeAuthenticator();
        $ping = ['node_type' => 'v2node', 'node_id' => '0', 'machine_id' => $this->machine->id,
            'token' => $this->machine->token, 'instance_id' => str_repeat('a', 32)];
        $accepted = $auth->authenticate($ping);
        self::assertSame($this->machine->id, $accepted['machine']->id);
        self::assertNull($accepted['server']);
        self::assertNull($auth->authenticate(array_replace($ping, ['token' => 'incorrect'])));
        $this->rejected('session_revoked', fn () => $this->packet());
    }

    public function test_ticket_is_encrypted_origin_bound_and_one_use(): void
    {
        $p=$this->packet(); $key='terminal:ticket:'.hash('sha256',$p['ticket']);
        $this->assertStringNotContainsString($p['ticket'],$p['websocket_url']);
        $this->assertStringNotContainsString('token_hash',$this->service->cache()->get($key));
        $this->rejected('ticket_expired',fn ()=>$this->service->consume($p['ticket'],'https://wrong.invalid'));
        $record=$this->service->consume($p['ticket'],'https://panel.example.test');
        $this->assertSame((int)$this->admin->id,$record['admin_id']);
        $this->rejected('ticket_expired',fn ()=>$this->service->consume($p['ticket'],'https://panel.example.test'));
        $this->rejected('ticket_expired',fn ()=>$this->service->consume($this->machine->token,'https://panel.example.test'));
    }
    public function test_role_ban_expiration_and_abilities_cannot_issue_terminal_tickets(): void
    {
        foreach (['is_admin'=>false,'banned'=>true] as $field=>$value) {
            $this->admin->update([$field=>$value]);
            $this->rejected('session_revoked',fn ()=>$this->packet());
            $this->admin->update(['is_admin'=>true,'banned'=>false]);
        }
        $this->token->update(['abilities'=>['server:read']]); $this->rejected('session_revoked',fn ()=>$this->packet());
        $this->token->update(['abilities'=>['*'],'expires_at'=>now()->subSecond()]); $this->rejected('session_revoked',fn ()=>$this->packet());
    }
    public function test_disabled_panel_machine_or_local_agent_fail_closed(): void
    {
        config(['agent_terminal.enabled'=>false]); $this->rejected('session_revoked',fn ()=>$this->packet());
        config(['agent_terminal.enabled'=>true]); $this->machine->update(['terminal_enabled'=>false]); $this->rejected('session_revoked',fn ()=>$this->packet());
        $this->machine->update(['terminal_enabled'=>true,'is_active'=>false]); $this->rejected('session_revoked',fn ()=>$this->packet());
        $this->machine->update(['is_active'=>true]); $this->service->agent['terminal_enabled']=false;
        $this->assertSame('local_disabled',$this->service->profile($this->machine)['agent_state']);
        $this->rejected('unavailable',fn ()=>$this->packet());
        $this->service->agent=[]; $this->assertSame('offline',$this->service->profile($this->machine)['agent_state']);
        $this->service->agent=['terminal_protocol'=>0]; $this->assertSame('upgrade_required',$this->service->profile($this->machine)['agent_state']);
    }
    public function test_rotated_machine_token_revokes_existing_ticket(): void
    {
        $p=$this->packet(); $this->machine->update(['token'=>str_repeat('n',64)]);
        $this->rejected('session_revoked',fn ()=>$this->service->consume($p['ticket'],'https://panel.example.test'));
    }

    private function scopedPeer(int $id, string $installation, string $ref): TerminalTestPeer
    {
        $p = new TerminalTestPeer($id);
        $p->xboard_authenticated = true; $p->xboard_machine_id = $this->machine->id;
        $p->xboard_installation_id = $installation; $p->xboard_terminal_ref = $ref;
        $p->xboard_terminal_protocol = 1; $p->xboard_terminal_enabled = true;
        return $p;
    }

    public function test_scoped_ticket_invites_only_the_selected_control_and_never_reroutes(): void
    {
        $a = str_repeat('a',32); $b = str_repeat('b',32); $ref = str_repeat('1',32);
        $one = $this->scopedPeer(901,$a,$ref); $two = $this->scopedPeer(902,$b,str_repeat('2',32));
        $live = [$two,$one];
        $this->bridge->controls(function (...$args) use (&$live) { return $this->service->resolveControl($live,...$args); });
        $guard = app(\App\Services\ServerMachine\MachineIdentityGuard::class);
        foreach ([$a,$b] as $i) $guard->observeInstallation((int)$this->machine->id,$i);
        $this->service->peers = [['installation_id'=>$a,'terminal_connection_ref'=>$ref,'terminal_enabled'=>true,'terminal_protocol'=>1]];
        self::assertSame('instance_offline',$this->service->profile($this->machine,$b)['agent_state']);
        self::assertTrue($this->service->profile($this->machine,$a)['runtime_ready']);
        $packet = fn () => $this->service->issue($this->machine,$this->admin,$this->token,'https://panel.example.test',$a,$ref);
        $connect = function ($id,$ticket) {
            $browser = new TerminalTestPeer($id); $this->bridge->connect($browser,new TerminalTestRequest('admin-terminal'));
            $this->bridge->message($browser,json_encode(['type'=>'connect','ticket'=>$ticket,'cols'=>80,'rows'=>24]));
            return $browser;
        };
        $ticket=$packet()['ticket']; self::assertStringStartsWith('i1.',$ticket);
        $browser=$connect(10,$ticket);
        self::assertSame('terminal_open',$one->messages[0]['type']); self::assertSame([],$two->messages);
        $this->rejected('ticket_expired',fn ()=>$this->service->consume($ticket,'https://panel.example.test'));
        $this->control=$one;
        $wrong=$this->agent(21,['capability'=>str_repeat('0',64)]);
        self::assertTrue($wrong->closed);
        $agent=$this->agent(22); $this->bridge->message($agent,'{"type":"ready"}');
        self::assertSame('ready',end($browser->messages)['type']);
        $this->bridge->controlClosed($two); self::assertFalse($browser->closed);
        self::assertFalse($agent->closed);
        $live[]=$this->scopedPeer(903,$a,str_repeat('3',32)); end($live)->xboard_terminal_enabled=false;
        $this->bridge->controlsChanged((int)$this->machine->id);
        self::assertTrue($browser->closed); self::assertSame('instance_ambiguous',end($browser->messages)['code']);
        self::assertTrue($agent->closed);
        $stale=$packet()['ticket']; $live=[$two,$this->scopedPeer(904,$a,str_repeat('4',32))];
        $rejected=$connect(11,$stale);
        self::assertTrue($rejected->closed); self::assertSame('instance_changed',end($rejected->messages)['code']);
        self::assertSame([],$live[1]->messages); self::assertSame([],$two->messages);
        $live=[$two]; $offline=$connect(12,$packet()['ticket']);
        self::assertSame('instance_offline',end($offline->messages)['code']); self::assertSame([],$two->messages);
        $this->bridge->controls(fn ($id) => $two);
        $legacy=$connect(13,$packet()['ticket']);
        self::assertSame('instance_unverified',end($legacy->messages)['code']); self::assertSame([],$two->messages);
    }

    public function test_scoped_selection_fails_closed_for_duplicates_legacy_snapshots_and_revocation(): void
    {
        $a=str_repeat('a',32); $ref=str_repeat('1',32);
        $row=['installation_id'=>$a,'terminal_connection_ref'=>$ref,'terminal_enabled'=>true,'terminal_protocol'=>1];
        $issue=fn ()=>$this->service->issue($this->machine,$this->admin,$this->token,'https://panel.example.test',$a,$ref);
        foreach ([[$row,$row],[$row,array_replace($row,['installation_id'=>null])]] as $rows) {
            $this->service->peers=$rows;
            $this->rejected('instance_ambiguous',$issue);
        }
        $this->service->peers=[array_diff_key($row,['terminal_connection_ref'=>true])];
        $this->rejected('instance_unverified',$issue);
        $this->service->peers=[array_replace($row,['terminal_connection_ref'=>str_repeat('2',32)])];
        $this->rejected('instance_changed',$issue);
        $this->service->peers=[array_replace($row,['terminal_enabled'=>false])];
        $this->rejected('local_disabled',$issue);
        $this->service->peers=[$row]; $ticket=$issue()['ticket'];
        $this->machine->update(['terminal_enabled'=>false]);
        $this->rejected('session_revoked',fn ()=>$this->service->consume($ticket,'https://panel.example.test'));
        $other=$this->scopedPeer(91,$a,$ref); $other->xboard_machine_id++;
        $unauth=$this->scopedPeer(92,$a,$ref); $unauth->xboard_authenticated=false;
        self::assertNull($this->service->resolveControl([$other,$unauth],(int)$this->machine->id,$a,$ref));
    }

    public function test_shared_machine_installations_block_agent_terminal_tickets(): void
    {
        $packet = $this->packet();
        $browser = $this->browser();
        $agent = $this->agent();
        $guard = new \App\Services\ServerMachine\MachineIdentityGuard();
        $guard->observeInstallation((int) $this->machine->id, str_repeat('a', 32));
        $guard->observeInstallation((int) $this->machine->id, str_repeat('b', 32));
        $profile = $this->service->profile($this->machine);
        $this->assertSame('identity_conflict', $profile['agent_state']);
        $this->assertFalse($profile['runtime_ready']);
        $this->rejected('unavailable', fn () => $this->packet());
        $this->rejected('unavailable', fn () => $this->service->consume($packet['ticket'], 'https://panel.example.test'));
        $this->bridge->clock += 5;
        $this->bridge->tick();
        $this->assertTrue($browser->closed);
        $this->assertTrue($agent->closed);
    }

    public function test_instance_http_ticket_requires_the_pair_and_returns_no_machine_ticket(): void
    {
        $a=str_repeat('a',32); $ref=str_repeat('1',32);
        $this->service->peers=[['installation_id'=>$a,'terminal_connection_ref'=>$ref,'terminal_enabled'=>true,'terminal_protocol'=>1]];
        $controller=new \App\Http\Controllers\V2\Admin\Server\MachineTerminalController($this->service);
        $request=function(array $fields) {
            $r=\Illuminate\Http\Request::create('https://panel.example.test/terminal/ticket','POST',['id'=>$this->machine->id]+$fields);
            $r->setUserResolver(fn ()=>$this->admin); return $r;
        };
        foreach ([['installation_id'=>$a],['connection_ref'=>$ref],['installation_id'=>substr($a,0,8),'connection_ref'=>$ref]] as $bad) {
            try { $controller->ticket($request($bad)); self::fail('partial target accepted'); }
            catch (\Illuminate\Validation\ValidationException $e) { self::assertNotEmpty($e->errors()); }
        }
        $response=$controller->ticket($request(['installation_id'=>$a,'connection_ref'=>$ref]));
        self::assertSame(200,$response->getStatusCode());
        $ticket=$response->getData(true)['data']['ticket'];
        self::assertStringStartsWith('i1.',$ticket);
        $record=$this->service->consume($ticket,'https://panel.example.test');
        self::assertSame([$a,$ref],[$record['installation_id'],$record['connection_ref']]);
    }

    public function test_policy_requires_live_admin_token_and_explicit_confirmation(): void
    {
        $this->machine->update(['terminal_enabled'=>false]);
        $controller=new \App\Http\Controllers\V2\Admin\Server\MachineTerminalController($this->service);
        $request=\Illuminate\Http\Request::create('https://panel.example.test/terminal/policy','POST',[],[],[],
            ['CONTENT_TYPE'=>'application/json','HTTP_ORIGIN'=>'https://panel.example.test'],
            json_encode(['id'=>$this->machine->id,'enabled'=>true,'confirmed'=>true]));
        $request->setUserResolver(fn ()=>$this->admin);
        $this->token->update(['expires_at'=>now()->subSecond()]);
        $response=$controller->policy($request); $this->assertSame(403,$response->getStatusCode());
        $this->assertFalse($this->machine->fresh()->terminal_enabled);
        $this->token->update(['expires_at'=>now()->addHour()]);
        $response=$controller->policy($request); $this->assertSame(200,$response->getStatusCode());
        $this->assertTrue($this->machine->fresh()->terminal_enabled);
    }

    public function test_cross_origin_policy_requests_cannot_enable_machine(): void
    {
        $this->machine->update(['terminal_enabled'=>false]);
        $controller=new \App\Http\Controllers\V2\Admin\Server\MachineTerminalController($this->service);
        $request=\Illuminate\Http\Request::create('https://panel.example.test/terminal/policy','POST',[],[],[],
            ['CONTENT_TYPE'=>'application/json','HTTP_ORIGIN'=>'https://wrong.invalid'],
            json_encode(['id'=>$this->machine->id,'enabled'=>true,'confirmed'=>true]));
        $request->setUserResolver(fn ()=>$this->admin);
        try { $controller->policy($request); $this->fail('Cross-origin grant accepted'); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) { $this->assertSame(403,$e->getStatusCode()); }
        $this->assertFalse($this->machine->fresh()->terminal_enabled);
    }
    public function test_one_session_per_admin_and_machine_and_release_is_owner_bound(): void
    {
        $record=$this->service->consume($this->packet()['ticket'],'https://panel.example.test');
        $this->service->acquire($record,'owner');
        $this->service->release($record,'wrong-owner');
        $this->rejected('session_busy',fn ()=>$this->service->acquire($record,'next'));
        $this->service->release($record,'owner'); $this->service->acquire($record,'next');
        $this->assertSame('next',$this->service->cache()->get('terminal:machine:'.$this->machine->id));
    }
    public function test_invitation_has_capability_but_never_machine_credentials(): void
    {
        $this->browser(); $invite=$this->control->messages[0];
        $this->assertSame('terminal_open',$invite['type']); $this->assertSame(64,strlen($invite['terminal']['capability']));
        $this->assertStringNotContainsString($this->machine->token,json_encode($invite));
    }
    public function test_machine_token_without_capability_and_wrong_machine_are_rejected(): void
    {
        $browser=$this->browser();
        $bad=$this->agent(2,['capability'=>str_repeat('x',64)]); $this->assertTrue($bad->closed); $this->assertFalse($browser->closed);
        $bad=$this->agent(3,['machine_id'=>999]); $this->assertTrue($bad->closed); $this->assertFalse($browser->closed);
        $bad=$this->agent(4,['token'=>'wrong']); $this->assertTrue($bad->closed); $this->assertFalse($browser->closed);
        $good=$this->agent(5); $this->assertFalse($good->closed);
    }
    public function test_agent_capability_cannot_be_replayed(): void
    {
        $browser=$this->browser(); $first=$this->agent(); $second=$this->agent(3);
        $this->assertTrue($second->closed); $this->assertFalse($first->closed); $this->assertFalse($browser->closed);
    }
    public function test_relays_utf8_bytes_resize_and_interrupt_without_using_control_socket(): void
    {
        [$browser,$agent]=$this->ready();
        $this->assertSame('ready',$browser->messages[0]['type']);
        $this->bridge->message($browser,json_encode(['type'=>'input','data'=>base64_encode("echo \xE4\xBD\xA0\xE5\xA5\xBD\r\x03")]));
        $this->assertSame('input',$agent->messages[array_key_last($agent->messages)]['type']);
        $this->bridge->message($browser,'{"type":"resize","cols":100,"rows":30}');
        $this->assertSame(100,$agent->messages[array_key_last($agent->messages)]['cols']);
        $this->bridge->message($agent,json_encode(['type'=>'output','data'=>base64_encode('synthetic output')]));
        $this->assertSame('synthetic output',base64_decode($browser->messages[array_key_last($browser->messages)]['data']));
        $this->assertCount(1,$this->control->messages);
    }
    public function test_control_disconnect_closes_both_peers_and_releases_machine(): void
    {
        [$browser,$agent]=$this->ready(); $this->bridge->controlClosed($this->control);
        $this->assertTrue($browser->closed); $this->assertTrue($agent->closed);
        $this->assertFalse($this->service->cache()->has('terminal:machine:'.$this->machine->id));
    }
    public function test_browser_close_closes_agent_without_closing_proxy_control(): void
    {
        [$browser,$agent]=$this->ready(); $this->bridge->close($browser);
        $this->assertTrue($agent->closed); $this->assertFalse($this->control->closed);
    }
    public function test_revocation_stops_lease_renewal(): void
    {
        [$browser,$agent]=$this->ready(); $this->admin->update(['banned'=>true]); $this->bridge->clock+=6; $this->bridge->tick();
        $this->assertTrue($browser->closed); $this->assertTrue($agent->closed);
    }
    public function test_lost_browser_heartbeat_and_pending_agent_expire(): void
    {
        $browser=$this->browser(); $this->bridge->clock+=31; $this->bridge->tick(); $this->assertTrue($browser->closed);
        [$browser,$agent]=$this->ready(); $this->bridge->clock+=46; $this->bridge->tick();
        $this->assertTrue($browser->closed); $this->assertTrue($agent->closed);
    }
    public function test_output_backpressure_closes_session_instead_of_accumulating_memory(): void
    {
        [$browser,$agent]=$this->ready(); $browser->buffer=65537;
        $this->bridge->message($agent,json_encode(['type'=>'output','data'=>base64_encode('bounded')]));
        $this->assertTrue($browser->closed); $this->assertTrue($agent->closed);
    }
    public function test_empty_input_cannot_extend_idle_deadline(): void
    {
        [$browser,$agent]=$this->ready(); $this->bridge->clock+=601;
        $this->bridge->message($browser,'{"type":"input","data":""}');
        $this->bridge->tick(); $this->assertTrue($browser->closed); $this->assertTrue($agent->closed);
    }
    public function test_large_input_invalid_dimensions_and_flood_are_bounded(): void
    {
        [$browser,$agent]=$this->ready();
        $this->bridge->message($browser,json_encode(['type'=>'input','data'=>base64_encode(str_repeat('x',8193))]));
        $this->assertTrue($browser->closed); $this->assertTrue($agent->closed);
        [$browser,$agent]=$this->ready(); $this->bridge->message($browser,'{"type":"resize","cols":9999,"rows":30}');
        $this->assertTrue($agent->closed);
    }
    public function test_unknown_and_disabled_channels_cannot_start_sessions(): void
    {
        $peer=new TerminalTestPeer(99); $this->assertFalse($this->bridge->connect($peer,new TerminalTestRequest('unknown')));
        config(['agent_terminal.enabled'=>false]); $this->assertTrue($this->bridge->connect($peer,new TerminalTestRequest('admin-terminal')));
        $this->assertTrue($peer->closed); $this->assertStringContainsString('403 Forbidden',$peer->messages[0]);
        $this->assertCount(0,$this->control->messages);
    }
}
