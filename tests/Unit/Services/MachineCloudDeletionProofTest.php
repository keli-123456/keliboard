<?php

namespace Tests\Unit\Services;

use App\Models\MachineCloudAccount as Account;
use App\Models\MachineProvisionTask as Task;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineCloudDeletionProof;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MachineCloudDeletionProofTest extends TestCase
{
    use \Tests\Support\InteractsWithInMemoryDatabase;

    public static function invalidEvents(): iterable
    {
        foreach (['digitalocean', 'vultr'] as $provider)
            foreach (['empty', 'wrong_resource', 'wrong_operation', 'incomplete', 'before_creation', '403', '404', '503'] as $fault)
                yield "$provider $fault" => [$provider, $fault];
    }

    #[DataProvider('invalidEvents')]
    public function test_inconclusive_provider_history_cannot_attest_deletion(string $provider, string $fault): void
    {
        $this->setUpInMemoryDatabase();
        (require database_path('migrations/2026_12_09_120000_create_machine_cloud_egress.php'))->up();
        app()->instance('encrypter', new Encrypter(str_repeat('c', 32), 'AES-256-CBC'));
        Http::swap(new Factory()); Http::preventStrayRequests();
        $do = $provider === 'digitalocean';
        $id = $do ? '123' : '20000000-0000-4000-8000-000000000001';
        $at = gmdate('Y-m-d\TH:i:s\Z', time() - ($fault === 'before_creation' ? 120 : 5));
        $account = (new Account())->forceFill(['provider' => $provider, 'revision' => 3, 'credentials' => ['api_token' => 'synthetic']]);
        $account->id = 1;
        $task = (new Task())->forceFill(['account_id' => 1, 'account_revision' => 3, 'external_id' => $id,
            'provider_created_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 60)]);
        $row = $do ? [
            'id' => 12345, 'resource_id' => $fault === 'wrong_resource' ? 124 : 123, 'resource_type' => 'droplet',
            'type' => $fault === 'wrong_operation' ? 'shutdown' : 'destroy',
            'status' => $fault === 'incomplete' ? 'in-progress' : 'completed', 'completed_at' => $at,
        ] : [
            'resource_id' => $fault === 'wrong_resource' ? 'another-id' : $id, 'timestamp' => $at,
            'metadata' => ['method' => 'DELETE', 'request_path' => '/v2/' . ($fault === 'wrong_operation' ? 'volumes/' : 'instances/') . $id,
                'http_status_code' => $fault === 'incomplete' ? 403 : 204],
        ];
        Http::fake(fn () => Http::response([$do ? 'actions' : 'logs' => $fault === 'empty' ? [] : [$row]],
            ctype_digit($fault) ? (int) $fault : 200));
        try {
            app(MachineCloudDeletionProof::class)->event($account, $task);
            self::fail('Inconclusive deletion must not be accepted');
        } catch (CloudException $e) {
            self::assertNotSame('', $e->getMessage());
            if (!ctype_digit($fault)) self::assertSame('provider_scope_unverified', $e->getMessage());
        }
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->method() === 'GET' && parse_url($r->url(), PHP_URL_PATH) === ($do ? '/v2/actions' : '/v2/logs'));
    }
}
