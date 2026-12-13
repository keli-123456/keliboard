<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Exceptions\TicketAiProviderException;
use App\Http\Controllers\V2\Admin\TicketController;
use App\Models\User;
use App\Services\TicketAiAssistantService;
use Illuminate\Http\Request;
use Tests\Support\InteractsWithInMemoryDatabase;
use Tests\TestCase;

final class TicketAiControllerTest extends TestCase
{
    use InteractsWithInMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bindJsonResponseFactory();
    }

    public function test_capabilities_endpoint_returns_service_state(): void
    {
        $service = new class extends TicketAiAssistantService {
            public function capabilities(): array
            {
                return ['enabled' => true, 'configured' => true, 'available' => true, 'reason' => null];
            }
        };

        $response = (new TicketController())->aiCapabilities(new Request(), $service);
        $payload = json_decode($response->getContent(), true);

        $this->assertSame('success', $payload['status']);
        $this->assertTrue($payload['data']['available']);
    }

    public function test_connection_endpoint_passes_current_admin_to_service(): void
    {
        $service = new class extends TicketAiAssistantService {
            public ?int $adminId = null;

            public function testConnection(?int $adminId = null): array
            {
                $this->adminId = $adminId;
                return ['ok' => true, 'model' => 'test-model', 'latency_ms' => 15];
            }
        };
        $request = $this->requestForAdmin(42);

        $response = (new TicketController())->aiTestConnection($request, $service);
        $payload = json_decode($response->getContent(), true);

        $this->assertSame(42, $service->adminId);
        $this->assertTrue($payload['data']['ok']);
        $this->assertSame(15, $payload['data']['latency_ms']);
    }

    public function test_vision_probe_is_independent_and_rejects_customer_input_from_the_payload(): void
    {
        $service = $this->createMock(TicketAiAssistantService::class);
        $service->expects($this->never())->method('testConnection');
        $service->expects($this->once())->method('testVision')->with(42)->willReturn(['ok' => true]);
        $request = $this->requestForAdmin(42);
        $request->merge(['workload' => 'vision', 'ticket_id' => 999, 'images' => ['ignored']]);
        $this->assertSame(200, (new TicketController())->aiTestConnection($request, $service)->getStatusCode());
        $params = ['workload' => 'vision', 'model' => 'test', 'base_url' => 'https://example.test/v1',
            'reasoning_effort' => 'low', 'max_tokens' => 2048, 'timeout' => 30, 'allow_private_provider' => false];
        $request->merge($params);
        $service->expects($this->once())->method('testDraft')->with($params, 42)->willReturn(['ok' => true]);
        $this->assertSame(200, (new TicketController())->aiTestDraft($request, $service)->getStatusCode());
    }

    public function test_connection_endpoint_returns_normalized_provider_error_code(): void
    {
        $service = new class extends TicketAiAssistantService {
            public function testConnection(?int $adminId = null): array
            {
                throw new TicketAiProviderException('authentication');
            }
        };

        $response = (new TicketController())->aiTestConnection($this->requestForAdmin(8), $service);
        $payload = json_decode($response->getContent(), true);

        $this->assertSame('fail', $payload['status']);
        $this->assertSame('authentication', $payload['message']);
        $this->assertSame(422, $response->getStatusCode());
    }

    public function test_draft_probe_only_forwards_validated_fields_and_current_admin(): void
    {
        $params = ['workload' => 'risk', 'model' => 'gpt-6.3-astra', 'base_url' => 'https://example.test/v1',
            'reasoning_effort' => 'low', 'max_tokens' => 2048, 'timeout' => 30, 'allow_private_provider' => false];
        $service = $this->createMock(TicketAiAssistantService::class);
        $service->expects($this->once())->method('testDraft')->with($params, 42)->willReturn(['ok' => true]);
        $request = $this->requestForAdmin(42);
        $request->merge($params + ['messages' => ['ignored'], 'ticket_ai_enable' => true]);
        $this->assertSame(200, (new TicketController())->aiTestDraft($request, $service)->getStatusCode());
        $request->merge(['timeout' => 46]);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        (new TicketController())->aiTestDraft($request, $service);
    }

    private function requestForAdmin(int $id): Request
    {
        $admin = new User();
        $admin->id = $id;
        $request = Request::create('/api/v2/admin/ticket/aiTestConnection', 'POST');
        $request->setUserResolver(fn () => $admin);

        return $request;
    }

    public function test_risk_workload_dispatches_only_the_synthetic_risk_probe(): void
    {
        $service = $this->createMock(TicketAiAssistantService::class);
        $service->expects($this->once())->method('testRiskConnection')->with(42)->willReturn(['ok' => true, 'model' => 'gpt-6-luna', 'latency_ms' => 10]);
        $service->expects($this->never())->method('testConnection');
        $request = $this->requestForAdmin(42); $request->merge(['workload' => 'risk']);
        $response = (new TicketController())->aiTestConnection($request, $service);
        $this->assertSame('gpt-6-luna', json_decode($response->getContent(), true)['data']['model']);
    }
}
