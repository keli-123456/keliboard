<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\AdminAuditLog;
use App\Models\MachineCloudAccount as Account;
use App\Models\MachineCloudResource as Resource;
use App\Models\User;
use App\Utils\Helper;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

final class MachineInstanceLogins
{
    private const TABLE = 'v2_machine_instance_login';

    private function identity(Account $account, string $external, string $created): string
    {
        return hash('sha256', json_encode([(int) $account->id, $account->provider, $external, $created], JSON_THROW_ON_ERROR));
    }

    public function retain(Account $account, array $instance, #[\SensitiveParameter] mixed $password): void
    {
        if (!$account->retain_instance_login || !is_string($password) || $password === '' || strlen($password) > 1024) return;
        try {
            DB::transaction(function () use ($account, $instance, $password) {
                if (!Account::query()->whereKey($account->id)->where('revision', $account->revision)
                    ->where('provider', $account->provider)->lockForUpdate()->first()?->retain_instance_login) return;
                $identity = $this->identity($account, $instance['external_id'], $instance['provider_created_at']);
                DB::table(self::TABLE)->insert([
                    'account_id' => $account->id, 'identity' => $identity,
                    'ciphertext' => Crypt::encryptString(json_encode([$identity, $password], JSON_THROW_ON_ERROR)),
                ]);
            });
        } catch (\Throwable) {
            // Losing optional custody must never lose a successful provider receipt or replay a creation.
            try { Log::warning('Instance login was not retained', ['account_id' => $account->id, 'external_id' => $instance['external_id']]); }
            catch (\Throwable) { /* The provider receipt takes precedence even if logging is unavailable. */ }
        }
    }

    public function inventory(Account $account, int $page): array
    {
        $rows = Resource::inventoryQuery()->where('account_id', $account->id)->where('provider', $account->provider)->orderBy('id')->paginate(25, ['*'], 'page', $page);
        $items = $rows->getCollection();
        $ids = $items->mapWithKeys(fn ($r) => [$r->id => $this->identity($account, $r->external_id, $r->provider_created_at)]);
        $available = array_key_exists('retain_instance_login', $account->getAttributes()) && Schema::hasTable(self::TABLE);
        $saved = $available ? DB::table(self::TABLE)->where('account_id', $account->id)->whereIn('identity', $ids->values())->pluck('identity')->flip() : collect();
        $owners = collect();
        if (Schema::hasTable('v2_machine_owned_instance') && Schema::hasTable('v2_machine_failover_member') && Schema::hasTable('v2_machine_failover_service')) {
            $owners = DB::table('v2_machine_owned_instance as i')->join('v2_machine_failover_member as m', 'm.policy_id', '=', 'i.policy_id')
                ->join('v2_machine_failover_service as s', 's.id', '=', 'm.service_id')->whereIn('i.resource_id', $items->pluck('id'))
                ->whereIn('i.status', ['active','candidate','verified','retained'])->get(['i.resource_id','s.id as service_id','s.name as service','m.id as member_id','m.name as member','i.status'])->keyBy('resource_id');
        }
        return ['page' => $rows->currentPage(), 'pages' => $rows->lastPage(), 'total' => $rows->total(),
            'retention' => $available && in_array($account->provider, ['linode','vultr'], true) ? (bool) $account->retain_instance_login : null,
            'items' => $items->map(fn ($r) => $r->only(['id','label','external_id','region','size','public_ips','status','machine_id','installation_id'])
                + ['cleanup_state' => $r->cleanup_state, 'agent' => app(MachineCloudHealth::class)->snapshot($r)['agent'], 'ownership' => $owners->get($r->id),
                    'password_saved' => $saved->has($ids[$r->id])])->all()];
    }

    public function preference(Account $account, int $revision, bool $enabled): void
    {
        if (!in_array($account->provider, ['linode','vultr'], true) || !array_key_exists('retain_instance_login', $account->getAttributes())
            || !Schema::hasTable(self::TABLE)) throw new CloudException('retention_unavailable');
        DB::transaction(function () use ($account, $revision, $enabled) {
            $row = Account::query()->lockForUpdate()->findOrFail($account->id);
            if ($row->revision !== $revision) throw new CloudException('config_changed');
            $row->retain_instance_login = $enabled;
            $row->save();
        });
    }

    public function reveal(int $admin, int $accountId, int $resourceId, #[\SensitiveParameter] string $password, ?string $ip): string
    {
        $user = User::query()->useWritePdo()->find($admin);
        abort_unless($user && $user->is_admin && !$user->banned, 403);
        $audit = static function (string $outcome) use ($admin, $accountId, $resourceId, $ip) {
            AdminAuditLog::query()->insert(['admin_id' => $admin, 'action' => 'cloud.instance_password.'.$outcome,
                'method' => 'POST', 'uri' => '/server/machine/cloud/account/machines/reveal', 'ip' => $ip,
                'request_data' => json_encode(['account_id' => $accountId, 'resource_id' => $resourceId]),
                'created_at' => time(), 'updated_at' => time()]);
        };
        if (!$user->password || !Helper::multiPasswordVerify($user->password_algo, $user->password_salt, $password, $user->password)) {
            $audit('denied'); abort(403);
        }
        $account = Account::query()->useWritePdo()->find($accountId);
        $resource = $account ? Resource::query()->useWritePdo()->where('account_id', $accountId)->where('provider', $account->provider)->find($resourceId) : null;
        $identity = $resource ? $this->identity($account, $resource->external_id, $resource->provider_created_at) : null;
        $cipher = $identity && Schema::hasTable(self::TABLE) ? DB::table(self::TABLE)->useWritePdo()->where('account_id', $accountId)->where('identity', $identity)->value('ciphertext') : null;
        if (!$cipher) { $audit('unavailable'); abort(404); }
        try {
            $entry = json_decode(Crypt::decryptString($cipher), true, 3, JSON_THROW_ON_ERROR);
            if (($entry[0] ?? null) !== $identity || !is_string($entry[1] ?? null) || $entry[1] === '') throw new \UnexpectedValueException();
        } catch (\Throwable) { $audit('unavailable'); abort(409); }
        $audit('viewed');
        return $entry[1];
    }
}
