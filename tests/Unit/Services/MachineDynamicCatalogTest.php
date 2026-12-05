<?php

namespace Tests\Unit\Services;

use App\Models\MachineCloudAccount;
use App\Services\ServerMachine\Cloud\{CloudException, MachineCloudCatalog, MachineProvisionProviders};
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MachineDynamicCatalogTest extends TestCase
{
    public static function providers(): array { return [['linode'], ['digitalocean'], ['vultr']]; }

    #[DataProvider('providers')]
    public function test_fourth_page_template_is_accepted_then_rechecked_using_actual_dispatch_account(string $provider): void
    {
        app()->instance('encrypter', new \Illuminate\Encryption\Encrypter(str_repeat('x', 32), 'AES-256-CBC'));
        Http::swap(new \Illuminate\Http\Client\Factory());
        $account = (new MachineCloudAccount)->forceFill(['provider'=>$provider,'credentials'=>['api_token'=>'fixture-only']]);
        $client = app(MachineProvisionProviders::class)->client($account);
        $plan = ['region'=>'new-region','size'=>$provider === 'digitalocean' ? 'g6_5-2vcpu-8gb' : 'new-301','image'=>match ($provider) {
            'linode'=>'linode/ubuntu24.04','vultr'=>'2200',default=>'ubuntu-24-04-x64',
        }];
        $revoked = false; $truncated = false;
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($provider, $plan, &$revoked, &$truncated) {
            self::assertSame('GET', $request->method());
            self::assertTrue($request->hasHeader('Authorization', 'Bearer fixture-only'));
            $key = basename(parse_url($request->url(), PHP_URL_PATH));
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $q);
            $page = (int) ($q['cursor'] ?? $q['page'] ?? 1);
            if ($key === 'settings') return Http::response(['backups_enabled'=>false]);
            if ($key === 'account') return Http::response(['account'=>['status'=>'active']]);
            if ($key === 'availability' && $provider === 'vultr') return Http::response(['available_plans'=>$revoked ? [] : ['new-301']]);
            $rows = match ($key) {
                'availability' => [['plan'=>'new-301','region'=>'new-region','available'=>!$revoked]],
                'regions' => [['id'=>'new-region','slug'=>'new-region','status'=>'ok','available'=>true,'site_type'=>'core','capabilities'=>['Metadata','Linodes']]],
                'types','sizes','plans' => array_map(fn ($n) => [
                    'id'=>"new-$n",'slug'=>$n === 301 ? $plan['size'] : "new-$n",'type'=>'new-family','class'=>'premium','available'=>!$revoked,
                    'regions'=>['new-region'],'locations'=>['new-region'],'vcpus'=>2,'memory'=>4096,'disk'=>12000,
                ], range(1,301)),
                'os','images' => [['id'=>$plan['image'],'slug'=>$plan['image'],'is_public'=>true,'public'=>true,'status'=>'available',
                    'type'=>'base','arch'=>'x64','family'=>'ubuntu','deprecated'=>false,'capabilities'=>['cloud-init'],'regions'=>['new-region']]],
                default => throw new \RuntimeException('Unexpected fixture request'),
            };
            $pages = (int) ceil(count($rows)/100); $batch = array_slice($rows, ($page-1)*100, 100);
            if ($truncated && $page === 4) $batch = [];
            if ($provider === 'linode') return Http::response(['data'=>$batch,'pages'=>$pages,'page'=>$page,'results'=>count($rows)]);
            $body = [$key=>$batch, 'meta'=>['total'=>count($rows)]];
            if ($page < $pages && $provider === 'vultr') $body['meta']['links']['next'] = (string) ($page+1);
            if ($page < $pages && $provider === 'digitalocean') $body['links']['pages']['next'] = 'https://not-followed.invalid/';
            return Http::response($body);
        });
        $catalog = $client->catalog($account);
        self::assertTrue(MachineProvisionProviders::validTemplateIds($provider, ...array_values($plan)));
        self::assertFalse(MachineProvisionProviders::validTemplateIds($provider, $plan['region'], '../plan', $plan['image']));
        self::assertNull($catalog['regions'][0]['reason']);
        self::assertCount(301, $catalog['sizes']);
        self::assertSame($catalog, MachineCloudCatalog::template($plan, $catalog));
        $client->preflight($account, $plan);
        $truncated = true;
        try {
            $client->preflight($account, $plan);
            self::fail('An incomplete last page must never authorize dispatch');
        } catch (CloudException $error) { self::assertSame('catalog_incomplete', $error->getMessage()); }
        $truncated = false;
        $revoked = true;
        $this->expectException(CloudException::class);
        $this->expectExceptionMessage('bootstrap_unsupported');
        $client->preflight($account, $plan);
    }
}
