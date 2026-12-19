<?php

namespace Tests\Unit\Services;

use App\Models\ServerMachine;
use App\Models\User;
use App\Services\NodeRealtime\NodeRealtimeSettings;
use App\Services\ServerMachine\MachineDnsBridge;
use App\Services\ServerMachine\MachineDnsSnapshot;
use App\Services\ServerMachine\MachineDnsTicket;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

#[\AllowDynamicProperties]
final class DnsTestWire
{
    public array $messages = [];
    public bool $closed = false;
    public function __construct(public int $id) {}
    public function get(string $key): string { return 'admin-dns-top'; }
    public function header(string $key, string $fallback): string { return 'https://panel.invalid'; }
    public function send(string $text): bool { $this->messages[] = json_decode($text, true); return true; }
    public function close(): void { $this->closed = true; }
}

final class MachineDnsBridgeTest extends TestCase
{
    use InteractsWithInMemoryDatabase;
    private MachineDnsTicket $tickets;
    private MachineDnsBridge $bridge;
    private ServerMachine $machine;
    private PersonalAccessToken $token;
    private array $controls;
    private const ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInMemoryDatabase();
        $this->bindJsonResponseFactory();
        Schema::create('v2_user', function (Blueprint $t) {
            $t->id(); $t->string('email'); $t->boolean('is_admin'); $t->boolean('banned')->default(false); $t->timestamps();
        });
        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id(); $t->morphs('tokenable'); $t->string('name'); $t->string('token',64);
            $t->text('abilities'); $t->timestamp('expires_at')->nullable(); $t->timestamps();
        });
        Schema::create('v2_server_machine', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('token'); $t->boolean('is_active'); $t->timestamps();
        });
        $user = User::create(['email'=>'admin@example.invalid','is_admin'=>true]);
        $this->token = $user->tokens()->create(['name'=>'fixture','token'=>hash('sha256','local-test'),
            'abilities'=>['admin:session','server:diagnostics'],'expires_at'=>now()->addHour()]);
        $this->machine = ServerMachine::create(['name'=>'us3do','token'=>str_repeat('m',64),'is_active'=>true]);
        $settings = $this->createMock(NodeRealtimeSettings::class);
        $settings->method('resolvedPublicUrl')->willReturn('wss://panel.invalid/ws/node');
        app()->instance(NodeRealtimeSettings::class, $settings);
        $this->tickets = new MachineDnsTicket();
        $this->bridge = new MachineDnsBridge($this->tickets);
        foreach ([10, 32, 99] as $node) {
            $peer = new DnsTestWire($node);
            $peer->xboard_authenticated = true;
            $peer->xboard_machine_id = $this->machine->id;
            $peer->xboard_installation_id = $node === 99 ? str_repeat('b',32) : self::ID;
            $peer->xboard_dns_machine_hash = hash('sha256',$this->machine->token);
            $peer->xboard_dns_ref = str_repeat($node === 99 ? 'd' : 'c',32);
            $peer->xboard_server_id = $node;
            $this->controls[$node] = $peer;
        }
    }

    private function ticket(): string
    {
        $packet = $this->tickets->issue($this->machine, self::ID, $this->token, 'https://panel.invalid');
        self::assertSame('wss://panel.invalid/ws/node?channel=admin-dns-top', $packet['websocket_url']);
        return $packet['ticket'];
    }

    private function open(?string $ticket = null, int $id = 1): DnsTestWire
    {
        $browser = new DnsTestWire($id);
        self::assertTrue($this->bridge->connect($browser, $browser));
        $this->bridge->request($browser, json_encode(['ticket'=>$ticket ?? $this->ticket()]), $this->controls);
        return $browser;
    }

    private function snapshot(): array
    {
        return ['window_secs'=>300,'omitted'=>2,'domains'=>[
            ['domain'=>'missing.example','original'=>['nxdomain'=>1],'negative_hits'=>['nxdomain'=>7]],
            ['domain'=>'slow.example','original'=>['upstream_timeout'=>1],'negative_hits'=>[]],
        ]];
    }

    private function reply(): array
    {
        return ['type'=>'dns_top_result','status'=>'ok','snapshot'=>$this->snapshot()] + $this->controls[10]->messages[0];
    }

    public function test_one_shot_one_process_with_two_protocols_never_routes_to_other_installation(): void
    {
        $ticket = $this->ticket();
        $b = $this->open($ticket);
        self::assertCount(1, $this->controls[10]->messages);
        self::assertSame([], $this->controls[99]->messages);
        self::assertSame([], $this->controls[32]->messages);
        self::assertSame('expired', $this->open($ticket,2)->messages[0]['code']);
        self::assertSame('busy', $this->open(null,3)->messages[0]['code']);
        $frame = $this->reply();
        $this->bridge->result($this->controls[99], $frame, $this->controls);
        $this->bridge->result($this->controls[10], ['event_id'=>'unrelated']+$frame, $this->controls);
        self::assertSame([], $b->messages);
        $this->bridge->result($this->controls[10], $frame, $this->controls);
        $this->bridge->result($this->controls[10], $frame, $this->controls);
        self::assertTrue($b->closed);
        self::assertCount(1,$b->messages);
        self::assertSame(self::ID, $b->messages[0]['installation_id']);
        self::assertSame(7,$b->messages[0]['snapshot']['domains'][0]['negative_hits']['nxdomain']);
        self::assertArrayNotHasKey('event_id', $b->messages[0]);
    }

    public function test_unsupported_offline_cloned_or_disconnected_does_not_fall_back(): void
    {
        $this->controls[32]->xboard_dns_ref = str_repeat('e',32);
        self::assertSame('ambiguous', $this->open()->messages[0]['code']);
        $this->controls[32]->xboard_dns_ref = null;
        self::assertSame('unsupported', $this->open()->messages[0]['code']);
        unset($this->controls[32]);
        $b = $this->open();
        $this->bridge->close($this->controls[10]);
        self::assertSame('offline',$b->messages[0]['code']);
        unset($this->controls[10]);
        self::assertSame('offline',$this->open()->messages[0]['code']);
        self::assertSame([], $this->controls[99]->messages);
    }

    public function test_revalidate_session_and_ignore_late_frames(): void
    {
        self::assertNull($this->tickets->consume($this->ticket(), 'https://different.invalid'));
        $first = $this->open();
        $this->bridge->close($first);
        $this->bridge->result($this->controls[10], $this->reply(), $this->controls);
        self::assertSame([], $first->messages);
        $b = $this->open();
        $this->token->delete();
        $this->bridge->result($this->controls[10], ['event_id'=>$this->controls[10]->messages[1]['event_id']]+$this->reply(), $this->controls);
        self::assertSame('expired', $b->messages[0]['code']);
    }

    public function test_http_issues_only_for_same_origin_admin_with_diagnostics_and_full_target(): void
    {
        $controller = new \App\Http\Controllers\V2\Admin\Server\MachineDnsTopController();
        $request = \Illuminate\Http\Request::create('https://panel.invalid/server/machine/dns-top/ticket', 'POST',
            ['id'=>$this->machine->id, 'installation_id'=>self::ID], [], [], ['HTTP_ORIGIN'=>'https://panel.invalid']);
        $request->setUserResolver(fn () => $this->token->tokenable->withAccessToken($this->token));
        $response = $controller->ticket($request, $this->tickets);
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame(self::ID, $this->tickets->consume($response->getData(true)['data']['ticket'], 'https://panel.invalid')['installation']);
        $request->merge(['installation_id'=>substr(self::ID,0,8)]);
        try {
            $controller->ticket($request, $this->tickets);
            self::fail('partial target');
        } catch (\Illuminate\Validation\ValidationException $e) {
            self::assertArrayHasKey('installation_id', $e->errors());
        }
        $request->merge(['installation_id'=>self::ID]);
        $request->headers->set('Origin','https://other.invalid');
        try {
            $controller->ticket($request, $this->tickets);
            self::fail('cross origin');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            self::assertSame(403,$e->getStatusCode());
        }
        $this->token->update(['abilities'=>['admin:session','server:terminal']]);
        self::assertFalse($this->tickets->allowed($this->token, $this->token->tokenable_id));
    }

    public function test_machine_rotation_and_target_changes_discard_results(): void
    {
        $b = $this->open();
        $frame = $this->reply();
        $this->bridge->result($this->controls[10], ['instance_id'=>str_repeat('b',32)]+$frame, $this->controls);
        self::assertSame([['type'=>'error','code'=>'changed']], $b->messages);
        $second = $this->open();
        $this->machine->update(['token'=>str_repeat('n',64)]);
        $this->bridge->result($this->controls[10], ['event_id'=>$this->controls[10]->messages[1]['event_id']]+$frame, $this->controls);
        self::assertSame([['type'=>'error','code'=>'expired']], $second->messages);
        self::assertSame('changed', $this->open()->messages[0]['code']);
    }

    public function test_reject_foreign_data_and_unbounded_counts(): void
    {
        $s = $this->snapshot();
        $row = $s['domains'][0];
        foreach ([
            ['user_id'=>123], ['domain'=>'a.example/path'], ['domain'=>'127.0.0.1'], ['domain'=>'in-addr.arpa'],
            ['original'=>['unknown'=>10]], ['negative_hits'=>['upstream_timeout'=>2]], ['original'=>['other'=>-1]],
        ] as $extra) {
            self::assertNull(MachineDnsSnapshot::parse(['domains'=>[$extra+$row]]+$s));
        }
        self::assertNull(MachineDnsSnapshot::parse(['domains'=>array_fill(0,21,$row)]+$s));
        self::assertNull(MachineDnsSnapshot::parse(['window_secs'=>3600]+$s));
        self::assertNotNull(MachineDnsSnapshot::parse(['domains'=>[]]+$s));
    }
}
