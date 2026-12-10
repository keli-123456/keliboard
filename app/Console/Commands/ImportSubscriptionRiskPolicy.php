<?php

namespace App\Console\Commands;

use App\Models\Plugin;
use App\Models\SubscriptionRiskPolicy;
use App\Services\RiskCenter\SubscriptionPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ImportSubscriptionRiskPolicy extends Command
{
    protected $signature = 'risk-center:import-subscription {--source= : database or enabled-cache} {--confirm= : Import the reviewed digest; without this option, only inspect}';
    protected $description = 'Review and import an existing subscription policy without running any risk actions';

    public function handle(): int
    {
        $source = $this->option('source');
        if (SubscriptionPolicy::builtin() || !in_array($source, ['database', 'enabled-cache'], true)) {
            $this->error('Select a legacy source before cutover.');
            return self::FAILURE;
        }
        $confirm = $this->option('confirm');
        return DB::transaction(function () use ($source, $confirm) {
            $query = Plugin::query()->useWritePdo()->where('code', SubscriptionPolicy::CODE);
            $row = ($confirm ? $query->lockForUpdate() : $query)->first();
            $list = Cache::get('plugins:enabled:list');
            $matches = array_values(array_filter(is_array($list) ? $list : [], static fn ($r) =>
                is_array($r) && ($r['code'] ?? null) === SubscriptionPolicy::CODE));
            if (count($matches) > 1) throw new RuntimeException('ambiguous_cached_policy');
            $db = $row ? ['enabled' => (bool) $row->is_enabled, 'rules' => self::rules($row->config)] : null;
            $cached = $matches ? ['enabled' => true, 'rules' => self::rules($matches[0]['config'] ?? null)] : null;
            $selected = $source === 'database' ? $db : $cached;
            if (!$selected || !$selected['rules']) {
                $this->error('Selected source missing or empty. No defaults were imported.');
                return self::FAILURE;
            }
            $rules = $selected['rules'];
            $differentFields = [];
            if ($db !== null && $cached !== null) {
                foreach (array_keys(SubscriptionPolicy::fields()) as $key) {
                    if (array_key_exists($key, $db['rules']) !== array_key_exists($key, $cached['rules'])
                        || ($db['rules'][$key] ?? null) !== ($cached['rules'][$key] ?? null)) $differentFields[] = $key;
                }
            }
            // Bind approval to both views. Never display IP lists, identifiers or configuration secrets.
            $digest = hash('sha256', json_encode([$source, $db, $cached], JSON_THROW_ON_ERROR));
            $this->line(json_encode(['source' => $source, 'database_present' => $db !== null, 'cache_present' => $cached !== null,
                'sources_agree' => $db === $cached, 'differing_fields' => $differentFields,
                'enabled' => $selected['enabled'], 'ai_gate' => $db['enabled'] ?? false,
                'enable_rate_limit' => (bool) ($rules['enable_rate_limit'] ?? false),
                'rate_limit_requests' => (int) ($rules['rate_limit_requests'] ?? 10), 'rate_limit_window' => (int) ($rules['rate_limit_window'] ?? 86400),
                'digest' => $digest], JSON_THROW_ON_ERROR));
            if ($confirm === null) return self::SUCCESS;
            if (!hash_equals($digest, $confirm)) {
                $this->error('Digest mismatch. Review the current sources again.');
                return self::FAILURE;
            }
            $existing = SubscriptionRiskPolicy::query()->whereKey(1)->lockForUpdate()->first();
            if ($existing) {
                $this->line('Policy already exists; nothing overwritten.');
                return hash_equals($existing->import_digest, $digest) ? self::SUCCESS : self::FAILURE;
            }
            SubscriptionRiskPolicy::query()->insert(['id' => 1, 'is_enabled' => $selected['enabled'], 'ai_gate_enabled' => $db['enabled'] ?? false,
                'config' => json_encode($rules, JSON_THROW_ON_ERROR), 'import_digest' => $digest, 'created_at' => now(), 'updated_at' => now()]);
            return self::SUCCESS;
        });
    }

    private static function rules(mixed $raw): array
    {
        if ($raw === null || $raw === '') return [];
        return SubscriptionPolicy::decode($raw);
    }
}
