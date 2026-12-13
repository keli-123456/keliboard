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
                COUNT(DISTINCT NULLIF(client_ip, '')) AS ips,
                COUNT(DISTINCT NULLIF(region, '')) AS regions,
                COUNT(DISTINCT NULLIF(ua_category, '')) AS clients")
            ->selectRaw(self::FAMILIES . ' AS families');
        $ranked = DB::query()->fromSub($accounts, 'ranked')
            ->join('v2_user as u', 'u.id', '=', 'ranked.user_id')
            ->where('u.is_admin', false)->where('u.is_staff', false)
            ->when($email !== null, fn (Builder $q) => $q->where('u.email', $email))
            ->select('ranked.*', 'u.email')
            ->when($filter === 'multiple', fn (Builder $q) => $q->where('rules_hit', '>', 1))
            ->when($filter === 'reset', fn (Builder $q) => $q->where('resets', '>', 0));

        return DB::transaction(function () use ($ranked, $size, $page, $events, $receipts, $until) {
            $total = $ranked->count();
            $page = min($page, max(1, (int) ceil($total / $size)));
            $rows = $ranked->orderByRaw('CASE WHEN resets > 1 THEN 2 WHEN families > 1 THEN 1 ELSE 0 END DESC')
                ->orderByDesc('families')->orderByDesc('events')->orderByDesc('last_at')->orderBy('user_id')
                ->forPage($page, $size)->get();
            $ids = $rows->pluck('user_id')->all();
            $details = $ids ? $this->details($events, $receipts, $ids) : [];
            $items = [];
            foreach ($rows as $row) {
                $item = (array) $row;
                unset($item['email']);
                $item = array_map('intval', $item);
                $item['email'] = trim((string) $row->email) ?: null;
                if (!$receipts) {
                    $item['resets'] = null;
                }
                $item['timeline'] = $details[$row->user_id] ?? [];
                $items[] = $item;
            }
            return ['as_of' => $until, 'page' => $page, 'total' => $total, 'items' => $items];
        });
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
