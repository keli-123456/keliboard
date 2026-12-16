<?php
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverHandoverGrant as Grant;
use App\Models\MachineFailoverExecutionMember;
use App\Models\MachineFailoverAttempt;
use App\Models\MachineProvisionTask;
use App\Models\MachineFailoverReviewAction as Action;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class MachineFailoverHistory
{
    public function days(): int
    {
        return max(1, min(30, (int) config('machine_failover.history_days', 7)));
    }

    // Managed closeout writes this receipt only after both absence reads and release
    // of the writer slot. A cancelled run or a delete request alone is not closure.
    private function cleaned()
    {
        return DB::table(Grant::TABLE . ' as g')
            ->join('v2_machine_failover_execution_member as s', 's.execution_id', '=', 'g.execution_id')
            ->join('v2_machine_failover_attempt as a1', 'a1.id', '=', 's.attempt_id')
            ->whereColumn('a1.execution_member_id', 's.id')->where('a1.status', 'cleaned')
            ->where('s.phase', 'cancelled')->whereIn('s.reason', ['candidate_ipv4_unreachable', 'cancelled_by_admin'])
            ->whereNull('g.writer_slot')->whereNotNull('g.released_at')
            ->where('g.closure_receipt->result', 'candidate_cleaned');
    }

    public function cleanedAttempts(array $ids): array
    {
        if (!$ids || !Schema::hasColumn(Grant::TABLE, 'closure_receipt')) return [];
        return $this->cleaned()->whereIn('a1.id', $ids)->pluck('g.released_at', 'a1.id')->all();
    }

    public function timeline(MachineFailoverExecutionMember $step, ?MachineFailoverAttempt $attempt, ?int $released,
        ?string $name, ?MachineProvisionTask $task): array
    {
        $intent = $step->payload['planned_retry'] ?? null;
        $proof = $released && $intent ? ($attempt?->payload['candidate_retry'] ?? $task?->payload['auto_candidate_cleanup'] ?? []) : [];
        return ['member_id' => $step->member_id, 'name' => $name,
            'phase' => $step->phase, 'external_id' => $task?->external_id, 'parent' => $intent['parent'] ?? null,
            'cleaned_at' => $released, 'cooldown_until' => $proof['retry_at'] ?? null];
    }

    // Expire the display history, not the execution journal: the latest step per
    // member fences old retry intents, and the IDs back ownership and idempotency.
    private function expired(int $before)
    {
        return Execution::query()->select('id')->whereIn('status', ['completed', 'cancelled', 'stopped', 'needs_review'])
            ->where('updated_at', '<', $before)->whereNotExists($this->openMembers())
            ->whereExists(fn ($q) => $q->from('v2_machine_failover_runtime as r')->selectRaw('1')
                ->whereColumn('r.execution_id', 'v2_machine_failover_execution.id')->whereIn('r.state', ['finished', 'stopped'])
                ->whereNull('r.lease_until')->whereNull('r.ticket_hash')->where('r.updated_at', '<', $before))
            ->whereNotExists(fn ($q) => $q->from(Grant::TABLE . ' as g')->selectRaw('1')
                ->whereColumn('g.execution_id', 'v2_machine_failover_execution.id')
                ->where(fn ($g) => $g->whereNotNull('writer_slot')->orWhereNull('released_at')
                    ->orWhereNull('closure_receipt')->orWhere('released_at', '>=', $before)))
            ->whereNotExists(fn ($q) => $q->from('v2_machine_failover_execution_member as s')->selectRaw('1')
                ->whereColumn('s.execution_id', 'v2_machine_failover_execution.id')
                ->where(fn ($s) => $s->where('s.updated_at', '>=', $before)
                    ->orWhereExists(fn ($a) => $a->from('v2_machine_failover_review_action as c')->selectRaw('1')
                        ->whereColumn('c.member_id', 's.id')->where('c.created_at', '>=', $before))
                    ->orWhere(fn ($tail) => $tail->where('s.reason', 'candidate_ipv4_unreachable')
                        ->whereNotExists(fn ($later) => $later->from('v2_machine_failover_execution_member as n')->selectRaw('1')
                            ->whereColumn('n.member_id', 's.member_id')->whereColumn('n.id', '>', 's.id')))))
            ->toBase();
    }

    public function visible(int $service)
    {
        $runs = Execution::query()->where('service_id', $service);
        if ($this->canExpire()) $runs->whereNotIn('id', $this->expired(now()->timestamp - $this->days() * 86400)->where('service_id', $service));
        return $runs;
    }

    private function canExpire(): bool
    {
        return Schema::hasColumn(Grant::TABLE, 'closure_receipt') && Schema::hasTable('v2_machine_failover_runtime')
            && app(MachineFailoverReview::class)->available();
    }

    public function prune(): int
    {
        if (!$this->canExpire() || !Schema::hasTable('v2_machine_failover_runtime_event')) return 0;
        $before = now()->timestamp - $this->days() * 86400;
        // Keep stop requests, errors, recovery and final audit events even after expiry.
        $events = DB::table('v2_machine_failover_runtime_event')->whereIn('execution_id', $this->expired($before))
            ->where('created_at', '<', $before)->whereIn('kind', ['queued', 'claimed', 'yielded'])
            ->whereNull('request_key')->whereNull('admin_id')->whereNull('intent_hash');
        $ids = (clone $events)->orderBy('id')->limit(2000)->pluck('id');
        return $ids->isEmpty() ? 0 : $events->whereIn('id', $ids)->delete();
    }

    public function page(int $service, int $revision, int $admin, string $filter = 'open', ?string $cursor = null): array
    {
        app(MachineFailoverServiceRegistry::class)->actor($admin);
        if (!app(MachineFailoverReview::class)->available()) throw new CloudException('review_migration_required');
        if (!in_array($filter, ['open', 'all', 'closed'], true)) throw new CloudException('invalid_history_filter');
        $row = \App\Models\MachineFailoverService::query()->findOrFail($service);
        if ($row->revision !== $revision) throw new CloudException('config_changed');
        $version = (int) Action::query()->max('id');
        $open = $this->openMembers();
        $base = $this->visible($service)->select('v2_machine_failover_execution.*')
            ->selectRaw("CASE WHEN status IN ('running', 'stopping') THEN 0 WHEN EXISTS (" . $open->toSql() . ') THEN 1 ELSE 2 END AS review_rank', $open->getBindings());
        if ($filter === 'open') $base->whereExists($this->openMembers());
        if ($filter === 'closed') $base->whereNotIn('status', ['running', 'stopping'])->whereNotExists($this->openMembers());
        $query = DB::query()->fromSub($base->toBase(), 'history'); $total = (clone $query)->count();
        if ($cursor !== null) {
            try { $token = json_decode(app('encrypter')->decryptString($cursor), true, 8, JSON_THROW_ON_ERROR); }
            catch (\Throwable) { throw new CloudException('history_cursor_invalid'); }
            if (($token['scope'] ?? null) !== [$service, $revision, $filter, 2] || ($token['version'] ?? null) !== $version
                || ($token['until'] ?? 0) <= time() || !is_array($token['after'] ?? null) || count($token['after']) !== 3) throw new CloudException('history_changed');
            [$rank, $at, $id] = $token['after'];
            if (!is_int($rank) || !in_array($rank, [0, 1, 2], true) || !is_int($at) || !is_string($id)) throw new CloudException('history_cursor_invalid');
            $query->where(fn ($q) => $q->where('review_rank', '>', $rank)->orWhere(fn ($q) => $q->where('review_rank', $rank)
                ->where(fn ($q) => $q->where('created_at', '<', $at)->orWhere(fn ($q) => $q->where('created_at', $at)->where('id', '<', $id)))));
        }
        $rows = $query->orderBy('review_rank')->orderByDesc('created_at')->orderByDesc('id')->limit(21)->get();
        $next = null;
        if ($rows->count() > 20) {
            $last = $rows[19];
            $next = app('encrypter')->encryptString(json_encode(['scope' => [$service, $revision, $filter, 2], 'version' => $version,
                'until' => time() + 900, 'after' => [(int) $last->review_rank, (int) $last->created_at, $last->id]], JSON_THROW_ON_ERROR));
        }
        $items = app(MachineFailoverBudget::class)->runSummaries($rows->take(20)->map(fn ($r) => (new Execution)->newFromBuilder($r)), true, true);
        if ((int) Action::query()->max('id') !== $version) throw new CloudException('history_changed');
        return ['service_id' => $service, 'service_revision' => $revision, 'filter' => $filter, 'items' => $items, 'total' => $total,
            'history_days' => $this->days(), 'next_cursor' => $next, 'cloud_writes' => 0, 'execution_enabled' => false, 'automatic_rotation' => false, 'dns_cutover' => false];
    }
    // Keep the list and the review drawer on the same closure receipts. The
    // newest run alone cannot tell us whether an older member still needs help.
    public function servicesWithOpenReviews(array $services): array
    {
        if (!$services || !app(MachineFailoverReview::class)->available()) return [];
        return Execution::query()->whereIn('service_id', $services)
            ->whereNotIn('status', ['running', 'stopping'])->whereExists($this->openMembers())
            ->distinct()->pluck('service_id')->flip()->all();
    }

    private function openMembers()
    {
        return DB::table('v2_machine_failover_execution_member AS em')->selectRaw('1')
            ->whereColumn('em.execution_id', 'v2_machine_failover_execution.id')->whereIn('em.phase', ['needs_review', 'retained', 'cancelled'])
            ->where(function ($q) {
                $q->whereExists(function ($a) {
                    $a->selectRaw('1')->from('v2_machine_failover_attempt AS a')->whereColumn('a.execution_member_id', 'em.id')
                        ->whereNotExists(fn ($c) => $c->selectRaw('1')->from('v2_machine_failover_review_action AS c')->whereColumn('c.attempt_id', 'a.id')->where('c.operation', 'close'));
                    if (Schema::hasColumn(Grant::TABLE, 'closure_receipt')) $a->whereNotExists($this->cleaned()->selectRaw('1')->whereColumn('a1.id', 'a.id'));
                })->orWhere(function ($q) {
                    $q->whereIn('em.phase', ['needs_review', 'retained'])
                        ->whereNotExists(fn ($a) => $a->selectRaw('1')->from('v2_machine_failover_attempt AS a')->whereColumn('a.execution_member_id', 'em.id'))
                        ->whereNotExists(fn ($c) => $c->selectRaw('1')->from('v2_machine_failover_review_action AS c')->whereColumn('c.member_id', 'em.id')->whereNull('c.attempt_id')->where('c.operation', 'close'));
                });
            });
    }
    public function archives(array $attemptIds, ?bool $ready = null): array
    {
        if (!($ready ?? app(MachineFailoverReview::class)->available()) || !$attemptIds) return [];
        $rows = [];
        foreach (array_chunk($attemptIds, 300) as $ids) {
            $latest = Action::query()->selectRaw('MAX(id)')->whereIn('attempt_id', $ids)->whereIn('operation', ['archive', 'restore'])->groupBy('attempt_id');
            foreach (Action::query()->whereIn('id', $latest)->get() as $row) if ($row->operation === 'archive') $rows[$row->attempt_id] = $row;
        }
        return $rows;
    }
}
