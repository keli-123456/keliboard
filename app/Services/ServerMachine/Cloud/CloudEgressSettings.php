<?php

namespace App\Services\ServerMachine\Cloud;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class CloudEgressSettings
{
    public const TABLE = 'v2_machine_cloud_egress';
    private const DEFAULTS = ['enabled'=>false, 'scheme'=>'socks5', 'host'=>'', 'port'=>1080,
        'username'=>'', 'password'=>'', 'fallback'=>false];

    public function read(bool $allowLegacy = false): array
    {
        try {
            $row = DB::table(self::TABLE)->useWritePdo()->where('id', 1)->first(['revision', 'settings']);
        } catch (QueryException $e) {
            // An uninstalled migration is distinct from a denied grant or unavailable DB.
            if ($allowLegacy && ($e->getCode() === '42S02' || str_contains($e->getMessage(), 'no such table: '.self::TABLE)))
                return self::DEFAULTS + ['revision'=>0];
            throw new CloudException('egress_settings_unavailable');
        }
        if (!$row) throw new CloudException('egress_settings_unavailable');
        $config = $row->settings === null ? self::DEFAULTS : json_decode(Crypt::decryptString($row->settings), true, 4, JSON_THROW_ON_ERROR);
        return $config + ['revision'=>(int)$row->revision];
    }

    public function present(array $config): array
    {
        $config['has_password'] = $config['password'] !== '';
        unset($config['password']);
        return $config;
    }

    public function draft(array $input): array
    {
        $old = $this->read();
        if ((int)$input['revision'] !== $old['revision']) throw new CloudException('config_changed');
        $new = ['enabled'=>(bool)$input['enabled'], 'scheme'=>$input['scheme'], 'port'=>(int)$input['port'],
            'host'=>strtolower(trim((string)($input['host'] ?? ''))), 'username'=>(string)($input['username'] ?? ''),
            'password'=>(string)($input['password'] ?? ''), 'fallback'=>(bool)$input['fallback']];
        if (($new['enabled'] || $new['host'] !== '') && !self::validHost($new['host'])) throw new CloudException('egress_invalid_host');
        if ($new['password'] === '' && $old['password'] !== '' && empty($input['clear_password'])) {
            foreach (['scheme','host','port','username'] as $key)
                if ($new[$key] !== $old[$key]) throw new CloudException('egress_password_required');
            $new['password'] = $old['password'];
        }
        if ($new['password'] !== '' && $new['username'] === '') throw new CloudException('egress_password_required');
        return $new + ['revision'=>$old['revision']];
    }

    public function save(array $config, int $admin): array
    {
        $revision = $config['revision'];
        unset($config['revision']);
        if (DB::table(self::TABLE)->where('id', 1)->where('revision', $revision)->update([
            'revision'=>$revision + 1, 'admin_id'=>$admin, 'changed_at'=>time(),
            'settings'=>Crypt::encryptString(json_encode($config, JSON_THROW_ON_ERROR)),
        ]) !== 1) throw new CloudException('config_changed');
        return $this->present($config + ['revision'=>$revision + 1]);
    }

    public static function publicIp(string $host): bool
    {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false
            && (!str_contains($host, ':') || (preg_match('/^[23]/i', $host) && !str_starts_with(strtolower($host), '2002:')));
    }

    public static function validHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) return self::publicIp($host);
        return strlen($host) <= 253 && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && preg_match('/\.[a-z]{2,63}$/D', $host);
    }
}
