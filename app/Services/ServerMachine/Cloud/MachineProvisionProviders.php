<?php
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount;
use Symfony\Component\Yaml\Yaml;

class MachineProvisionProviders
{
    public const SUPPORTED = ['linode', 'digitalocean', 'vultr'];
    public const PLAN_ID_PATTERN = '/^[a-z0-9][a-z0-9._-]{0,59}$/D';

    public static function validInstanceId(string $provider, string $id): bool
    {
        return match ($provider) {
            'linode', 'digitalocean' => (bool) preg_match('/^[1-9][0-9]{0,15}$/D', $id),
            'vultr' => \Illuminate\Support\Str::isUuid($id),
            default => false,
        };
    }

    public function client(MachineCloudAccount $account, ?array $plan = null): ProvisionClient
    {
        if ($plan !== null && ($plan['provider'] ?? 'linode') !== $account->provider) throw new CloudException('provider_mismatch');
        return app(match ($account->provider) {
            'linode' => LinodeProvisionClient::class, 'digitalocean' => DigitalOceanProvisionClient::class,
            'vultr' => VultrProvisionClient::class, default => throw new CloudException('unsupported_provider'),
        });
    }
    public function cost(MachineCloudAccount $account): FailoverCostClient
    {
        return app(match ($account->provider) {
            'linode' => LinodeFailoverCostClient::class, 'digitalocean' => DigitalOceanFailoverCostClient::class,
            'vultr' => VultrFailoverCostClient::class, default => throw new CloudException('unsupported_provider'),
        });
    }
    public static function assertProvider(MachineCloudAccount $account, string $expected): void
    {
        if ($account->provider !== $expected) throw new CloudException('provider_mismatch');
    }
    public static function templateOptions(string $provider): array
    {
        $prefix = $provider === 'linode' ? 'machine_provision.supported_' : 'machine_provision.providers.' . $provider . '.';
        $result = [];
        foreach (['regions', 'sizes', 'images'] as $key) {
            $options = in_array($provider, self::SUPPORTED, true) ? config($prefix . $key, []) : [];
            $result[$key] = is_array($options) && array_is_list($options) ? $options : [];
        }
        return $result;
    }
    // Structural guard only. Membership and compatibility are proved by MachineCloudCatalog.
    public static function validTemplateIds(string $provider, string $region, string $size, string $image): bool
    {
        return in_array($provider, self::SUPPORTED, true) && preg_match('/^[a-z0-9-]{1,60}$/D', $region)
            && preg_match(self::PLAN_ID_PATTERN, $size)
            && preg_match(match ($provider) {
                'linode' => LinodeClient::PUBLIC_IMAGE_ID_PATTERN,
                'vultr' => '/^[1-9][0-9]{0,9}$/D',
                default => '/^[a-z0-9-]{1,80}$/D',
            }, $image);
    }
    public static function requestIdentity(string $provider, array $request): array
    {
        $result = ['label' => $request[$provider === 'digitalocean' ? 'name' : 'label'] ?? null,
            'region' => $request['region'] ?? null,
            'size' => $request[match ($provider) { 'linode' => 'type', 'digitalocean' => 'size', 'vultr' => 'plan', default => throw new CloudException('unsupported_provider') }] ?? null,
            'image' => $provider === 'vultr' && is_int($request['os_id'] ?? null) ? (string) $request['os_id'] : ($request['image'] ?? null)];
        foreach ($result as $value) if (!is_string($value) || $value === '' || strlen($value) > 120 || preg_match('/[\x00-\x1F\x7F]/', $value))
            throw new CloudException('provider_invalid');
        return $result;
    }
    public static function cloudInit(array $plan, string $bootstrap): string
    {
        $data = Yaml::parse($bootstrap);
        if (!is_array($data)) throw new CloudException('invalid_bootstrap_identity');
        // Raw public keys are installed in this VM only, never imported into the provider account.
        $data['ssh_pwauth'] = false;
        if ($plan['authorized_keys']) $data['ssh_authorized_keys'] = $plan['authorized_keys'];
        $value = "#cloud-config\n" . Yaml::dump($data, 8, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
        if (strlen(base64_encode($value)) > 65535) throw new CloudException('bootstrap_too_large');
        return $value;
    }
    public static function cents(mixed $price): int
    {
        if (!is_numeric($price) || !is_finite((float) $price) || $price < 0 || $price > 10000
            || abs(round((float) $price * 100) - (float) $price * 100) > .000001) throw new CloudException('cost_price_unverified');
        return (int) round((float) $price * 100);
    }
}
