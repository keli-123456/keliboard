<?php

declare(strict_types=1);

namespace App\Services\RiskCenter;

use App\Services\RiskCenter\Rules\SubscriptionRuleRotation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SubscriptionAccountActivity
{
    // Review ordering only. Composite scores are not independent observations.
    private const FAMILIES = <<<'SQL'
        COUNT(DISTINCT CASE
            WHEN code IN ('ua_blacklist','ua_block_only','ua_reset','client_ua_not_allowed','multi_ua_burst','multi_ua_pull') THEN 'client'
            WHEN code IN ('multi_region_pull','multi_region_online') THEN 'region'
            WHEN code IN ('ip_limit','online_ip_threshold','source_ip_denylist') THEN 'network'
            WHEN code IN ('rate_limit','source_batch_pull','one_time') THEN 'frequency'
        END)
        SQL;

    // The last bucket is partial on both days. Beijing has a fixed UTC+8 offset.
    public static function comparison(int $start, int $until): array
    {
        $stats = ['hourly' => array_fill(0, intdiv($until - $start, 3600) + 1, ['today' => 0, 'yesterday' => 0])];
        foreach (['today' => 0, 'yesterday' => 86400] as $day => $offset) {
            $from = $start - $offset;
            $events = DB::table('v2_subscription_control_event')->whereBetween('created_at', [$from, $until - $offset]);
            $stats[$day . '_event_accounts'] = (clone $events)->distinct()->count('user_id');
            $bucket = 'created_at - (created_at % 3600)';
            foreach ($events->selectRaw("$bucket AS hour_start, COUNT(*) AS hits")->groupByRaw($bucket)->get() as $row) {
                $stats['hourly'][intdiv($row->hour_start - $from, 3600)][$day] = (int) $row->hits;
            }
            $stats[$day . '_events'] = array_sum(array_column($stats['hourly'], $day));
        }
        return $stats;
    }

    public function page(int $from, int $until, int $page, int $size, string $filter, ?int $userId, ?string $email = null): array
    {
        $events = DB::table('v2_subscription_control_event')
            ->whereBetween('created_at', [$from, $until])
            ->when($userId, fn (Builder $q) => $q->where('user_id', $userId));
        $receipts = Schema::hasTable(SubscriptionRuleRotation::TABLE)
            ? DB::table(SubscriptionRuleRotation::TABLE)->whereBetween('applied_at', [$from, $until])
                ->when($userId, fn (Builder $q) => $q->where('user_id', $userId))
            : null;

        // An audit event may be missing even when rotation succeeded. Never multiply
        // or infer receipts by joining actions to events on account or timestamp.
        $hits = (clone $events)->selectRaw('user_id, created_at AS stamp, code, client_ip, region, ua_category');
        if ($receipts) {
            $hits->unionAll((clone $receipts)->selectRaw('user_id, applied_at, NULL, NULL, NULL, NULL'));
        }
        $accounts = DB::query()->fromSub($hits, 'hits')
            ->groupBy('hits.user_id')
            ->selectRaw("hits.user_id, COUNT(code) AS events, COUNT(*) - COUNT(code) AS resets,
                COUNT(DISTINCT code) AS rules_hit, MAX(stamp) AS last_at,
                MAX(CASE WHEN code = 'subscription_leak_guard' THEN 1 ELSE 0 END) AS leak_hit,
                COUNT(DISTINCT NULLIF(client_ip, '')) AS ips,
                COUNT(DISTINCT NULLIF(region, '')) AS regions,
                COUNT(DISTINCT NULLIF(ua_category, '')) AS clients")
            ->selectRaw(self::FAMILIES . ' AS families');
        $ranked = DB::query()->fromSub($accounts, 'ranked')
            ->join('v2_user as u', 'u.id', '=', 'ranked.user_id')
            ->where('u.is_admin', false)->where('u.is_staff', false)
            ->when($email !== null, fn (Builder $q) => $q->where('u.email', $email));

        return DB::transaction(function () use ($ranked, $size, $page, $events, $receipts, $until, $filter) {
            $filters = ['multiple' => 'rules_hit > 1', 'repeat' => 'resets > 1', 'reset' => 'resets > 0', 'leak' => 'leak_hit = 1'];
            $summary = (clone $ranked)->selectRaw('COUNT(*) AS total');
            foreach ($filters as $key => $condition) {
                $summary->selectRaw("COUNT(CASE WHEN $condition THEN 1 END) AS count_$key");
            }
            $row = $summary->first();
            $counts = ['all' => (int) $row->total];
            foreach ($filters as $key => $condition) {
                $counts[$key] = (int) $row->{'count_' . $key};
            }
            if ($filter !== 'all') {
                $ranked->whereRaw($filters[$filter]);
            }
            $total = $counts[$filter];
            if (!$receipts) {
                $counts['repeat'] = $counts['reset'] = null;
            }
            $page = min($page, max(1, (int) ceil($total / $size)));
            // Display priority only, never an input to an enforcement rule.
            $rows = $ranked->select('ranked.*', 'u.email')
                ->selectRaw('CASE WHEN resets > 1 OR leak_hit = 1 THEN 2 WHEN rules_hit > 1 OR resets > 0 THEN 1 ELSE 0 END AS priority')
                ->orderByDesc('priority')
                ->orderByDesc('families')->orderByDesc('events')->orderByDesc('last_at')->orderBy('user_id')
                ->forPage($page, $size)->get();
            $ids = $rows->pluck('user_id')->all();
            $details = $ids ? $this->details($events, $receipts, $ids) : [];
            $items = [];
            foreach ($rows as $row) {
                $item = (array) $row;
                unset($item['email']);
                $item = array_map('intval', $item);
                $item['level'] = ['normal', 'watch', 'high'][$item['priority']];
                unset($item['priority']);
                $item['email'] = trim((string) $row->email) ?: null;
                if (!$receipts) {
                    $item['resets'] = null;
                }
                $item['timeline'] = $details[$row->user_id] ?? [];
                $items[] = $item;
            }
            return ['as_of' => $until, 'page' => $page, 'total' => $total, 'counts' => $counts, 'items' => $items];
        });
    }

    public function detail(int $userId, int $start, int $until, int $days, int $retention, string $view, int $page): ?array
    {
        $from = $days === 1 ? $start : $until - $days * 86400 + 1;
        $result = ['user_id' => $userId, 'as_of' => $until, 'days' => $days, 'view' => $view,
            'retention_days' => $retention, 'page' => 1, 'items' => [], 'total' => 0];
        if (!DB::table('v2_user')->where('id', $userId)->where('is_admin', false)->where('is_staff', false)->exists()) {
            return null;
        }
        if ($days > $retention) {
            return $result + ['unavailable' => 'retention'];
        }
        if ($view === 'reviews') {
            if (!Schema::hasTable('v2_subscription_control_case_review')) {
                return $result + ['unavailable' => 'reviews'];
            }
            $feed = DB::table('v2_subscription_control_case_review')->where('user_id', $userId)
                ->whereBetween('reviewed_at', [$from, $until])->select('id', 'status', 'reviewed_at as stamp');
        } else {
            $events = DB::table('v2_subscription_control_event')->where('user_id', $userId)
                ->whereBetween('created_at', [$from, $until])
                ->selectRaw('id, created_at AS stamp, code, action, 0 AS receipt');
            $receipts = Schema::hasTable(SubscriptionRuleRotation::TABLE)
                ? DB::table(SubscriptionRuleRotation::TABLE)->where('user_id', $userId)
                    ->whereBetween('applied_at', [$from, $until])
                    ->selectRaw('id, applied_at AS stamp, rule_code AS code, action, 1 AS receipt')
                : null;
            if (!$receipts && $view === 'receipts') {
                return $result + ['unavailable' => 'receipts'];
            }
            if ($receipts && Schema::hasColumn(SubscriptionRuleRotation::TABLE, 'event_id')) {
                $events->addSelect('event_id');
                $receipts->addSelect('event_id');
            }
            if ($view === 'profile') {
                $result['summary'] = $this->page($from, $until, 1, 1, 'all', $userId)['items'][0] ?? null;
                $result['evidence'] = $this->latestEvidence($events);
            }
            $source = $view === 'receipts' ? $receipts : ($receipts ? $events->unionAll($receipts) : $events);
            $feed = DB::query()->fromSub($source, 'activity');
        }
        $size = $view === 'profile' ? 3 : 10;
        $result['total'] = $feed->count();
        $result['page'] = $view === 'profile' ? 1 : min($page, max(1, (int) ceil($result['total'] / $size)));
        $result['items'] = $feed->orderByDesc('stamp')
            ->when($view !== 'reviews', fn (Builder $q) => $q->orderByDesc('receipt'))
            ->orderByDesc('id')->forPage($result['page'], $size)->get()->map(static function ($row) {
                if (isset($row->receipt)) {
                    $row->receipt = (bool) $row->receipt;
                    if (!preg_match('/^sc_[a-f0-9]{32}$/D', $row->event_id ?? '')) unset($row->event_id);
                }
                return (array) $row;
            })->all();
        return $result;
    }

    // Select facts from a single event per rule. MAX(count) and MAX(threshold)
    // would silently combine observations from different configurations.
    private function latestEvidence(Builder $events): array
    {
        $latest = (clone $events)->select('code')->selectRaw('MAX(created_at) AS latest_at')
            ->whereIn('code', ['multi_ua_burst', 'online_ip_threshold', 'subscription_leak_guard'])
            ->groupBy('code');
        $rows = (clone $events)->joinSub($latest, 'recent', function ($join) {
            $join->on('recent.code', '=', 'v2_subscription_control_event.code')
                ->on('recent.latest_at', '=', 'v2_subscription_control_event.created_at');
        })->select('recent.code', 'hit_count', 'online_ip_count', 'risk_score', 'threshold', 'score_threshold')
            ->orderByDesc('id')->get()->unique('code');
        $facts = [];
        foreach ($rows as $row) {
            $value = match ($row->code) {
                'multi_ua_burst' => $row->hit_count,
                'online_ip_threshold' => $row->online_ip_count,
                'subscription_leak_guard' => $row->risk_score,
            };
            if ($value !== null) {
                $threshold = $row->code === 'subscription_leak_guard' ? $row->score_threshold : $row->threshold;
                $facts[] = ['code' => $row->code, 'value' => (int) $value, 'threshold' => $threshold === null ? null : (int) $threshold];
            }
        }
        return $facts;
    }

    private function details(Builder $events, ?Builder $receipts, array $ids): array
    {
        $groups = $events->whereIn('user_id', $ids)->groupBy('user_id', 'code', 'action')
            ->selectRaw('user_id, code, action, COUNT(*) AS hits, MAX(created_at) AS last_at, 0 AS receipt');
        if ($receipts) {
            $groups->unionAll($receipts->whereIn('user_id', $ids)->groupBy('user_id', 'rule_code', 'action')
                ->selectRaw('user_id, rule_code, action, COUNT(*), MAX(applied_at), 1'));
        }
        $timeline = [];
        foreach ($groups->orderByDesc('last_at')->orderByDesc('receipt')->orderBy('code')->orderBy('action')->get() as $row) {
            $timeline[$row->user_id][] = [
                'code' => $row->code, 'action' => $row->action, 'hits' => (int) $row->hits,
                'last_at' => (int) $row->last_at, 'receipt' => (bool) $row->receipt,
            ];
        }
        return $timeline;
    }
}
