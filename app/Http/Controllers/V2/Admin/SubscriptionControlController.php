<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateSubscriptionControlAiReviewJob;
use App\Services\SubscriptionControlAiAdvisorService;
use App\Services\SubscriptionControlHighRiskUserService;
use App\Services\SubscriptionControlCaseReviewService;
use App\Services\SubscriptionAiAutomationService;
use App\Services\SubscriptionAiBenchmarkService;
use App\Services\RiskCenter\SubscriptionPolicy;
use App\Services\RiskCenter\Rules\SubscriptionLegacyUa;
use App\Services\RiskCenter\Rules\SubscriptionRuleHealth;
use App\Services\RiskCenter\SubscriptionAccountActivity;
use App\Services\RiskCenter\Rules\SubscriptionRiskResponsePolicy;
use App\Services\RiskCenter\Rules\SubscriptionUaBurst;
use App\Services\RiskCenter\Rules\SubscriptionRuleRotation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use App\Services\RiskCenter\Rules\SubscriptionControlEventStore;
use App\Services\RiskCenter\Rules\SubscriptionSourceIpBlockService;

class SubscriptionControlController extends Controller
{
    private const RECENT_EVENTS_KEY = 'subscription_control:recent_events';

    public function policy(): JsonResponse
    {
        if (!SubscriptionPolicy::builtin()) return $this->success(['owner' => 'legacy']);
        return $this->success($this->policyView(SubscriptionPolicy::row()));
    }

    public function savePolicy(Request $request): JsonResponse
    {
        if (!SubscriptionPolicy::builtin()) return $this->fail([409, 'subscription_policy_not_builtin']);
        $input = $request->validate(['revision' => 'required|string|size:64', 'enabled' => 'sometimes|boolean', 'rules' => 'sometimes|array']);
        $changes = $input['rules'] ?? [];
        $fields = $this->ruleFields();
        foreach ($changes as $key => $value) {
            if (!isset($fields[$key]) || !match ($fields[$key]['type']) {
                'boolean' => is_bool($value),
                'number' => is_int($value),
                'action' => in_array($value, $fields[$key]['options'], true)
                    || SubscriptionRiskResponsePolicy::validAction($value, $fields[$key]['combine_with_rotation'] ?? []),
                'text', 'string' => is_string($value),
                default => false,
            }) return $this->fail([422, 'invalid_subscription_rule']);
            if (in_array($key, ['ua_reset_keywords', 'ua_reset_exclude_keywords'], true)
                && !SubscriptionLegacyUa::validList((string) $value)) {
                return $this->fail([422, 'invalid_legacy_ua_version']);
            }
        }
        return DB::transaction(function () use ($input, $changes) {
            $row = SubscriptionPolicy::row(true);
            if (!hash_equals($this->policyRevision($row), $input['revision'])) return $this->fail([409, 'subscription_policy_changed']);
            if (array_key_exists('enabled', $input)) $row->is_enabled = (bool) $input['enabled'];
            if ($changes) $row->config = json_encode(array_replace(SubscriptionPolicy::decode($row->config), $changes), JSON_THROW_ON_ERROR);
            $row->saveOrFail();
            return $this->success($this->policyView($row));
        });
    }

    private function policyRevision(\App\Models\SubscriptionRiskPolicy $row): string
    {
        return hash('sha256', (int) $row->is_enabled . ':' . $row->config);
    }

    private function policyView(\App\Models\SubscriptionRiskPolicy $row): array
    {
        return ['owner' => 'builtin', 'enabled' => $row->is_enabled, 'revision' => $this->policyRevision($row),
            'recent_errors' => SubscriptionRuleHealth::recent(),
            'rules' => SubscriptionPolicy::decode($row->config) + [SubscriptionUaBurst::SWITCH => false], 'fields' => $this->ruleFields()];
    }

    private function ruleFields(): array
    {
        return SubscriptionPolicy::fields() + SubscriptionRiskResponsePolicy::fields() + SubscriptionUaBurst::FIELD;
    }

    public function benchmark(Request $request, SubscriptionAiBenchmarkService $service): JsonResponse
    {
        $data = $request->validate(['site_id' => ['required', 'integer', 'min:0']]);
        return $this->success($service->overview((int) $data['site_id']));
    }

    public function startBenchmark(Request $request, SubscriptionAiBenchmarkService $service): JsonResponse
    {
        $data = $request->validate(['site_id' => ['required', 'integer', 'min:0'], 'confirmed' => ['required', 'accepted']]);
        try { return $this->success($service->start((int) $data['site_id'], (int) $request->user()->id, true)); }
        catch (\RuntimeException $error) { return $this->advisorFailure($error->getMessage()); }
    }

    public function labelBenchmark(Request $request, SubscriptionAiBenchmarkService $service): JsonResponse
    {
        $data = $request->validate(['case_id' => ['required', 'integer', 'min:1'], 'truth' => ['required', 'in:benign,abuse,uncertain'], 'attested' => ['required', 'accepted']]);
        try { return $this->success($service->label((int) $data['case_id'], $data['truth'], true, (int) $request->user()->id)); }
        catch (\RuntimeException $error) { return $this->advisorFailure($error->getMessage()); }
    }

    public function approveBenchmark(Request $request, SubscriptionAiBenchmarkService $service): JsonResponse
    {
        $data = $request->validate(['run_id' => ['required', 'integer', 'min:1'], 'user_ids' => ['required', 'array', 'min:1', 'max:10'],
            'user_ids.*' => ['required', 'integer', 'min:1', 'distinct'], 'confirmed' => ['required', 'accepted'], 'operations_confirmed' => ['required', 'accepted']]);
        try { return $this->success($service->approve((int) $data['run_id'], array_map('intval', $data['user_ids']), true, true, (int) $request->user()->id)); }
        catch (\RuntimeException $error) { return $this->advisorFailure($error->getMessage()); }
    }

    public function cancelBenchmark(Request $request, SubscriptionAiBenchmarkService $service): JsonResponse
    {
        $data = $request->validate(['run_id' => ['required', 'integer', 'min:1']]);
        try { return $this->success($service->cancel((int) $data['run_id'], (int) $request->user()->id)); }
        catch (\RuntimeException $error) { return $this->advisorFailure($error->getMessage()); }
    }

    public function automation(SubscriptionAiAutomationService $service): JsonResponse
    {
        return $this->success($service->overview());
    }

    public function saveAutomation(Request $request, SubscriptionAiAutomationService $service): JsonResponse
    {
        $data = $request->validate([
            'ai_auto_enabled' => ['required', 'boolean'], 'ai_auto_allow_reset_token' => ['required', 'boolean'],
            'ai_auto_allow_suspend' => ['required', 'boolean'], 'ai_auto_notify' => ['required', 'boolean'],
            'ai_auto_max_seconds' => ['required', 'integer', 'min:60', 'max:900'],
            'ai_auto_hourly_budget' => ['required', 'integer', 'min:1', 'max:30'],
            'ai_auto_active_limit' => ['required', 'integer', 'min:1', 'max:20'], 'confirmed' => ['required', 'boolean'],
            'expected_revision' => ['required', 'integer', 'min:1'],
            'ai_auto_mode' => ['required', 'in:shadow,independent,legacy'],
            'ai_auto_site_ids' => ['sometimes', 'nullable', 'array', 'max:100'],
            'ai_auto_site_ids.*' => ['required', 'integer', 'min:0', 'distinct'],
        ]);
        try { return $this->success($service->saveSettings($data, (bool) $data['confirmed'], (int) $request->user()->id, (int) $data['expected_revision'])); }
        catch (\RuntimeException $error) { return $this->advisorFailure($error->getMessage()); }
    }

    public function runAutomation(SubscriptionAiAutomationService $service): JsonResponse
    {
        return $this->success($service->tick());
    }

    public function stopAutomation(Request $request, SubscriptionAiAutomationService $service): JsonResponse
    {
        return $this->success($service->saveSettings(array_merge($service->settings(), ['ai_auto_enabled' => false,
            'ai_auto_allow_reset_token' => false, 'ai_auto_allow_suspend' => false]), false, (int) $request->user()->id));
    }

    public function revokeAutomation(Request $request, int $actionId, SubscriptionAiAutomationService $service): JsonResponse
    {
        return $this->success($service->revoke($actionId, (int) $request->user()->id));
    }

    public function reviewAutomation(Request $request, int $actionId, SubscriptionAiAutomationService $service): JsonResponse
    {
        $data = $request->validate(['verdict' => ['required', 'in:confirmed,false_positive,uncertain']]);
        try { return $this->success($service->review($actionId, $data['verdict'], (int) $request->user()->id)); }
        catch (\RuntimeException $error) { return $this->advisorFailure($error->getMessage()); }
    }

    public function overview(Request $request): JsonResponse
    {
        $limit = max(1, min(100, (int) $request->input('limit', 50)));
        $email = trim((string) $request->input('email', ''));
        $store = new SubscriptionControlEventStore();
        $events = $store->recent($limit, $email);

        if (empty($events)) {
            $events = $this->recentEventsFromCache($limit, $email);
        }

        $blockedToday = (int) Cache::get('subscription_control:blocked_count:' . date('Y-m-d'), 0);
        $resetCount = count(array_filter($events, fn(array $event) => in_array((string) ($event['action'] ?? ''), ['reset_token', 'reset_token_uuid', 'reset_subscription', 'reset_uuid'], true)));
        $ipIntelligenceStats = $this->ipIntelligenceStats($events);

        $now = CarbonImmutable::now('Asia/Shanghai');
        return $this->success([
            'stats' => [
                'blocked_today' => $blockedToday,
                'recent_event_count' => count($events),
                'recent_reset_count' => $resetCount,
                'last_trigger_at' => $events[0]['created_at'] ?? null,
            ] + DB::transaction(fn () => $this->dailyResetStats($now) + $this->dailyRuleStats($now)) + $ipIntelligenceStats,
            'recent_events' => $events,
        ]);
    }

    public function sourceIpBlocks(SubscriptionSourceIpBlockService $service): JsonResponse
    {
        return $this->success($service->list());
    }

    public function accountActivity(Request $request, SubscriptionAccountActivity $activity): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        $input = $request->validate([
            'as_of' => 'required|integer|min:1',
            'page' => 'required|integer|min:1|max:1000000',
            'per_page' => 'required|integer|in:6,12,24',
            'filter' => 'required|in:all,multiple,reset,repeat,leak',
            'user_id' => 'sometimes|integer|min:1|max:2147483647|prohibits:email',
            'email' => 'sometimes|string|email|max:254',
        ]);
        $until = (int) $input['as_of'];
        $result = $activity->page($this->activityStart($until), $until, (int) $input['page'],
            (int) $input['per_page'], $input['filter'], $request->integer('user_id') ?: null, $input['email'] ?? null);
        return $this->success($result)->header('Cache-Control', 'private, no-store');
    }

    private function activityStart(int $until): int
    {
        $now = CarbonImmutable::now('Asia/Shanghai');
        $start = $now->startOfDay()->timestamp;
        abort_unless($until >= $start && $until <= $now->timestamp, 409);
        return $start;
    }

    public function activityDetail(Request $request, int $userId, SubscriptionAccountActivity $activity): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        $input = $request->validate([
            'as_of' => 'required|integer|min:1',
            'days' => 'required|integer|in:1,7,30',
            'view' => 'required|in:profile,events,receipts,reviews',
            'page' => 'required|integer|min:1|max:1000000',
        ]);
        $until = (int) $input['as_of'];
        $start = $this->activityStart($until);
        abort_unless(SubscriptionPolicy::builtin(), 409);
        $config = SubscriptionPolicy::decode(SubscriptionPolicy::row()->config);
        $retention = max(3, min(30, (int) ($config['event_retention_days'] ?? 14)));
        $result = DB::transaction(fn () => $activity->detail(
            $userId, $start, $until, (int) $input['days'], $retention, $input['view'], (int) $input['page']
        ));
        abort_if($result === null, 404);
        return $this->success($result)->header('Cache-Control', 'private, no-store');
    }

    private function dailyResetStats(CarbonImmutable $now): array
    {
        if (!Schema::hasTable(SubscriptionRuleRotation::TABLE)) {
            return ['today_reset_accounts' => null, 'today_reset_count' => null];
        }

        $accounts = DB::table(SubscriptionRuleRotation::TABLE)
            ->whereBetween('applied_at', [$now->startOfDay()->timestamp, $now->timestamp])
            ->groupBy('user_id')->selectRaw('COUNT(*) AS rotations');
        $totals = DB::query()->fromSub($accounts, 'per_account')
            ->selectRaw('COUNT(*) AS accounts, SUM(rotations) AS resets, SUM(CASE WHEN rotations > 1 THEN 1 ELSE 0 END) AS repeated')
            ->first();

        return ['today_reset_accounts' => (int) $totals->accounts, 'today_reset_count' => (int) $totals->resets,
            'today_repeat_accounts' => (int) $totals->repeated];
    }

    private function dailyRuleStats(CarbonImmutable $now): array
    {
        $window = [$now->startOfDay()->timestamp, $now->timestamp];
        $stats = [];
        if (Schema::hasTable('v2_subscription_control_event')) {
            $stats['as_of'] = $now->timestamp;
            $stats += SubscriptionAccountActivity::comparison(...$window);
            $pulls = (int) Cache::get('subscription_control:telemetry:pulls:' . $now->toDateString());
            $stats['today_rule_hits'] = DB::table('v2_subscription_control_event')->whereBetween('created_at', $window)
                ->groupBy('code')->selectRaw('code, COUNT(*) AS hits, COUNT(DISTINCT user_id) AS accounts')
                ->orderByDesc('hits')->orderBy('code')->get()->map(static fn ($row) => [
                    'code' => $row->code, 'hits' => (int) $row->hits, 'accounts' => (int) $row->accounts,
                    // Scheduled scans and deferred burst alerts are not one event per pull.
                    'pull_percent' => $pulls >= $row->hits && !in_array($row->code, ['online_ip_threshold','multi_ua_burst'], true)
                        ? round(100 * $row->hits / $pulls, 3) : null,
                ])->all();
        }
        if (Schema::hasTable('v2_subscription_control_case_review')) {
            $reviews = DB::table('v2_subscription_control_case_review')->whereBetween('reviewed_at', $window)
                ->whereIn('status', ['false_positive','confirmed_leak'])->groupBy('status')
                ->selectRaw('status, COUNT(*) AS total')->pluck('total', 'status');
            $stats['today_verdicts'] = ['false_positive' => (int) ($reviews['false_positive'] ?? 0),
                'confirmed_leak' => (int) ($reviews['confirmed_leak'] ?? 0)];
        }
        return $stats;
    }

    public function unblockSourceIp(Request $request, SubscriptionSourceIpBlockService $service): JsonResponse
    {
        $data = $request->validate([
            'entry' => ['required', 'string', 'max:128'],
        ]);

        return $this->success($service->unblock((string) $data['entry']));
    }

    public function aiAdvisor(SubscriptionControlAiAdvisorService $service): JsonResponse
    {
        return $this->success($service->overview());
    }

    public function analyzeWithAi(Request $request, SubscriptionControlAiAdvisorService $service): JsonResponse
    {
        $data = $request->validate([
            'window_days' => ['nullable', 'integer', 'min:3', 'max:30'],
        ]);

        try {
            $review = $service->create((int) ($request->user()?->id ?? 0), (int) ($data['window_days'] ?? 7));
            GenerateSubscriptionControlAiReviewJob::dispatch((int) $review->id)->afterResponse();

            return $this->success($service->serialize($review));
        } catch (\RuntimeException $exception) {
            return $this->advisorFailure($exception->getMessage());
        }
    }

    public function applyAiSuggestions(Request $request, int $reviewId, SubscriptionControlAiAdvisorService $service): JsonResponse
    {
        $data = $request->validate([
            'suggestion_ids' => ['required', 'array', 'min:1', 'max:9'],
            'suggestion_ids.*' => ['required', 'string', 'max:64'],
        ]);

        try {
            return $this->success($service->serialize($service->apply($reviewId, $data['suggestion_ids'])));
        } catch (\RuntimeException $exception) {
            return $this->advisorFailure($exception->getMessage());
        }
    }

    public function rollbackAiSuggestions(int $reviewId, SubscriptionControlAiAdvisorService $service): JsonResponse
    {
        try {
            return $this->success($service->serialize($service->rollback($reviewId)));
        } catch (\RuntimeException $exception) {
            return $this->advisorFailure($exception->getMessage());
        }
    }

    public function accountProfile(Request $request, int $userId, SubscriptionControlHighRiskUserService $service): JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);
        $profile = $service->accountProfile($userId);
        abort_if($profile === null, 404);
        return $this->success($profile)->header('Cache-Control', 'private, no-store');
    }

    public function reviewHighRiskCase(
        Request $request,
        int $userId,
        SubscriptionControlCaseReviewService $service
    ): JsonResponse {
        $data = $request->validate([
            'status' => ['required', 'string', 'in:watching,confirmed_leak,false_positive,cleared'],
            'note' => ['nullable', 'string', 'max:1000'],
            'suspicion_score' => ['nullable', 'integer', 'min:0', 'max:100'],
            'verdict' => ['nullable', 'string', 'max:64'],
            'confidence' => ['nullable', 'string', 'max:32'],
            'case_evidence' => ['nullable', 'array', 'max:16'],
            'case_evidence.*' => ['string', 'max:64'],
            'false_positive_factors' => ['nullable', 'array', 'max:12'],
            'false_positive_factors.*' => ['string', 'max:64'],
            'post_reset_retrigger_count' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'last_trigger_at' => ['nullable', 'integer', 'min:0'],
            'model_version' => ['nullable', 'string', 'max:32'],
            'credential_review_proof' => ['nullable', 'string', 'max:110'],
        ]);

        try {
            return $this->success($service->review(
                $userId,
                (string) $data['status'],
                isset($data['note']) ? (string) $data['note'] : null,
                (int) ($request->user()?->id ?? 0),
                $data
            ));
        } catch (\RuntimeException $exception) {
            return $this->advisorFailure($exception->getMessage());
        }
    }
    private function advisorFailure(string $code): JsonResponse
    {
        return response()->json([
            'status' => 'fail',
            'message' => $code,
            'data' => null,
            'error' => $code,
        ], $code === 'case_evidence_changed' ? 409 : 422);
    }

    private function recentEventsFromCache(int $limit, string $email = ''): array
    {
        $events = Cache::get(self::RECENT_EVENTS_KEY, []);
        if (!is_array($events)) {
            return [];
        }

        $events = array_values(array_filter($events, fn($item) => is_array($item)));
        $retentionCutoff = time() - (3 * 86400);
        $events = array_values(array_filter($events, fn(array $event): bool => (int) ($event['created_at'] ?? 0) >= $retentionCutoff));
        if ($email !== '') {
            $needle = strtolower($email);
            $events = array_values(array_filter($events, function (array $event) use ($needle): bool {
                $eventEmail = strtolower(trim((string) ($event['email'] ?? '')));

                return $eventEmail !== '' && str_contains($eventEmail, $needle);
            }));
        }

        usort($events, fn(array $a, array $b) => (int) ($b['created_at'] ?? 0) <=> (int) ($a['created_at'] ?? 0));
        return array_slice($events, 0, $limit);
    }

    private function ipIntelligenceStats(array $events): array
    {
        $stats = [
            'ip_intelligence_event_count' => 0,
            'ip_intelligence_labeled_count' => 0,
            'ip_intelligence_hosting_count' => 0,
            'ip_intelligence_proxy_count' => 0,
            'ip_intelligence_unknown_count' => 0,
        ];

        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }

            $stats['ip_intelligence_event_count']++;
            $type = strtolower(trim((string) ($event['ip_type'] ?? 'unknown')));
            if ($type === 'hosting') {
                $stats['ip_intelligence_labeled_count']++;
                $stats['ip_intelligence_hosting_count']++;
            } elseif ($type === 'proxy') {
                $stats['ip_intelligence_labeled_count']++;
                $stats['ip_intelligence_proxy_count']++;
            } elseif (in_array($type, ['residential', 'private'], true)) {
                $stats['ip_intelligence_labeled_count']++;
            } else {
                $stats['ip_intelligence_unknown_count']++;
            }
        }

        return $stats;
    }
}
