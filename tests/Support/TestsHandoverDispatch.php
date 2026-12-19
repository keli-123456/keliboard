<?php

namespace Tests\Support;

use App\Jobs\MachineFailoverOperatorRunJob;
use App\Jobs\MachineFailoverOperatorStartJob;
use App\Jobs\MachineFailoverRunJob;
use App\Jobs\MachineFailoverServiceAutoCheckJob;
use App\Services\ServerMachine\Cloud\MachineFailoverSourceCollector;
use App\Models\MachineDnsCredential;
use App\Models\MachineFailoverAttempt as Attempt;
use App\Models\MachineFailoverDnsRun as DnsRun;
use App\Models\MachineFailoverExecution as Execution;
use App\Models\MachineFailoverExecutionMember as Member;
use App\Models\MachineFailoverPlan as Plan;
use App\Models\MachineFailoverHandoverGrant as Grant;
use App\Models\MachineFailoverManagedRecord as ManagedRecord;
use App\Models\MachineFailoverRuntime as Runtime;
use App\Models\MachineOwnedInstance;
use App\Models\MachineProvisionTask as Task;
use App\Services\ServerMachine\Cloud\MachineFailoverExecutionGate;
use App\Services\ServerMachine\Cloud\MachineFailoverDeletedPair;
use App\Services\ServerMachine\Cloud\LinodeClient;
use App\Services\ServerMachine\Cloud\CloudRequestFailure;
use App\Services\ServerMachine\Cloud\MachineFailoverHandover;
use App\Services\ServerMachine\Cloud\MachineFailoverHandoverEvidence;
use App\Services\ServerMachine\Cloud\MachineFailoverHandoverRecovery;
use App\Services\ServerMachine\Cloud\MachineFailoverNativeBridge;
use App\Services\ServerMachine\Cloud\MachineFailoverObserver;
use App\Services\ServerMachine\Cloud\MachineFailoverOperator;
use App\Services\ServerMachine\Cloud\MachineFailoverOperatorControl;
use App\Services\ServerMachine\Cloud\MachineFailoverOperatorPermit;
use App\Services\ServerMachine\Cloud\MachineFailoverPlannedReplacement;
use App\Services\ServerMachine\Cloud\MachineFailoverQueue;
use App\Services\ServerMachine\Cloud\MachineFailoverWorkerHeartbeat;
use App\Services\ServerMachine\Cloud\MachineFailoverReportConflict;
use App\Services\ServerMachine\Cloud\MachineFailoverAcceptedReports;
use App\Services\ServerMachine\Cloud\MachineFailoverAgentRelease;
use App\Services\ServerMachine\Cloud\MachineFailoverReportPair;
use App\Services\ServerMachine\Cloud\MachineFailoverServiceRegistry;
use App\Services\ServerMachine\Cloud\MachineFailoverServiceAuto;
use App\Services\ServerMachine\Cloud\MachineFailoverStoppedCandidateCleanup;
use App\Services\ServerMachine\Cloud\MachineProvisionService;
use App\Services\ServerMachine\Cloud\ProvisionBootstrap;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

trait TestsHandoverDispatch
{
    use TestsWorkerHeartbeat;
    private function assertRetryHistory(Execution $first, Execution $tail, int $service, int $revision, int $admin): void
    {
        foreach (['finance' => '190000', 'review' => '200000'] as $name => $time) {
            $table = $name === 'finance' ? 'budget_release' : 'review_action';
            if (!\Illuminate\Support\Facades\Schema::hasTable('v2_machine_failover_' . $table))
                (require base_path("database/migrations/2026_11_07_{$time}_create_machine_failover_{$name}.php"))->up();
        }
        app(\App\Services\ServerMachine\Cloud\MachineFailoverBudget::class)->shouldReceive('runSummaries')->passthru();
        $history = app(\App\Services\ServerMachine\Cloud\MachineFailoverHistory::class);
        $page = fn ($filter) => $history->page($service, $revision, $admin, $filter);
        self::assertSame(0, $page('open')['total']);
        $rounds = collect($page('closed')['items'])->keyBy('id');
        self::assertCount(2, $rounds);
        self::assertSame($first->id, $rounds[$tail->id]['timeline']['parent']);
        self::assertNotEmpty($rounds[$tail->id]['timeline']['cleaned_at']);
        self::assertSame($this->retryClock->at, $rounds[$tail->id]['timeline']['cooldown_until']);
        self::assertSame(0, $rounds[$first->id]['needs_review']);
        self::assertStringNotContainsString('binding_digest', json_encode($rounds));
        self::assertSame(0, $history->prune());
        $events = fn ($run) => DB::table('v2_machine_failover_runtime_event')->where('execution_id', $run->id);
        $kept = $events($tail)->count();
        \Illuminate\Support\Carbon::setTestNow(now()->addDays(8));
        try {
            $grant = Grant::where('execution_id', $first->id)->sole();
            $receipt = $grant->closure_receipt;
            $grant->fill(['closure_receipt' => null])->save();
            self::assertSame(1, $page('open')['total']);
            self::assertSame(0, $history->prune());
            $grant->fill(['closure_receipt' => $receipt])->save();
            self::assertGreaterThan(0, $history->prune());
            self::assertSame(0, $history->prune());
            self::assertSame([$tail->id], array_column($page('all')['items'], 'id'));
            self::assertSame($kept, $events($tail)->count());
            self::assertTrue($events($first)->where('kind', 'finished')->exists());
            self::assertSame(2, Execution::count());
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    private function handoverSchema(): void
    {
        (require base_path('database/migrations/2026_11_18_000000_create_machine_failover_handover_grants.php'))->up();
        (require base_path('database/migrations/2026_11_18_010000_add_machine_failover_handover_receipts.php'))->up();
    }

    private function issueHandover(int $service, int $revision, bool $createSchema = true, bool $operator = false): string
    {
        if ($createSchema) $this->handoverSchema();
        HandoverEvidenceFixture::trust();
        $registry = app(MachineFailoverServiceRegistry::class);
        $scope = ['service_id' => $service, 'service_revision' => $revision,
            'context_hash' => $registry->fingerprint($registry->snapshot($service, $revision)),
            'release' => $this->release->only(['id', 'component', 'platform', 'version', 'sha256', 'binary_sha256']),
            'evidence_sha256' => hash('sha256', 'fixture stopped old writer'), 'expires_at' => time() + 600];
        $mode = $operator ? MachineFailoverOperatorPermit::MODE : null;
        $authority = $operator ? MachineFailoverHandoverEvidence::hash(HandoverEvidenceFixture::publicKeys()) : null;
        $bound = $operator ? ['launch_mode' => $mode, 'authority_sha256' => $authority] : [];
        return app(MachineFailoverHandover::class)->issue($scope, $this->admin->id,
            HandoverEvidenceFixture::stop($scope + $bound, $this->admin->id), $mode, $authority);
    }

    private function handoverStart(string $dns = 'single'): array
    {
        $this->nodeReadiness = true;
        $this->runtimeSchema();
        config(['machine_failover.runner_enabled' => true]);
        return $dns === 'single' ? $this->start(handover: true) : $this->startSets(dnsProvider: $dns, handover: true);
    }

    private function revokeHandover(): void
    {
        app(MachineFailoverHandover::class)->revoke(Grant::query()->firstOrFail()->id, $this->admin->id);
    }

    private function operatorService(bool $issue = true, int $attempts = 1): array
    {
        $this->nodeReadiness = true; $this->runtimeSchema(); $this->enable();
        $service = app(MachineFailoverServiceRegistry::class)->save(['name' => 'Operator fixture', 'max_parallel' => 1,
            'attempt_limit' => $attempts, 'members' => array_map(fn ($f) => ['policy_id' => $f['policy']->id,
                'policy_revision' => $f['policy']->revision, 'name' => $f['machine']->name,
                'priority' => $f['machine']->id, 'enabled' => true], $this->fixtures)], $this->admin->id);
        $this->handoverSchema();
        if ($issue) $this->operatorIssue($service);
        $this->enableOperatorWorker();
        return $service;
    }

    private function enableOperatorWorker(): void
    {
        config(['machine_failover.operator_enabled' => true, 'machine_failover.allow_replacement' => false,
            'machine_failover.allow_rotation' => false, 'machine_provision.allow_live' => false,
            'machine_acceptance.allow_readiness' => false, 'machine_acceptance.allow_verification' => false, 'machine_acceptance.allow_dns' => false,
            'queue.connections.' . MachineFailoverQueue::CONNECTION => ['driver' => 'redis', 'retry_after' => MachineFailoverQueue::RETRY_AFTER]]);
        $this->operatorConsumer(true);
        app()->instance(MachineFailoverExecutionGate::class, new MachineFailoverExecutionGate());
    }

    private function operatorIssue(array $service): array
    {
        $policy = $this->operatorPolicy($service);
        $input = $this->operatorScopeInput();
        $scope = $this->operatorControl($policy, 'scope', $input)['scope'];
        $input['proof'] = HandoverEvidenceFixture::stop($scope, $policy['admin_id']);
        return $this->operatorControl($policy, 'issue', $input);
    }

    private function operatorPolicy(array $service): array
    {
        $keys = HandoverEvidenceFixture::publicKeys();
        $member = app(MachineFailoverServiceRegistry::class)->snapshot($service['id'], $service['revision'])['members'][0];
        return ['service_id' => $service['id'], 'service_revision' => $service['revision'], 'member_id' => $member['id'],
            'machine_id' => $member['machine_id'], 'release_id' => $this->release->id, 'admin_id' => $this->admin->id,
            'old_writer' => 'tanzhen', 'stop_issuer' => array_key_first($keys[MachineFailoverHandoverEvidence::STOP]),
            'stop_public_key' => reset($keys[MachineFailoverHandoverEvidence::STOP]),
            'closure_issuer' => array_key_first($keys[MachineFailoverHandoverEvidence::CLOSE]),
            'closure_public_key' => reset($keys[MachineFailoverHandoverEvidence::CLOSE])];
    }

    private function operatorScopeInput(): array
    {
        return ['expires_at' => time() + 600, 'evidence_sha256' => hash('sha256', 'isolated operator control')];
    }

    private function operatorControl(array $policy, string $action, array $input): array
    {
        return app(MachineFailoverOperatorControl::class)->execute($policy, $action, $input);
    }

    public function test_operator_control_rejects_out_of_scope_and_unsigned_or_unfenced_requests(): void
    {
        $policy = $this->operatorPolicy($this->operatorService(false));
        config(['machine_failover.operator_enabled' => false]);
        $command = app(\App\Console\Commands\WorkMachineFailoverOperator::class);
        $command->setLaravel(app());
        $this->code('orchestration_disabled', fn () => (new \Symfony\Component\Console\Tester\CommandTester($command))->execute([]));
        $input = $this->operatorScopeInput();
        $scope = $this->operatorControl($policy, 'scope', $input)['scope'];
        $this->code('operator_scope_changed', fn () => $this->operatorControl(['machine_id' => 17] + $policy, 'scope', $input));
        $this->code('operator_scope_changed', fn () => $this->operatorControl(['member_id' => $policy['member_id'] + 1] + $policy, 'scope', $input));
        $this->code('handover_authorities_not_independent', fn () => $this->operatorControl(['closure_public_key' => $policy['stop_public_key']] + $policy, 'scope', $input));
        $this->code('handover_window_invalid', fn () => $this->operatorControl($policy, 'scope', ['expires_at' => time() + 1801] + $input));
        $this->code('handover_evidence_scope_changed', fn () => $this->operatorControl($policy, 'issue',
            $input + ['proof' => HandoverEvidenceFixture::stop(array_diff_key($scope, ['launch_mode' => true]), $policy['admin_id'])]));
        $this->code('handover_stop_unconfirmed', fn () => $this->operatorControl($policy, 'issue',
            $input + ['proof' => HandoverEvidenceFixture::stop($scope, $policy['admin_id'], ['in_flight' => 1])]));
        $this->code('handover_evidence_expired', fn () => $this->operatorControl($policy, 'issue',
            $input + ['proof' => HandoverEvidenceFixture::stop($scope, $policy['admin_id'], ['valid_until' => time() - 1])]));
        self::assertSame(0, Grant::query()->count());
        self::assertFalse(app()->bound(MachineFailoverHandoverEvidence::class));
        $issued = $this->operatorControl($policy, 'issue', $input + ['proof' => HandoverEvidenceFixture::stop($scope, $policy['admin_id'])]);
        self::assertSame($issued['grant_id'], $this->operatorControl($policy, 'status', [])['grant_id']);
        self::assertTrue(MachineFailoverOperatorPermit::issuedForOperator(Grant::query()->sole()));
        $this->code('handover_not_authorized', fn () => $this->operatorControl(['service_id' => $policy['service_id'] + 1] + $policy, 'revoke', $issued));
        $this->code('handover_release_blocked', fn () => $this->operatorControl($policy, 'release-unused', $issued));
        self::assertTrue($this->operatorControl(['stop_public_key' => '', 'closure_public_key' => ''] + $policy, 'revoke', $issued)['revoked']);
        self::assertSame(['released' => true], $this->operatorControl($policy, 'release-unused', $issued));
        self::assertNull($this->operatorControl($policy, 'status', [])['grant_id']);
        self::assertNull(Grant::query()->sole()->writer_slot);
        Bus::assertNotDispatched(MachineFailoverOperatorRunJob::class);
        Bus::assertNotDispatched(MachineFailoverRunJob::class);
    }

    public function test_operator_control_stop_after_lost_create_ack_keeps_original_readback_when_closed(): void
    {
        $service = $this->operatorService();
        $policy = $this->operatorPolicy($service);
        $grant = ['grant_id' => Grant::query()->sole()->id];
        $operator = app(MachineFailoverOperator::class);
        $view = $operator->preview($service['id'], $service['revision'], $policy['admin_id']);
        $accepted = $operator->start($service['id'], $view['confirmation'], $policy['admin_id']);
        $this->mode = 'unknown_success';
        $this->duringPost = fn () => $this->operatorControl($policy, 'revoke', $grant);
        $job = Bus::dispatched(MachineFailoverOperatorRunJob::class)->sole();
        $job->handle($this->runner());
        config(['machine_failover.operator_enabled' => false]);
        $this->operatorControl($policy, 'revoke', $grant);
        $job->handle($this->runner());
        self::assertSame($accepted['execution_id'], $operator->receipt($service['id'], $view['request_id'], $policy['admin_id'])['execution_id']);
        self::assertSame('stopped', Execution::query()->sole()->status);
        $attempt = Attempt::query()->sole(); $task = $this->task()->getRawOriginal();
        $scope = $this->operatorControl($policy, 'closure-scope', $grant)['scope'];
        self::assertSame(['cloud_create'], array_column($scope['operations'], 'kind'));
        $this->code('handover_closure_incomplete', fn () => $this->operatorControl($policy, 'close',
            $grant + ['proof' => HandoverEvidenceFixture::close($scope, ['outcomes' => []])]));
        $this->code('handover_authority_changed', fn () => $this->operatorControl(['closure_issuer' => 'different-reviewer'] + $policy, 'close',
            $grant + ['proof' => HandoverEvidenceFixture::close($scope)]));
        $this->code('orchestration_disabled', fn () => app(MachineFailoverHandoverRecovery::class)->cloud($accepted['execution_id'], $attempt->id, $policy['admin_id']));
        $observed = $this->operatorControl($policy, 'read-cloud', $grant + ['attempt_id' => $attempt->id]);
        self::assertSame('matched_original', $observed['result']);
        $outcomes = HandoverEvidenceFixture::close($scope)['body']['outcomes'];
        $outcomes[0]['evidence_sha256'] = $observed['observation_sha256'];
        self::assertSame(['released' => true], $this->operatorControl($policy, 'close',
            $grant + ['proof' => HandoverEvidenceFixture::close($scope, ['outcomes' => $outcomes])]));
        self::assertSame($task, $this->task()->getRawOriginal());
        self::assertNull(Grant::query()->sole()->writer_slot);
        self::assertNull(MachineFailoverOperatorPermit::current());
        self::assertFalse(app()->bound(MachineFailoverHandoverEvidence::class));
        self::assertCount(1, $this->posts);
        self::assertSame(0, $this->dnsWrites);
        self::assertSame(0, $this->candidateDeletes);
        Bus::assertDispatchedTimes(MachineFailoverOperatorRunJob::class, 1);
        Bus::assertNotDispatched(MachineFailoverRunJob::class);
        Bus::assertNotDispatched(\App\Jobs\MachineProvisionJob::class);
    }

    public function test_operator_control_reads_one_original_aliyun_a_after_stop_without_rewriting_it(): void
    {
        $this->nodeReadiness = true;
        $this->runtimeSchema();
        $this->handoverSchema();
        $service = $this->startSets(types: ['A'], dnsProvider: 'aliyun', operator: true);
        $policy = $this->operatorPolicy($service);
        $issued = $this->operatorIssue($service);
        $this->enableOperatorWorker();
        $gate = new class extends MachineFailoverExecutionGate {
            public string $denied = '';
            public function assertAllowed(string $operation): void
            {
                try { parent::assertAllowed($operation); }
                catch (\App\Services\ServerMachine\Cloud\CloudException $error) { $this->denied = $operation; throw $error; }
            }
        };
        app()->instance(MachineFailoverExecutionGate::class, $gate);
        $operator = app(MachineFailoverOperator::class);
        $view = $operator->preview($service['id'], $service['revision'], $policy['admin_id']);
        self::assertNull($view['blocker']);
        $run = ['id' => $operator->start($service['id'], $view['confirmation'], $policy['admin_id'])['execution_id']];
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->sole()->handle($this->runner());
        $this->runtimeReady($run);
        $ready = $this->operatorTick($run);
        self::assertSame('awaiting_dns', $ready['members'][0]['phase'], ($ready['members'][0]['reason'] ?? '') . ':' . $gate->denied);
        $this->duringDnsWrite = function () use ($policy, $issued) {
            $this->operatorControl($policy, 'revoke', $issued);
            throw new \Illuminate\Http\Client\ConnectionException('synthetic lost Aliyun acknowledgement');
        };
        $after = $this->operatorTick($run);
        config(['machine_failover.operator_enabled' => false]);
        $this->operatorControl($policy, 'revoke', $issued);
        self::assertSame(1, $this->dnsWrites, $after['members'][0]['reason'] ?? '');
        self::assertContains(Execution::query()->sole()->status, ['stopped', 'needs_review']);
        $dns = DnsRun::query()->sole();
        $before = $dns->getRawOriginal(); $records = $this->records;
        $query = $issued + ['attempt_id' => Attempt::query()->sole()->id, 'dns_run_id' => $dns->id];
        $readback = $this->operatorControl($policy, 'read-dns-set', $query);
        self::assertSame('matched_original', $readback['result']);
        $scope = $this->operatorControl($policy, 'closure-scope', $issued)['scope'];
        self::assertSame(['cloud_create', 'dns_record'], array_values(array_unique(array_column($scope['operations'], 'kind'))));
        self::assertSame(['released' => true], $this->operatorControl($policy, 'close', $issued + ['proof' => HandoverEvidenceFixture::close($scope)]));
        self::assertSame($before, $dns->fresh()->getRawOriginal());
        self::assertSame($records, $this->records);
        self::assertNull(MachineOwnedInstance::query()->where('task_id', $this->task()->id)->sole()->active_policy_id);
        self::assertSame(1, $this->dnsWrites);
        self::assertCount(1, $this->posts);
        self::assertSame(0, $this->candidateDeletes);
        Bus::assertNotDispatched(MachineFailoverRunJob::class);
        Bus::assertNotDispatched(\App\Jobs\MachineProvisionJob::class);
    }

    private function operatorConsumer(bool $running): void
    {
        if ($running) Cache::put(MachineFailoverQueue::OPERATOR_HEARTBEAT, str_repeat('a', 32), MachineFailoverQueue::OPERATOR_HEARTBEAT_SECONDS);
        else Cache::forget(MachineFailoverQueue::OPERATOR_HEARTBEAT);
    }

    protected function operatorTick(array $run): array
    {
        Runtime::query()->whereKey($run['id'])->update(['next_check_at' => 0]);
        $this->task()->fill(['next_check_at' => 0])->save();
        $this->runner()->advanceOperator();
        $job = Bus::dispatched(MachineFailoverOperatorRunJob::class)->last(fn ($job) => $job->execution === $run['id']);
        $job->handle($this->runner());
        return app(MachineFailoverNativeBridge::class)->report($run['id'], $this->admin->id);
    }

    public function test_operator_provision_without_its_runtime_never_falls_back_to_the_old_queue(): void
    {
        $service = $this->operatorService(); $this->operatorConsumer(true);
        $operator = app(MachineFailoverOperator::class);
        $preview = $operator->preview($service['id'], $service['revision'], $this->admin->id);
        $accepted = $operator->start($service['id'], $preview['confirmation'], $this->admin->id);
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->last()->handle($this->runner());
        $task = $this->task();
        Runtime::query()->whereKey($accepted['execution_id'])->delete();
        config(['machine_failover.operator_enabled' => false]);
        self::assertFalse(config('machine_failover.runner_enabled'));
        self::assertTrue($this->runner()->wakeTask($task));
        self::assertFalse($this->runner()->workerOwns($task));
        self::assertSame('runtime_migration_required', DB::table('v2_machine_provision_step')
            ->where('task_id', $task->id)->where('state', 'routing_blocked')->sole()->reason);
        Bus::assertNotDispatched(\App\Jobs\MachineProvisionJob::class);
        self::assertCount(1, $this->posts);
        self::assertSame(0, $this->dnsWrites);
    }

    private function operatorRetryStarted(bool $recordSet): array
    {
        $this->bindTestSettings(['app_url' => 'https://panel.example.test', 'server_entry_probe_enable' => true,
            'server_entry_probe_interval' => 5, 'server_entry_probe_targets' => ['1.1.1.1', '9.9.9.9', '8.8.8.8', '208.67.222.222']]);
        $a = $this->fixtures[0];
        $this->fixtures[] = $b = $this->fixture(2);
        $at = time();
        $this->sourceReport($b, true, $at - 1);
        $this->sourceReport($a, true, $at - 14);
        $this->sourceReport($a, false, $at - 9);
        $launch = function (int $service, int $revision) use ($a, $at) {
            $operator = app(MachineFailoverOperator::class);
            $preview = fn () => $operator->preview($service, $revision, $this->admin->id);
            self::assertSame('operator_no_eligible_members', $preview()['blocker']);
            self::assertCount(0, $this->posts);
            $this->sourceReport($a, false, $at - 4);
            $confirmation = $preview();
            self::assertNull($confirmation['blocker'], json_encode($confirmation));
            return $operator->start($service, $confirmation['confirmation'], $this->admin->id);
        };
        if ($recordSet) {
            $this->nodeReadiness = true;
            $this->runtimeSchema();
            $accepted = $this->startSets(['A'], 'aliyun', legacyDns: false, operatorRetry: function ($service, $sets) use ($launch) {
                $revision = $sets['service_revision'];
                $this->issueHandover($service['id'], $revision, operator: true);
                $this->enableOperatorWorker();
                return $launch($service['id'], $revision);
            });
        } else {
            $service = $this->operatorService(issue: false, attempts: 2);
            $this->issueHandover($service['id'], $service['revision'], createSchema: false, operator: true);
            $accepted = $launch($service['id'], $service['revision']);
        }
        $run = ['id' => $accepted['execution_id']];
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->last()->handle($this->runner());
        $task = $this->task();
        self::assertSame('waiting_initialization', $task->status);
        self::assertTrue(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'succeeded'));
        $task->refresh();
        $task->fill(['dispatched_at' => $at - 75])->save();
        $this->retryClock = new class extends \App\Services\ServerMachine\Cloud\MachineCandidateRetry {
            public int $at;
            protected function clock(): int { return $this->at; }
        };
        $this->retryClock->at = $at - 63;
        app()->instance(\App\Services\ServerMachine\Cloud\MachineCandidateRetry::class, $this->retryClock);
        foreach ([-65,-64] as $i) $this->report($a,$task,$task->public_ips[0],false,$at+$i);
        $run = $this->operatorTick($run);
        self::assertSame('waiting_reports',$run['members'][0]['phase']);
        self::assertSame(0,$this->candidateDeletes);
        $this->report($a, $task, $task->public_ips[0], false, $at - 63);
        $run = $this->operatorTick($run);
        self::assertSame('checking_ipv4', $run['members'][0]['phase'], json_encode($run));
        self::assertSame(1, $run['members'][0]['attempts'][0]['candidate_retry']['failures']);
        $run = $this->operatorTick($run);
        self::assertSame(1, $run['members'][0]['attempts'][0]['candidate_retry']['failures']);
        self::assertSame(0, $this->candidateDeletes);
        $this->retryClock->at = $at - 33;
        $this->report($a, $task, $task->public_ips[0], false, $at - 33);
        $run = $this->operatorTick($run);
        self::assertSame(0, $this->candidateDeletes);
        $this->retryClock->at = $at;
        $this->report($a, $task, $task->public_ips[0], false, $at - 3);
        $run = $this->operatorTick($run);
        self::assertSame('confirming_candidate_cleanup', $run['members'][0]['phase'], json_encode($run));
        self::assertSame(1, $this->candidateDeletes);
        self::assertSame(0, $this->dnsWrites);
        self::assertCount(1, $this->posts);
        return $run;
    }

    public static function operatorRetryDnsModes(): array { return ['owned A' => [false], 'Aliyun A set' => [true]]; }

    #[DataProvider('operatorRetryDnsModes')]
    public function test_operator_mainflow_cleans_unreachable_candidate_then_updates_only_the_selected_member_dns(bool $recordSet): void
    {
        $run = $this->operatorRetryStarted($recordSet);
        $first = $this->task();
        $original = $this->records;
        self::assertArrayNotHasKey((int) $first->external_id, $this->remote);
        $run = $this->operatorTick($run);
        self::assertCount(1, $run['members'][0]['attempts'][0]['candidate_retry']['absent_at']);
        $run = $this->operatorTick($run);
        self::assertCount(1, $run['members'][0]['attempts'][0]['candidate_retry']['absent_at']);
        $this->retryClock->at += 10;
        $run = $this->operatorTick($run);
        self::assertSame('candidate_retry_cooldown', $run['members'][0]['phase'], json_encode($run));
        self::assertCount(2, $run['members'][0]['attempts'][0]['candidate_retry']['absent_at']);
        $run = $this->operatorTick($run);
        self::assertCount(1, $this->posts);
        self::assertSame($original, $this->records);
        $this->finishCandidateCooldown();
        $run = $this->operatorTick($run);
        $second = $this->task();
        self::assertSame('waiting_initialization', $run['members'][0]['phase'], json_encode($run));
        self::assertNotSame($first->external_id, $second->external_id);
        self::assertSame($first->account_id, $second->account_id);
        self::assertCount(2, $this->posts);
        self::assertSame(0, $this->dnsWrites);
        $this->runtimeReady($run);
        $run = $this->operatorTick($run);
        self::assertSame('awaiting_dns', $run['members'][0]['phase'], json_encode($run));
        for ($i = 0; $i < 12 && $run['status'] === 'running'; $i++) $run = $this->operatorTick($run);
        self::assertSame('completed', $run['status'], json_encode($run));
        self::assertSame(1, $this->dnsWrites);
        self::assertSame(1, $this->candidateDeletes);
        $records = $original;
        $addressKey = $recordSet ? 'Value' : 'content';
        $matched = 0;
        foreach ($records as &$record) {
            if (($record[$addressKey] ?? null) !== $this->fixtures[0]['sourceIp']) continue;
            $record[$addressKey] = $second->public_ips[0];
            $matched++;
        }
        unset($record);
        self::assertSame(1, $matched);
        self::assertSame($records, $this->records);
        self::assertSame(2, Attempt::query()->count());
        self::assertFalse(config('machine_failover.allow_candidate_retry'));
        self::assertFalse(config('machine_failover.allow_rotation'));
        self::assertFalse(config('machine_provision.allow_live'));
        if ($recordSet) {
            $child = DnsRun::query()->sole();
            $engine = app(\App\Services\ServerMachine\Dns\MachineDnsRecordSetExecution::class);
            $this->code('orchestration_disabled', fn () => $engine->tick($child->id, $this->admin->id));
        }
        Bus::assertNotDispatched(MachineFailoverRunJob::class);
    }

    public function test_operator_mainflow_revoked_after_delete_cannot_create_or_publish_again(): void
    {
        $run = $this->operatorRetryStarted(false);
        $original = $this->records;
        $this->revokeHandover();
        $this->retryClock->at += 311;
        $this->runner()->advanceOperator();
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->last()->handle($this->runner());
        self::assertNotSame('running', Execution::query()->findOrFail($run['id'])->status);
        self::assertCount(1, $this->posts);
        self::assertSame(1, $this->candidateDeletes);
        self::assertSame($original, $this->records);
    }

    private function plannedOperator(bool $bound = false, ?int $healthyAt = null,string $dnsProvider='aliyun',int $attempts=1): array
    {
        $this->nodeReadiness = true;
        $this->runtimeSchema();
        $source = $this->fixtures[0];
        if (!$bound) DB::table('v2_server')->where('machine_id', $source['machine']->id)->delete();
        $service = $this->startSets(['A'], $dnsProvider, legacyDns: false, operator: true, operatorAttempts: $attempts);
        $this->sourceReport($source, true, $healthyAt);
        $this->enableOperatorWorker();
        config(['machine_failover.runner_enabled' => false]);
        return [$service, $source, app(MachineFailoverOperator::class), $service['members'][0]['id']];
    }

    private function managedRecord(array $service): array
    {
        (require base_path('database/migrations/2026_12_01_000000_create_machine_failover_managed_records.php'))->up();
        $key = array_key_first(array_filter($this->records, fn ($row) => isset($row['DomainName'])));
        $this->records[$key]['Remark'] = 'operator-maintained';
        $policy = $this->operatorPolicy($service);
        $input = $this->operatorScopeInput();
        $review = $this->operatorControl($policy, 'managed-scope', $input);
        self::assertSame($this->records[$key]['RecordId'], $review['record']['id']);
        $input += ['record_id' => $review['record']['id'], 'proof' => HandoverEvidenceFixture::stop(
            $review['scope'], $policy['admin_id'], ['baseline_sha256' => $review['scope']['baseline_sha256']])];
        $this->code('managed_dns_identity_changed', fn () =>
            $this->operatorControl($policy, 'managed-enroll', ['record_id' => '999999'] + $input));
        self::assertSame(0, ManagedRecord::query()->count());
        $res = $this->operatorControl($policy, 'managed-enroll', $input);
        self::assertTrue($res['managed']);
        self::assertSame($res, $this->operatorControl($policy, 'managed-enroll', $input));
        self::assertSame(1, ManagedRecord::query()->count());
        self::assertSame(0, Grant::query()->count());
        self::assertSame(0, $this->dnsWrites);
        self::assertCount(0, $this->posts);
        return [$key, $this->records[$key]];
    }

    private function enrollManualRecord(array $service, MachineFailoverOperator $operator, int $member,bool $cf=false): array
    {
        (require base_path('database/migrations/2026_12_01_000000_create_machine_failover_managed_records.php'))->up();
        $note = $cf ? 'comment' : 'Remark';
        $key = array_key_first(array_filter($this->records, fn ($row) => $cf ? ($row['name'] ?? '') === 'native-sets.example.test' : isset($row['DomainName'])));
        $this->records[$key][$note] = 'operator-maintained';
        $original = $this->records[$key];
        $admin = $this->admin->id;
        $id = $service['id'];
        $preview = fn () => $operator->preview($id, $service['revision'], $admin, $member);
        self::assertArrayNotHasKey('enrollment', $preview());
        $policy = ['admin_id' => $admin, 'member_id' => $member, 'service_revision' => $service['revision'],
            'release_id' => $this->release->id, 'hostname' => 'native-sets.example.test', 'record_id' => $original[$cf ? 'id' : 'RecordId']];
        config(['machine_failover.manual_record_enrollment_scopes' => [$id => ['record_id' => '999999'] + $policy]]);
        self::assertSame('managed_dns_identity_changed', $preview()['blocker']);
        config(['machine_failover.manual_record_enrollment_scopes' => [$id => $policy]]);
        $view = $preview();
        self::assertSame($policy['hostname'], $view['enrollment']['hostname'] ?? null, json_encode($view));
        self::assertNull($view['confirmation']);
        $token = $view['enrollment']['confirmation'];
        $this->code('operator_confirmation_invalid', fn () => $operator->enroll($id, $token, $admin + 1));
        $this->code('operator_confirmation_invalid', fn () => $operator->start($id, $token, $admin));
        $this->records[$key][$note] = 'inventory-changed';
        $this->code('managed_dns_scope_changed', fn () => $operator->enroll($id, $token, $admin));
        self::assertSame(0, ManagedRecord::query()->count());
        $this->records[$key] = $original;
        self::assertSame(['managed' => true], $operator->enroll($id, $token, $admin));
        self::assertSame(['managed' => true], $operator->enroll($id, $token, $admin));
        $binding = ManagedRecord::query()->sole();
        self::assertArrayHasKey('manual_attestation_sha256', $binding->payload['stop_receipt']);
        self::assertArrayNotHasKey('release', $binding->payload);
        self::assertArrayNotHasKey('fence_sha256', $binding->payload['stop_receipt']);
        self::assertSame(0, Grant::query()->count());
        self::assertSame(0, Execution::query()->count());
        Bus::assertNotDispatched(MachineFailoverOperatorRunJob::class);
        self::assertSame($original, $this->records[$key]);
        self::assertSame(0, $this->dnsWrites);
        self::assertCount(0, $this->posts);
        config(['machine_failover.manual_record_enrollment_scopes' => []]);
        self::assertSame('managed_dns_scope_changed', $preview()['blocker']);
        config(['machine_failover.manual_record_enrollment_scopes' => [$id => $policy]]);
        return [$key, $original];
    }

    public function test_record_set_enrollment_binds_existing_automation_once_without_allow_lists_or_replacement(): void
    {
        [$service, , $operator, $member] = $this->plannedOperator();
        $this->handoverSchema();
        foreach (['2026_12_01_000000_create_machine_failover_managed_records','2026_12_03_000001_create_machine_failover_service_auto',
            '2026_12_04_120000_create_failover_member_a_publications','2026_12_04_233000_track_inherited_member_a'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        $id = $service['id']; $rev = $service['revision']; $admin = $this->admin->id;
        $registry = app(MachineFailoverServiceRegistry::class);
        $snapshot = $registry->snapshot($id,$rev);
        $set = $snapshot['dns_sets'][0];
        $auto = DB::table(MachineFailoverServiceAuto::TABLE);
        $auto->insert(['service_id'=>$id,'service_revision'=>$rev,'generation'=>7,'admin_id'=>$admin,'enabled'=>true,
            'context_hash'=>$registry->fingerprint($snapshot),'changed_at'=>time(),'blocker'=>'automatic_dns_not_authorized']);
        $key = array_key_first(array_filter($this->records,fn ($row)=>isset($row['DomainName'])));
        $this->records[$key]['Remark'] = 'administrator';
        $original = $this->records;
        $preview = fn () => $operator->reviewEnrollment($id,$rev,$set['id'],$set['revision'],$admin);
        $review = $preview();
        self::assertSame($member,$review['member_id']);
        self::assertTrue($review['automatic']);
        self::assertSame($original[$key]['RecordId'],$review['record_id']);
        self::assertNull(\App\Services\ServerMachine\Cloud\MachineFailoverManagedDns::memberAllowance($id));
        $token = $review['confirmation'];
        $confirm = fn () => $operator->enroll($id,$token,$admin);
        $this->code('operator_confirmation_invalid',fn () => $operator->enroll($id,$token,$admin+1));
        $this->records[$key]['Remark'] = 'changed';
        $this->code('managed_dns_scope_changed',$confirm);
        $this->records = $original;
        $auto->update(['generation'=>8]);
        $this->code('managed_dns_scope_changed',$confirm);
        $auto->update(['generation'=>7]);
        self::assertSame(0, ManagedRecord::query()->count());
        self::assertSame(['managed'=>true],$confirm());
        self::assertSame(['managed'=>true],$confirm());
        $binding = ManagedRecord::query()->sole();
        self::assertSame([$binding->id,7,1],[(clone $auto)->value('binding_id'),(clone $auto)->value('generation'),(int)$auto->value('enabled')]);
        self::assertSame($review['record_id'],\App\Services\ServerMachine\Cloud\MachineFailoverManagedDns::memberAllowance($id)['id']);
        app(MachineFailoverServiceAuto::class)->replacementAuthority($snapshot,$admin,$binding->id,true);
        self::assertSame($original,$this->records);
        self::assertSame(0,$this->dnsWrites);
        self::assertCount(0,$this->posts);
        self::assertSame(0,Execution::query()->count());
    }

    public static function plannedDnsCases(): array
    {
        return [[false, false], [true, false], [false, true], [false, false, true], [false, false, true, true],
            'cloudflare existing A with manual sibling'=>[false,false,true,true,true],
            'managed anchor completes after verified credential rejection'=>[false,false,true,true,false,true]];
    }

    public static function manualMemberQuotaCases(): array
    {
        return ['selected member' => [true], 'fault-qualified member' => [false]];
    }

    #[DataProvider('manualMemberQuotaCases')]
    public function test_manual_replacement_at_member_daily_limit_keeps_history_and_dispatches_once(bool $planned): void
    {
        $fixture = $this->fixtures[0];
        $policy = $fixture['policy'];
        $policy->fill(['daily_limit' => 1])->save();
        $history = $fixture['source'];
        $history->fill(['created_at' => time() - 3600])->save();
        if ($planned) {
            [$service, , $operator, $member] = $this->plannedOperator();
            $this->issueHandover($service['id'], $service['revision'], operator: true);
        } else {
            $service = $this->operatorService();
            $member = null;
            $operator = app(MachineFailoverOperator::class);
        }
        $original = $history->fresh()->getRawOriginal();
        $admin = $this->admin->id;
        $credentials = app(\App\Services\ServerMachine\Cloud\MachineFailoverCredentials::class);
        $this->code('credential_group_daily_budget', fn () => $credentials->selection($policy));
        $view = $operator->preview($service['id'], $service['revision'], $admin, $member);
        self::assertNull($view['blocker'], json_encode($view));
        self::assertCount(0, $this->posts);
        $ordinary = app(\App\Services\ServerMachine\Cloud\MachineFailoverShadow::class)
            ->report($service['id'], $service['revision'], $admin);
        self::assertContains('credential_group_daily_budget', $ordinary['members'][0]['blockers']);
        $accepted = $operator->start($service['id'], $view['confirmation'], $admin);
        self::assertSame($accepted, $operator->start($service['id'], $view['confirmation'], $admin));
        $job = Bus::dispatched(MachineFailoverOperatorRunJob::class)->sole();
        $job->handle($this->runner());
        $job->handle($this->runner());
        self::assertCount(1, $this->posts);
        self::assertSame(1, Attempt::query()->count());
        self::assertSame(2, Task::query()->creationAttempts()->count());
        self::assertSame($original, $history->fresh()->getRawOriginal());
        self::assertSame(1, $policy->fresh()->daily_limit);
        $this->code('credential_group_daily_budget', fn () => $credentials->selection($policy));
        self::assertSame(0, $this->dnsWrites);
    }

    public static function accountGuardsForManualReplacement(): array
    {
        return ['account daily limit' => [1, 30], 'recent creations without a daily limit' => [0, 30]];
    }

    #[DataProvider('accountGuardsForManualReplacement')]
    public function test_manual_member_quota_exemption_does_not_bypass_account_limits(int $accountLimit, int $age): void
    {
        $fixture = $this->fixtures[0];
        $fixture['policy']->fill(['daily_limit' => 1])->save();
        [$service, , $operator, $member] = $this->plannedOperator();
        $this->issueHandover($service['id'], $service['revision'], operator: true);
        $source = $fixture['source']->fresh();
        $source->fill(['created_at' => time() - $age])->save();
        foreach ($fixture['accounts'] as $account) {
            if ($account->id === $source->account_id) continue;
            $id = (string) \Illuminate\Support\Str::uuid();
            $source->replicate()->fill(['id' => $id, 'request_key' => hash('sha256', $id), 'marker' => 'history-' . $id,
                'installation_id' => str_replace('-', '', $id), 'account_id' => $account->id,
                'status' => 'failed', 'external_id' => null, 'created_at' => time() - $age])->save();
        }
        config(['machine_provision.daily_limit_per_account' => $accountLimit]);
        $view = $operator->preview($service['id'], $service['revision'], $this->admin->id, $member);
        if ($accountLimit) {
            $this->code('credential_group_exhausted', fn () => app(\App\Services\ServerMachine\Cloud\MachineFailoverCredentials::class)
                ->selection($fixture['policy'], operatorPreview: true));
            self::assertSame('credential_group_exhausted', $view['blocker'], json_encode($view));
            self::assertNull($view['confirmation']);
        } else {
            self::assertNull($view['blocker'], json_encode($view));
            self::assertNotEmpty($view['confirmation']);
        }
        self::assertSame(0, Execution::query()->count());
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);
    }

    #[DataProvider('plannedDnsCases')]
    public function test_planned_operator_replaces_a_healthy_source_only_after_three_reports_and_ipv4(bool $bound, bool $changedBeforeDns, bool $manage = false, bool $manual = false,bool $cf=false,bool $retry=false): void
    {
        [$service, $source, $operator, $member] = $this->plannedOperator($bound,dnsProvider:$cf ? 'cloudflare' : 'aliyun',attempts:$retry ? 2 : 1);
        if ($cf) {
            $sibling = ['id'=>str_repeat('f',32),'name'=>'native-sets.example.test','type'=>'A','content'=>'1.0.0.1',
                'ttl'=>120,'proxied'=>false,'locked'=>false,'comment'=>'manual sibling'];
            $this->records[$sibling['id']] = $sibling;
        }
        $admin = $this->admin->id;
        $preview = fn (?int $target = null) => $operator->preview($service['id'], $service['revision'], $admin, $target);
        $this->handoverSchema();
        self::assertNotNull($preview($member)['blocker']);
        if ($manual) [$recordKey, $original] = $this->enrollManualRecord($service, $operator, $member,$cf);
        elseif ($manage) [$recordKey, $original] = $this->managedRecord($service);
        else $this->issueHandover($service['id'], $service['revision'], createSchema: false, operator: true);
        self::assertSame('operator_no_eligible_members', $preview()['blocker']);
        self::assertNotNull($preview($member + 100)['blocker']);
        $planned = $preview($member);
        self::assertNull($planned['blocker'], json_encode($planned));
        self::assertSame([$member], array_column($planned['members'], 'id'));
        self::assertSame('planned', $planned['members'][0]['decision']);
        self::assertSame(0, Plan::query()->where('status', MachineFailoverPlannedReplacement::MODE)->count());
        self::assertCount(0, $this->posts);
        $accepted = $operator->start($service['id'], $planned['confirmation'], $admin);
        self::assertSame($accepted, $operator->start($service['id'], $planned['confirmation'], $admin));
        self::assertSame($accepted, $operator->receipt($service['id'], $planned['request_id'], $admin));
        self::assertSame(0, Plan::query()->where('status', MachineFailoverPlannedReplacement::MODE)->sole()->observation_id);
        Bus::assertDispatchedTimes(MachineFailoverOperatorRunJob::class, 1);
        Bus::assertNotDispatched(MachineFailoverRunJob::class);
        if ($retry) $this->mode='reject';
        $job = Bus::dispatched(MachineFailoverOperatorRunJob::class)->last();
        $job->handle($this->runner());
        $job->handle($this->runner());
        self::assertCount(1, $this->posts);
        $run = ['id' => $accepted['execution_id']];
        if ($retry) {
            for ($i=0;$i<3 && count($this->posts)<2;$i++) $this->operatorTick($run);
            self::assertCount(2,$this->posts);
        }
        $task = $this->task();
        self::assertTrue(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'succeeded'));
        $now = time();
        $task->refresh()->fill(['dispatched_at' => $now - 15])->save();
        $ip = $task->public_ips[0];
        $this->report($source, $task, $ip, true, $now - 8, !$bound, uptime: 100);
        $this->report($source, $task, $ip, true, $now - 7, !$bound, uptime: 101);
        $this->operatorTick($run);
        self::assertSame('waiting_agent', $task->fresh()->status);
        self::assertSame(0, $this->dnsWrites);
        $this->report($source, $task, $ip, false, $now - 6, !$bound, uptime: 102);
        $this->operatorTick($run);
        self::assertSame('waiting_ipv4_probe', $task->fresh()->status);
        self::assertSame(0, $this->dnsWrites);
        $this->report($source, $task, $ip, true, $now - 5, !$bound, uptime: 103);
        self::assertSame('awaiting_dns', $this->operatorTick($run)['members'][0]['phase']);
        self::assertSame(0, $this->dnsWrites);
        $webPolicy = config('machine_failover.manual_record_enrollment_scopes');
        if ($manual) config(['machine_failover.manual_record_enrollment_scopes' => []]);
        if ($changedBeforeDns) $this->replacePlannedDnsRecord('6321');
        for ($i = 0; $i < 12 && ($run['status'] ?? 'running') === 'running'; $i++) $run = $this->operatorTick($run);
        self::assertSame($changedBeforeDns ? 'needs_review' : 'completed', $run['status'], json_encode($run));
        self::assertSame($changedBeforeDns ? 0 : 1, $this->dnsWrites);
        self::assertCount($retry ? 2 : 1, $this->posts);
        self::assertSame(0, $this->candidateDeletes);
        self::assertSame($changedBeforeDns ? 'active' : 'retained',
            MachineOwnedInstance::query()->where('task_id', $source['source']->id)->value('status'));
        if ($manage) {
            self::assertSame($this->records[$recordKey], array_replace($original, [($cf ? 'content' : 'Value') => $ip]));
            if ($cf) self::assertSame($sibling,$this->records[$sibling['id']]);
            $grant = Grant::query()->sole();
            self::assertSame(ManagedRecord::query()->sole()->id, $grant->stop_receipt['managed_record_id']);
            self::assertNull($grant->writer_slot);
            self::assertSame('completed', $grant->closure_receipt['result']);
            if ($manual) {
                self::assertSame('managed_dns_scope_changed', $preview($member)['blocker']);
                config(['machine_failover.manual_record_enrollment_scopes' => $webPolicy]);
            }
            $next = $preview($member);
            self::assertNull($next['blocker'],json_encode($next));
            self::assertSame(1, Grant::query()->count());
        }
    }

    public static function managedEnrollmentCases(): array { return [[false], [true]]; }

    public static function automaticCases(): array
    {
        return ['follow successor' => [false, false], 'disable committed run' => [true, false],
            'automatic anchor yields after confirmed cleanup' => [false,false,false,false,'',true],
            'automatic replacement despite spent member limit' => [false, true],
            'automatic backup credential despite spent member limit' => [false,true,false,false,'reject'],
            'enrolled anchor with inherited dual-stack peer' => [false,false,true],
            'dual-stack peer address collision' => [false,false,true,true],
            'auto retries absent instance with one candidate slot'=>[false,false,false,false,'reject'],
            'auto retries a denied preflight without posting on the first credential'=>[false,false,false,false,'preflight_once'],
            'auto exhausts the pool without recycling'=>[false,false,false,false,'reject_all'],
            'auto waits on throttle'=>[false,false,false,false,'rate'],
            'auto keeps candidate discovered after refusal'=>[false,false,false,false,'reject_but_found'],
            'auto disabled between credentials'=>[false,false,false,false,'disable_after_refusal'],
            'auto does not reuse an invalidated no-create receipt'=>[false,false,false,false,'changed_receipt'],
            'auto cannot rotate on an empty scan after timeout'=>[false,false,false,false,'unknown_absent'],
            'auto cannot rotate on partial refusal readback'=>[false,false,false,false,'reject_check_partial']];
    }

    #[DataProvider('automaticCases')]
    public function test_service_auto_requires_fresh_failures_and_tracks_the_accepted_successor(bool $disableInFlight, bool $dailyLimit, bool $paired=false, bool $collision=false,string $refusal='',bool $cleanup=false): void
    {
        $base = time() - 31;
        $this->fixtures = [$this->fixture(2, sampleAge: 48)];
        if ($dailyLimit) {
            $this->fixtures[0]['policy']->fill(['daily_limit' => 1])->save();
            $this->fixtures[0]['source']->fill(['created_at' => time() - 3600])->save();
        }
        [$service, $source, $operator, $member] = $this->plannedOperator(healthyAt: $base - 5);
        $this->handoverSchema();
        $this->enrollManualRecord($service, $operator, $member);
        $seed = $source['source']->fresh();
        $seed->fill(['payload' => $seed->payload + ['initial_source' => ['policy_id' => $source['policy']->id]],
            'evidence' => ['initial_source_verified' => true]])->save();
        (require base_path('database/migrations/2026_12_03_000001_create_machine_failover_service_auto.php'))->up();
        (require base_path('database/migrations/2026_12_03_000003_add_machine_failover_check_timing.php'))->up();
        (require base_path('database/migrations/2026_12_24_000001_add_failover_decision_time.php'))->up();
        config(['machine_failover.observe_enabled' => false]);
        $auto = app(MachineFailoverServiceAuto::class);
        $prefs = DB::table(MachineFailoverServiceAuto::TABLE);
        $set = fn ($g, $on) => $auto->configure($service['id'], $service['revision'], $g, $on, $this->admin->id);
        $tick = function () use ($prefs, $auto, $source) {
            // This fixture forces scans faster than the configured interval. Supply the independent sample first.
            if ((clone $prefs)->value('enabled')) app(MachineFailoverObserver::class)->observeRegistered($source['policy']->id);
            $prefs->update(['next_check_at' => 0]); $auto->schedule();
            $job = Bus::dispatched(\App\Jobs\MachineFailoverServiceAutoCheckJob::class)->last();
            if ($job) {
                self::assertSame(MachineFailoverQueue::OPERATOR_NAME, $job->queue);
                $job->handle($auto); $job->handle($auto);
            }
        };
        $tick(); self::assertFalse($prefs->exists());
        $this->code('permission_revoked', fn () => $auto->configure($service['id'], $service['revision'], 0, true, 99999));
        Carbon::setTestNow(Carbon::createFromTimestampUTC($base));
        $enabled = $set(0, true);
        self::assertTrue($enabled['enabled']); self::assertNull($enabled['last_checked_at']);
        $auto->schedule();
        $queued = MachineFailoverServiceAuto::present((clone $prefs)->first(), true);
        self::assertNull($queued['last_checked_at']); self::assertSame(0, $queued['next_check_at']);
        self::assertSame('queued', $queued['scan_state']);
        self::assertNull($queued['last_decision_at']);
        Bus::dispatched(\App\Jobs\MachineFailoverServiceAutoCheckJob::class)->last()->handle($auto);
        $checked = MachineFailoverServiceAuto::present((clone $prefs)->first(), true);
        self::assertSame($base, $checked['last_checked_at']); self::assertSame($base + 5, $checked['next_check_at']);
        self::assertNull($checked['scan_state']);
        self::assertSame($base, $checked['last_decision_at'], json_encode($checked));
        $changed = $auto->interval($service['id'], $service['revision'], 1, 5, 120, $this->admin->id);
        self::assertSame($base + 120, $changed['next_check_at']);
        Carbon::setTestNow(Carbon::createFromTimestampUTC($base + 5));
        $auto->schedule();
        Bus::assertDispatchedTimes(\App\Jobs\MachineFailoverServiceAutoCheckJob::class, 1);
        Bus::dispatched(\App\Jobs\MachineFailoverServiceAutoCheckJob::class)->last()->handle($auto);
        self::assertSame($base, (clone $prefs)->value('last_checked_at'));
        $this->code('config_changed', fn () => $set(0, false));
        $sample = function (int $offset, bool $healthy) use ($base, $source, $tick) {
            $at = $base + $offset;
            Carbon::setTestNow($offset < 30 ? Carbon::createFromTimestampUTC($at) : null);
            $this->report($source, $source['source'], $source['sourceIp'], $healthy, $at, true);
            $tick();
        };
        $sample(6, true); $sample(12, false);
        $registry = app(MachineFailoverServiceRegistry::class);
        $serviceModel = \App\Models\MachineFailoverService::findOrFail($service['id']);
        self::assertArrayNotHasKey('check_evidence', $registry->present($serviceModel)['members'][0]);
        $detail = $registry->present($serviceModel, true);
        self::assertSame($base + 132, (clone $prefs)->value('next_check_at'));
        self::assertSame($base + 12, $detail['members'][0]['check_evidence']['probe_at']);
        self::assertSame(1, $detail['members'][0]['check_evidence']['failures']);
        Carbon::setTestNow(Carbon::createFromTimestampUTC($base + 86400));
        $stale = $registry->present($serviceModel, true)['members'][0]['check_evidence'];
        self::assertSame($base + 12, $stale['probe_at']); self::assertNull($stale['failures']);
        Carbon::setTestNow(Carbon::createFromTimestampUTC($base + 12));
        self::assertSame(0, Execution::query()->count());
        $this->operatorConsumer(false);
        self::assertFalse($set(1, false)['enabled']);
        $sample(18, false);
        $this->operatorConsumer(true);
        self::assertTrue($set(2, true)['enabled']);
        if ($paired) {
            $this->workerHeartbeat(str_repeat('b',32),12000);
            $untouched = $this->addPublishedDualStackPeer($service,$source,$member,$collision ? '8.8.4.4' : '9.9.9.11');
            $snap = app(MachineFailoverServiceRegistry::class)->latestSnapshot($service['id']);
            self::assertArrayHasKey('member_dns_scope',$snap);
            $binding = (clone $prefs)->first()->binding_id;
            $managed = app(\App\Services\ServerMachine\Cloud\MachineFailoverManagedDns::class);
            $active = $managed->find($service['id']);
            $pin = $active->payload['pin'];
            config(['machine_failover.manual_record_enrollment_scopes'=>[]]);
            $review = fn ($generation) => $managed->reviewSettingsChange($active, $snap, $this->admin->id, $member, $generation);
            self::assertSame($pin,$review(3)['pin']);
            $this->code('managed_dns_scope_changed', fn () => $review(null));
            $this->code('managed_dns_scope_changed', fn () => $review(2));
            $prefs->update(['enabled'=>false]);
            $this->code('managed_dns_scope_changed', fn () => $review(3));
            $prefs->update(['enabled'=>true]);
            $prefs->update(['binding_id'=>null]);
            $this->code('managed_dns_scope_changed', fn () => $review(3));
            $prefs->update(['binding_id'=>$binding]);
            self::assertNull($managed->manualReview($snap, $member, $this->admin->id));
            $checked = $review(3);
            self::assertSame($pin, $checked['pin']);
            $prefs->update(['generation'=>4]);
            $this->code('managed_dns_scope_changed', fn () => DB::transaction(fn () =>
                $managed->bindingForStart($active, $snap, $this->admin->id, $member, $checked, 3)));
            self::assertSame($binding, $managed->find($service['id'])->id);
            $prefs->update(['generation'=>3]);
            foreach (['admin_id'=>99999, 'service_revision'=>999, 'context_hash'=>str_repeat('a',64)] as $field=>$bad) {
                $old = (clone $prefs)->value($field);
                $prefs->update([$field=>$bad]);
                $this->code('managed_dns_scope_changed', fn () => $review(3));
                $prefs->update([$field=>$old]);
            }
            $payload = $active->payload;
            $active->payload = array_replace($payload,['authority_sha256'=>str_repeat('b',64)]);
            $this->code('managed_dns_scope_changed', fn () => $review(3));
            $active->payload = $payload;
            config(['machine_failover.manual_record_enrollment_scopes'=>[$service['id']=>['record_id'=>'unrelated']]]);
            $this->code('managed_dns_scope_changed', fn () => $review(3));
            config(['machine_failover.manual_record_enrollment_scopes'=>[]]);
            $this->records['70003']['Remark'] = 'another-owner'; $tick();
            $blocked = (clone $prefs)->first();
            self::assertSame('ipv6_ownership_unconfirmed',$blocked->blocker,json_encode($blocked));
            self::assertSame($binding,$blocked->binding_id); self::assertSame(3,(int)$blocked->generation);
            self::assertSame(0,$this->dnsWrites); self::assertCount(0,$this->posts);
            $this->records['70003'] = $untouched['70003'];
            $tick();
            self::assertSame(4,(int)$prefs->value('generation'),json_encode($prefs->first()));
            self::assertSame(0,Execution::query()->count());
        }
        config(['machine_failover.manual_record_enrollment_scopes' => []]);
        $sample(24, false);
        self::assertSame(0, Execution::query()->count());
        if ($dailyLimit) {
            self::assertTrue(app(\App\Services\ServerMachine\Cloud\MachineProvisionLimits::class)->policyReached($source['policy']));
            self::assertCount(0, $this->posts);
        }
        $sample(30, false);
        self::assertSame(1, Execution::query()->count(), json_encode($prefs->first()));
        $run = Execution::query()->sole();
        self::assertSame($paired ? 4 : 3, $run->payload['automatic_generation']);
        if ($disableInFlight) self::assertFalse($set(3, false)['enabled']);
        $tick();
        Bus::assertDispatchedTimes(MachineFailoverOperatorRunJob::class, 1);
        Bus::assertNotDispatched(MachineFailoverRunJob::class);
        $job = Bus::dispatched(MachineFailoverOperatorRunJob::class)->sole();
        $this->mode=in_array($refusal,['disable_after_refusal','changed_receipt'],true) ? 'reject' : $refusal;
        $job->handle($this->runner()); $job->handle($this->runner());
        self::assertCount($refusal==='preflight_once' ? 0 : 1, $this->posts, json_encode(app(MachineFailoverNativeBridge::class)->report($run->id, $this->admin->id)));
        self::assertSame(0, $this->dnsWrites);
        $target = ['id' => $run->id];
        if ($refusal !== '') {
            $first=$this->task();
            self::assertSame(1,$run->payload['snapshot']['service']['attempt_limit']);
            if ($refusal==='rate') self::assertGreaterThan(time(),$first->next_check_at);
            if ($refusal==='disable_after_refusal') self::assertFalse($set(3,false)['enabled']);
            if ($refusal==='changed_receipt') {
                self::assertTrue(\App\Services\ServerMachine\Cloud\MachineManualCredentialRetry::proven($first));
                $first->update(['evidence'=>array_replace($first->evidence,['manual_no_create'=>str_repeat('0',64)])]);
            }
            for ($i=0;$i<3;$i++) $this->operatorTick($target);
            if (!in_array($refusal,['reject','reject_all','preflight_once'],true)) {
                self::assertCount(1,$this->posts); self::assertSame($first->id,$this->task()->id);
                self::assertSame($refusal==='disable_after_refusal',\App\Services\ServerMachine\Cloud\MachineManualCredentialRetry::proven($first->fresh()));
                if ($refusal==='reject_but_found') { self::assertCount(1,$this->remote); self::assertNotNull($first->fresh()->external_id); }
                self::assertSame(0,$this->dnsWrites);
                return;
            }
            self::assertTrue(\App\Services\ServerMachine\Cloud\MachineManualCredentialRetry::proven($first->fresh()));
            $posted=$refusal==='preflight_once' ? 1 : 2;
            self::assertCount($posted,$this->posts,json_encode(app(MachineFailoverNativeBridge::class)->report($run->id,$this->admin->id)));
            self::assertCount($posted,array_unique(array_column($this->posts,0)));
            self::assertNotSame($first->account_id,$this->task()->account_id);
            self::assertEqualsCanonicalizing(array_column($source['accounts'],'id'),[$first->account_id,$this->task()->account_id]);
            self::assertCount($refusal==='reject_all' ? 0 : 1,$this->remote);
            if ($refusal==='reject_all') { self::assertSame(0,$this->dnsWrites); return; }
        }
        $task = $this->task(); $ip = $task->public_ips[0];
        Carbon::setTestNow(); $base = time();
        self::assertTrue(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'succeeded'));
        $task->refresh()->fill(['dispatched_at' => $base - ($cleanup ? 75 : 15)])->save();
        if ($cleanup) {
            $this->retryClock = new class extends \App\Services\ServerMachine\Cloud\MachineCandidateRetry {
                public int $at;
                protected function clock(): int { return $this->at; }
            };
            app()->instance(\App\Services\ServerMachine\Cloud\MachineCandidateRetry::class, $this->retryClock);
            $this->retryClock->at = $base-62;
            foreach ([-64,-63,-62] as $i) $this->report($source,$task,$ip,false,$base+$i,true,uptime:200+$i);
            $this->operatorTick($target);
            $this->retryClock->at = $base-32;
            $this->report($source,$task,$ip,false,$base-32,true,uptime:168);
            $this->operatorTick($target);
            self::assertSame(0,$this->candidateDeletes);
            $this->retryClock->at = $base;
            $this->report($source,$task,$ip,false,$base-2,true,uptime:198);
            $result = $this->operatorTick($target);
            self::assertSame('confirming_candidate_cleanup',$result['members'][0]['phase'],json_encode($result));
            $this->operatorTick($target);
            self::assertNotNull(Grant::query()->sole()->writer_slot);
            $this->retryClock->at += 10;
            $result = $this->operatorTick($target);
            self::assertSame('cancelled',$result['status'],json_encode($result));
            self::assertNull(Grant::query()->sole()->writer_slot);
            self::assertSame('candidate_cleaned',Grant::query()->sole()->closure_receipt['result']);
            self::assertTrue($this->retryClock->recentlyCleaned($source['machine'], $run->service_id, $task->installation_id));
            self::assertFalse($this->retryClock->recentlyCleaned($source['machine'], $run->service_id + 1, $task->installation_id));
            $tick();
            self::assertSame(1,Execution::query()->count());
            self::assertSame(1,$this->candidateDeletes);
            self::assertCount(1,$this->posts);
            self::assertSame(0,$this->dnsWrites);
            return;
        }
        foreach ([-8, -7, -6] as $i) $this->report($source, $task, $ip, $i !== -6, $base + $i, true, uptime: 110 + $i);
        $this->operatorTick($target); self::assertSame(0, $this->dnsWrites);
        $this->report($source, $task, $ip, true, $base - 5, true, uptime: 105);
        for ($i = 0; $i < 14 && ($target['status'] ?? 'running') === 'running'; ++$i) $target = $this->operatorTick($target);
        if ($collision) {
            self::assertSame('dns_shared_address',$target['members'][0]['reason']);
            self::assertSame(0,$this->dnsWrites);
            self::assertSame($untouched,array_intersect_key($this->records,$untouched));
            return;
        }
        self::assertSame('completed', $target['status'], json_encode($target));
        self::assertSame(1, $this->dnsWrites); self::assertCount($refusal==='reject' ? 2 : 1, $this->posts);
        if ($refusal==='reject') self::assertNull(Grant::query()->sole()->writer_slot);
        if ($paired) {
            self::assertSame($untouched,array_intersect_key($this->records,$untouched));
            self::assertSame($ip,$this->records[ManagedRecord::query()->whereNotNull('active_service_id')->sole()->payload['pin']['id']]['Value']);
            $journal = DnsRun::query()->sole();
            $saved = \App\Models\MachineFailoverDnsSet::query()->findOrFail($journal->set_id);
            self::assertNotSame($journal->set_revision,$saved->revision);
            $retirement = app(\App\Services\ServerMachine\Cloud\MachineCloudRetirement::class);
            $verify = new \ReflectionMethod($retirement,'verifyPublication');
            $raw = app(\App\Services\ServerMachine\Dns\DnsProviderClient::class)->inspectRecordSet(
                \App\Models\MachineDnsCredential::findOrFail($saved->credential_id),$saved->toArray());
            $verify->invoke($retirement,$journal,$saved,$raw);
            foreach ($raw as &$record) if ($record['id'] === $pin['id']) $record['marker'] = 'changed';
            unset($record);
            $this->code('managed_dns_identity_changed',fn () => $verify->invoke($retirement,$journal,$saved,$raw));
            self::assertSame(1,$this->dnsWrites);
            return;
        }
        if ($disableInFlight) {
            $stored = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id', $service['id'])->first();
            self::assertFalse((bool) $stored->enabled, json_encode($stored)); $tick();
            self::assertSame(1, Execution::query()->count());
            return;
        }
        $this->report($source, $task, $ip, true, $base, true, uptime: 110);
        $tick();
        $last = \App\Models\MachineFailoverObservation::where('policy_id', $source['policy']->id)->latest('id')->firstOrFail();
        self::assertSame($task->installation_id, $last->installation_id); self::assertSame('healthy', $last->state);
        $set(3, false);
        $this->code('automatic_disabled', fn () => app(MachineFailoverNativeBridge::class)->startAutomatic($service['id'], 3, 1));
        self::assertSame(1, Execution::query()->count()); self::assertFalse(config('machine_failover.allow_rotation'));
    }

    private function addPublishedDualStackPeer(array $service,array $source,int $member,string $address): array
    {
        foreach (['2026_12_03_230000_scope_failover_members_to_independent_policies','2026_12_04_000001_add_failover_member_auto_enrollment',
            '2026_12_04_120000_create_failover_member_a_publications','2026_12_04_180000_add_failover_member_ipv6'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        $pin = ManagedRecord::query()->sole()->payload['pin'];
        $dns = \App\Models\MachineFailoverDnsSet::findOrFail($pin['set_id']);
        $dns->update(['ttl'=>1,'revision'=>$dns->revision+1]);
        $p = $source['policy']->replicate(); $p->fill(['slot'=>'peer','dns_credential_id'=>null,'dns_scope'=>null,'dns_hostname'=>'']); $p->save();
        $m = \App\Models\MachineFailoverMember::findOrFail($member)->replicate();
        $m->forceFill(['policy_id'=>$p->id,'name'=>'peer','auto_joined_at'=>time()-60])->save();
        foreach ([[$member,'AAAA'],[$m->id,'A'],[$m->id,'AAAA']] as [$owner,$family])
            \App\Models\MachineFailoverDnsSlot::create(['set_id'=>$dns->id,'member_id'=>$owner,'line'=>'default','type'=>$family,'marker'=>'keli-set-'.bin2hex(random_bytes(24))]);
        $a = \App\Services\ServerMachine\Cloud\MachineFailoverMemberDns::class;
        DB::table($a::TABLE)->insert(['service_id'=>$service['id'],'member_id'=>$m->id,'record_id'=>'70001','task_id'=>'peer',
            'published_ip'=>$address,'desired_ip'=>$address,'verified_at'=>time(),'scope_hash'=>MachineFailoverHandoverEvidence::hash($a::scope($pin))]);
        $v6 = \App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync::class;
        DB::table($v6::SETTINGS)->insert(['set_id'=>$dns->id,'enabled'=>true,'generation'=>1,'admin_id'=>$this->admin->id,
            'scope_hash'=>MachineFailoverHandoverEvidence::hash($dns->only(['id','service_id','revision','credential_id','credential_revision','provider','zone','hostname','ttl']))]);
        $base = $this->records[$pin['id']];
        $this->records['70001'] = array_replace($base,['RecordId'=>'70001','Remark'=>'','Value'=>$address]);
        foreach ([[$member,'70002','2606:4700::1112'],[$m->id,'70003','2606:4700::1113']] as [$owner,$id,$ip]) {
            DB::table($v6::RECORDS)->insert(['set_id'=>$dns->id,'member_id'=>$owner,'record_id'=>$id,'address'=>$ip,'state'=>'verified']);
            $this->records[$id] = array_replace($base,['RecordId'=>$id,'Type'=>'AAAA','TTL'=>1,'Value'=>$ip,'Remark'=>'']);
        }
        \App\Models\MachineFailoverService::whereKey($service['id'])->increment('revision');
        return array_intersect_key($this->records,array_flip(['70001','70002','70003']));
    }

    public function test_healthy_service_reports_quota_and_recovers_on_a_later_scan_without_dispatch(): void
    {
        [$service, $source, $operator, $member] = $this->plannedOperator();
        $this->handoverSchema();
        $this->enrollManualRecord($service, $operator, $member);
        $seed = $source['source']->fresh();
        $seed->fill(['payload' => $seed->payload + ['initial_source' => ['policy_id' => $source['policy']->id]],
            'evidence' => ['initial_source_verified' => true]])->save();
        (require base_path('database/migrations/2026_12_03_000001_create_machine_failover_service_auto.php'))->up();
        (require base_path('database/migrations/2026_12_03_000003_add_machine_failover_check_timing.php'))->up();
        $auto = app(MachineFailoverServiceAuto::class);
        $auto->configure($service['id'], $service['revision'], 0, true, $this->admin->id);
        $prefs = DB::table($auto::TABLE)->where('service_id', $service['id']);
        $tick = function () use ($auto, $prefs) {
            $prefs->update(['next_check_at' => 0]);
            $auto->schedule();
            $job = Bus::dispatched(MachineFailoverServiceAutoCheckJob::class)->last();
            $job->handle($auto);
            $job->handle($auto);
            return (clone $prefs)->first()->blocker;
        };
        [$primary, $peer] = $source['accounts'];
        $key = DB::table('v2_machine_cloud_identity')->where('account_id', $primary->id)->value('identity_key');
        DB::table('v2_machine_cloud_identity')->where('account_id', $peer->id)->update(['identity_key' => $key]);
        $primary->fill(['provision_limits' => ['max_instances'=>1]])->save();
        self::assertSame('credential_capacity_full', $tick());
        app(\App\Services\ServerMachine\Cloud\MachineFailoverBudget::class)->shouldReceive('available')->andReturn(false);
        $registry = app(MachineFailoverServiceRegistry::class);
        $read = fn () => collect($registry->overview($service['id'])['services'])->firstWhere('id', $service['id']);
        self::assertSame('credential_capacity_full', $read()['members'][0]['readiness_issue']);
        $primary->fill(['provision_limits' => ['max_instances'=>2]])->save();
        self::assertNull($tick());
        self::assertSame('checked', $read()['automatic']['readiness']['state']);
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->candidateDeletes);
        self::assertSame(0, $this->dnsWrites);
    }

    public function test_enabled_service_follows_saved_settings_but_does_not_inherit_changed_dns_authority(): void
    {
        $base = time() - 30;
        $this->fixtures = [$this->fixture(2, sampleAge: 48)];
        [$service, $source, $operator, $member] = $this->plannedOperator(healthyAt: $base - 6);
        $this->handoverSchema();
        $this->enrollManualRecord($service, $operator, $member);
        $seed = $source['source']->fresh();
        $seed->fill(['payload' => $seed->payload + ['initial_source' => ['policy_id' => $source['policy']->id]],
            'evidence' => ['initial_source_verified' => true]])->save();
        (require base_path('database/migrations/2026_12_03_000001_create_machine_failover_service_auto.php'))->up();
        (require base_path('database/migrations/2026_12_03_000003_add_machine_failover_check_timing.php'))->up();
        $id = $service['id']; $rev = $service['revision']; $admin = $this->admin->id;
        $auto = app(MachineFailoverServiceAuto::class);
        $prefs = DB::table($auto::TABLE)->where('service_id', $id);
        Carbon::setTestNow(Carbon::createFromTimestampUTC($base));
        $auto->configure($id, $rev, 0, true, $admin);
        $next = function ($seconds) use ($auto, $base) {
            Carbon::setTestNow(Carbon::createFromTimestampUTC($base + $seconds));
            $auto->schedule();
            return Bus::dispatched(\App\Jobs\MachineFailoverServiceAutoCheckJob::class)->last();
        };
        $serviceRow = DB::table('v2_machine_failover_service')->where('id', $id);
        $set = DB::table('v2_machine_failover_dns_set')->where('service_id', $id);
        $ttl = $set->value('ttl');
        $old = $prefs->first();
        $records = $this->records;
        $set->update(['ttl' => $ttl + 1]);
        $serviceRow->update(['revision' => $rev + 1]);
        foreach ([6, 12] as $at) {
            $job = $next($at);
            $this->report($source, $seed, $source['sourceIp'], false, $base + $at, true);
            app(MachineFailoverSourceCollector::class)->tick();
            $job->handle($auto);
            self::assertSame($base + $at, (int) DB::table('v2_machine_failover_observation')->where('policy_id', $source['policy']->id)->max('checked_at'));
        }
        self::assertSame($old->binding_id, $prefs->value('binding_id'));
        self::assertSame($old->context_hash, $prefs->value('context_hash'));
        self::assertSame('managed_dns_scope_changed', $prefs->value('blocker'));
        self::assertSame(1, (int) $prefs->value('generation'));
        self::assertSame(0, Execution::query()->count());
        $set->update(['ttl' => $ttl]);
        $slots = DB::table('v2_machine_failover_dns_slot')->where('set_id', $set->value('id'));
        $slot = (array) (clone $slots)->sole();
        unset($slot['id']);
        $extra = DB::table('v2_machine_failover_dns_slot')->insertGetId(array_replace($slot, ['type' => 'AAAA', 'marker' => 'optional-v6']));
        $serviceRow->update(['revision' => $rev + 2]);
        $next(18)->handle($auto);
        self::assertSame('managed_dns_single_a_required', $prefs->value('blocker'));
        self::assertSame($old->binding_id, $prefs->value('binding_id'));
        self::assertSame(1, (int) $prefs->value('generation'));
        (clone $slots)->where('id', $extra)->delete();
        $serviceRow->update(['revision' => $rev + 3, 'name' => 'renamed']);
        $refresh = $next(24);
        $this->workerHeartbeat(str_repeat('b',32),12000);
        $refresh->handle($auto); $refresh->handle($auto); $job->handle($auto);
        $row = $prefs->first();
        self::assertNull($row->blocker);
        self::assertTrue((bool) $row->enabled);
        self::assertSame($rev + 3, (int) $row->service_revision);
        self::assertSame(2, (int) $row->generation);
        self::assertSame($base + 24, (int) $row->changed_at);
        self::assertSame($base + 29, (int) $row->next_check_at);
        self::assertNotSame($old->binding_id, $row->binding_id);
        $stale = $next(30);
        $auto->configure($id, $rev + 3, 2, false, $admin);
        $serviceRow->update(['revision' => $rev + 4]);
        $stale->handle($auto);
        self::assertFalse((bool) $prefs->value('enabled'));
        self::assertSame($rev + 3, (int) $prefs->value('service_revision'));
        self::assertSame(0, Execution::query()->count());
        self::assertSame(0, Grant::query()->count());
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);
        self::assertSame($records, $this->records);
    }

    public static function externalDeletionCases(): array
    {
        return ['absent' => [false], 'source reappears before create' => [true], 'original credential without identity history' => [false, true],
            'live account changes before next create' => [false, true, true],
            'DigitalOcean destruction receipts' => [false, false, false, 'digitalocean'], 'Vultr destruction receipts' => [false, false, false, 'vultr']];
    }

    #[DataProvider('externalDeletionCases')]
    public function test_external_deletion_of_both_instances_only_releases_a_finished_pre_dns_manual_run(bool $reappears, bool $legacy = false, bool $changedAccount = false, string $provider = 'linode'): void
    {
        if ($provider !== 'linode') $this->fixtures = [$this->fixture(2, $provider)];
        [$service, $source, $operator, $member] = $this->plannedOperator();
        $this->handoverSchema();
        [$record, $original] = $this->enrollManualRecord($service, $operator, $member);
        $admin = $this->admin->id;
        $preview = fn () => $operator->preview($service['id'], $service['revision'], $admin, $member);
        $run = $operator->start($service['id'], $preview()['confirmation'], $admin)['execution_id'];
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->last()->handle($this->runner());
        $task = $this->task();
        self::assertTrue(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'succeeded'));
        $now = time();
        $task->refresh()->fill(['dispatched_at' => $now - 15])->save();
        foreach ([1, 2, 3] as $i) $this->report($source, $task, $task->public_ips[0], true, $now - 10 + $i, true, uptime: 100 + $i);
        $admission = \App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class;
        app()->instance($admission, new class(app(MachineFailoverExecutionGate::class)) extends \App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission {
            public function prepare(Attempt $attempt, MachineOwnedInstance $instance): array { throw new \RuntimeException('fixture'); }
        });
        self::assertSame('needs_review', $this->operatorTick(['id' => $run])['members'][0]['phase']);
        app()->forgetInstance($admission);
        self::assertSame(0, DnsRun::query()->count());
        $grant = Grant::query()->sole();
        Carbon::setTestNow(Carbon::createFromTimestamp($grant->expires_at + 1));
        $ids = [$source['source']->fresh()->external_id, $task->external_id];
        if ($provider !== 'linode') {
            \Illuminate\Support\Sleep::fake(true, true);
            try {
                $recovery = app(MachineFailoverDeletedPair::class);
                $args = [$run, ...$ids, $admin];
                unset($this->remote[$ids[1]]);
                $this->jsonDestructions[$ids[0]] = gmdate('Y-m-d\TH:i:s\Z');
                $this->code('provider_scope_unverified', fn () => $recovery->reconcile(...[...$args, true]));
                self::assertSame(1, $grant->fresh()->writer_slot);
                $this->jsonDestructions[$ids[1]] = gmdate('Y-m-d\TH:i:s\Z');
                self::assertSame('verified', $recovery->reconcile(...$args)['state']);
                self::assertSame(1, $grant->fresh()->writer_slot);
                self::assertSame(['state' => 'closed', 'absence_reads' => 2], $recovery->reconcile(...[...$args, true]));
                self::assertNull($grant->fresh()->writer_slot);
                $sourceTask = $source['source']->fresh();
                $recovery->recheckSource(\App\Models\MachineCloudAccount::findOrFail($sourceTask->account_id),
                    $sourceTask, app($admission)->sourceForMember(Member::query()->sole()));
                self::assertCount(1, $this->posts);
                self::assertSame(0, $this->candidateDeletes);
                self::assertSame(0, $this->dnsWrites);
                self::assertSame($original, $this->records[$record]);
            } finally { \Illuminate\Support\Sleep::fake(false); Carbon::setTestNow(); }
            return;
        }
        $calls = []; $responses = [];
        $changeOnSecondRead = false;
        $client = $this->createStub(LinodeClient::class);
        $client->method('instance')->willReturnCallback(function ($account, $id) use (&$calls, &$responses, &$changeOnSecondRead, $task, $source, $ids) {
            self::assertSame($id === $ids[0] ? $source['source']->account_id : $task->account_id, $account->id);
            $calls[] = $id;
            if ($changeOnSecondRead && count($calls) === 2) $this->mode = 'changed_account';
            $response = array_shift($responses) ?? 404;
            if ($response === 200) return ['external_id' => $id];
            throw new CloudRequestFailure(['code' => 'fixture_cloud_error', 'http_status' => $response,
                'kind' => $response === 404 ? 'resource_missing' : 'authorization']);
        });
        app()->instance(LinodeClient::class, $client);
        $recovery = app(MachineFailoverDeletedPair::class);
        $args = [$run, ...$ids, $admin];
        \Illuminate\Support\Sleep::fake(true, true);
        try {
            $responses = [403];
            self::assertSame(['needs_review', 'finished', 'dispatched', 'needs_review', 'awaiting_acceptance'], [Execution::query()->sole()->status,
                Runtime::query()->sole()->state, Attempt::query()->sole()->status, Member::query()->sole()->phase, $task->fresh()->status]);
            $this->code('deleted_pair_scope_changed', fn () => $recovery->reconcile($run, $ids[1], $ids[0], $admin, true));
            Runtime::query()->whereKey($run)->update(['lease_until' => now()->timestamp + 60]);
            $this->code('deleted_pair_scope_changed', fn () => $recovery->reconcile(...[...$args, true]));
            Runtime::query()->whereKey($run)->update(['lease_until' => null]);
            self::assertSame([], $calls);
            $this->mode = 'restricted_account';
            $this->code('provider_scope_unverified', fn () => $recovery->reconcile(...[...$args, true]));
            self::assertSame([], $calls);
            $this->mode = '';
            $binding = DB::table('v2_machine_cloud_identity')->where('account_id', $source['source']->account_id);
            $originalBinding = (array) $binding->first();
            $binding->update(['identity_key' => str_repeat('a', 64), 'verified_at' => time() - 172800]);
            $this->code('credential_identity_changed', fn () => $recovery->reconcile(...[...$args, true]));
            $binding->update(['identity_key' => null, 'verified_at' => null, 'credential_key' => str_repeat('b', 64)]);
            $this->code('credential_identity_changed', fn () => $recovery->reconcile(...[...$args, true]));
            $binding->delete();
            $this->code('account_identity_required', fn () => $recovery->reconcile(...[...$args, true]));
            $binding->insert($originalBinding);
            self::assertSame([], $calls);
            if ($legacy) {
                DB::table('v2_machine_cloud_identity')->whereIn('account_id', [$source['source']->account_id, $task->account_id])
                    ->update(['identity_key' => null, 'verified_at' => null]);
                $identityRows = fn () => DB::table('v2_machine_cloud_identity')->orderBy('account_id')->get()->map(fn ($row) => (array) $row)->all();
                $beforeClosure = $identityRows();
                $this->code('account_identity_required', fn () => app(\App\Services\ServerMachine\Cloud\LinodeFailoverCostClient::class)
                    ->authority(\App\Models\MachineCloudAccount::findOrFail($source['source']->account_id)));
                $changeOnSecondRead = true;
                $responses = [];
                $this->code('deleted_pair_scope_changed', fn () => $recovery->reconcile(...[...$args, true]));
                self::assertSame(1, $grant->fresh()->writer_slot);
                $changeOnSecondRead = false;
                $this->mode = '';
                $responses = [403];
            }
            $this->code('fixture_cloud_error', fn () => $recovery->reconcile(...[...$args, true]));
            $responses = [404, 404, 404, 200];
            $this->code('instance_still_present', fn () => $recovery->reconcile(...[...$args, true]));
            $this->records[$record]['Remark'] = 'another-writer';
            $this->code('deleted_pair_scope_changed', fn () => $recovery->reconcile(...[...$args, true]));
            $this->records[$record] = $original;
            $calls = [];
            self::assertSame('verified', $recovery->reconcile(...$args)['state']);
            self::assertSame([...$ids, ...$ids], $calls);
            self::assertSame(1, $grant->fresh()->writer_slot);
            self::assertSame('awaiting_acceptance', $task->fresh()->status);
            $calls = [];
            self::assertSame('closed', $recovery->reconcile(...[...$args, true])['state']);
            self::assertSame('closed', $recovery->reconcile(...[...$args, true])['state']);
            self::assertSame([...$ids, ...$ids], $calls);
            self::assertNull($grant->fresh()->writer_slot);
            foreach ([$source['source'], $task] as $deleted) {
                $account = \App\Models\MachineCloudAccount::findOrFail($deleted->account_id);
                self::assertNotContains($deleted->fresh()->external_id, app(\App\Services\ServerMachine\Cloud\MachineProvisionLimits::class)->usage($account)['external_ids']);
            }
            if ($legacy) {
                self::assertSame($beforeClosure, $identityRows());
                $sourceTask = $source['source']->fresh();
                $account = \App\Models\MachineCloudAccount::findOrFail($sourceTask->account_id);
                $savedReceipt = $grant->refresh()->closure_receipt;
                $sourcePin = app($admission)->sourceForMember(Member::query()->sole());
                $recheck = fn () => $recovery->recheckSource($account, $sourceTask, $sourcePin);
                $noAuthority = $savedReceipt;
                unset($noAuthority['authority']);
                $grant->fill(['closure_receipt' => $noAuthority])->save();
                $this->code('deleted_pair_scope_changed', $recheck);
                $noAuthority['origin'] = 'managed_pair_absent_v1';
                $grant->fill(['closure_receipt' => $noAuthority])->save();
                $this->code('account_identity_required', $recheck);
                $grant->fill(['closure_receipt' => $savedReceipt])->save();
                self::assertSame([...$ids, ...$ids], $calls);
            }
            self::assertSame('released', Attempt::query()->sole()->status);
            self::assertSame('cancelled', $task->fresh()->status);
            self::assertSame(2, MachineOwnedInstance::query()->where('status', 'absent')->count());
            self::assertSame($original, $this->records[$record]);
            self::assertCount(1, $this->posts);
            self::assertSame(0, $this->candidateDeletes);
            self::assertSame(0, $this->dnsWrites);
            Carbon::setTestNow();
            $this->operatorConsumer(true);
            Task::query()->whereKey($task->id)->update(['created_at' => time() - 86400]);
            $view = $preview();
            self::assertNull($view['blocker'], json_encode($view));
            self::assertNotEmpty($view['confirmation']);
            self::assertSame(1, Execution::query()->count());
            $evidence = $source['source']->fresh()->evidence;
            $source['source']->refresh()->fill(['evidence' => []])->save();
            self::assertNotNull($preview()['blocker']);
            $source['source']->fill(['evidence' => $evidence])->save();
            app()->forgetInstance(LinodeClient::class);
            foreach ($ids as $id) unset($this->remote[(int) $id]);
            $view = $preview();
            $again = $operator->start($service['id'], $view['confirmation'], $admin);
            self::assertSame($again, $operator->start($service['id'], $view['confirmation'], $admin));
            if ($reappears) {
                $this->remote[(int) $ids[0]] = ['id' => (int) $ids[0], 'status' => 'running', 'created' => '2020-01-01T00:00:00',
                    'ipv4' => [$source['sourceIp']], 'label' => 'external', 'backups' => ['enabled' => false]];
            }
            if ($changedAccount) $this->mode = 'changed_account';
            Bus::dispatched(MachineFailoverOperatorRunJob::class)->last()->handle($this->runner());
            if ($reappears || $changedAccount) {
                self::assertCount(1, $this->posts);
                self::assertSame(0, $this->dnsWrites);
                self::assertSame(0, $this->candidateDeletes);
                return;
            }
            self::assertCount(2, $this->posts, json_encode(Member::query()->orderByDesc('id')->first()->only(['phase','reason'])));
            self::assertSame(0, $this->dnsWrites);
            $nextMember = Member::query()->where('execution_id', $again['execution_id'])->sole();
            $newTask = Task::query()->findOrFail(Attempt::query()->where('execution_member_id', $nextMember->id)->sole()->task_id);
            self::assertNotSame($task->external_id, $newTask->external_id);
            self::assertTrue(app(MachineProvisionService::class)->callback($newTask->id, $newTask->installation_id, $this->callbackSecret($newTask), 'succeeded'));
            $newTask->refresh()->fill(['dispatched_at' => time() - 15])->save();
            $newRun = ['id' => $again['execution_id']];
            foreach ([1, 2, 3] as $i) $this->report($source, $newTask, $newTask->public_ips[0], $i === 3, time() - 8 + $i, true, uptime: 100 + $i);
            for ($i = 0; $i < 12 && ($newRun['status'] ?? 'running') === 'running'; $i++) $newRun = $this->operatorTick($newRun);
            self::assertSame('completed', $newRun['status'], json_encode($newRun));
            self::assertSame(array_replace($original, ['Value' => $newTask->public_ips[0]]), $this->records[$record]);
            self::assertSame(1, $this->dnsWrites);
            self::assertSame(0, $this->candidateDeletes);
        } finally {
            \Illuminate\Support\Sleep::fake(false);
            Carbon::setTestNow();
        }
    }

    public function test_planned_operator_busy_before_entry_can_recheck_and_submit_once(): void
    {
        [$service, , $op, $member] = $this->plannedOperator();
        $this->handoverSchema();
        $this->enrollManualRecord($service, $op, $member);
        $id = $service['id']; $admin = $this->admin->id;
        $preview = fn () => $op->preview($id, $service['revision'], $admin, $member);
        $first = $preview();
        $request = \Illuminate\Http\Request::create('/synthetic', 'POST', [
            'service_id' => $id, 'confirmation' => $first['confirmation'], 'confirmed' => true,
        ]);
        $request->setUserResolver(fn () => $this->admin);
        $lock = Cache::lock('machine-failover:write', 120);
        self::assertTrue($lock->get());
        Sleep::fake(true, true);
        try {
            $response = app(\App\Http\Controllers\V2\Admin\Server\MachineFailoverOperatorController::class)->start($request, $op);
            self::assertSame(409, $response->getStatusCode());
            self::assertSame(['message'=>'operator_start_busy','dispatched'=>false,'request_id'=>$first['request_id']], $response->getData(true));
            self::assertSame(0, Execution::count());
            self::assertSame(0, Grant::count());
            self::assertNull($op->receipt($id, $first['request_id'], $admin)['execution_id']);
            self::assertTrue($lock->isOwnedByCurrentProcess());
            $next = $preview();
            self::assertNotSame($first['request_id'], $next['request_id']);
            $releaseAt = now()->addSeconds(3);
            Sleep::whenFakingSleep(function () use ($releaseAt, $lock) {
                if (now()->gte($releaseAt)) $lock->release();
            });
            $accepted = $op->start($id, $next['confirmation'], $admin);
            self::assertNotEmpty($accepted['execution_id']);
            self::assertSame($accepted, $op->start($id, $next['confirmation'], $admin));
            self::assertSame(1, Execution::count());
            self::assertSame(1, Grant::count());
            self::assertCount(0, $this->posts);
            self::assertSame(0, $this->dnsWrites);
        } finally {
            $lock->release();
            Sleep::fake(false);
            Carbon::setTestNow();
        }
    }

    public function test_planned_operator_recovers_committed_receipt_after_enrollment_timeout(): void
    {
        [$service, , $op, $member] = $this->plannedOperator();
        $this->handoverSchema();
        $this->enrollManualRecord($service, $op, $member);
        $id = $service['id']; $admin = $this->admin->id;
        $view = $op->preview($id, $service['revision'], $admin, $member);
        $runner = \App\Services\ServerMachine\Cloud\MachineFailoverRunner::class;
        $mock = $this->createPartialMock($runner, ['enroll']);
        $mock->expects(self::once())->method('enroll')->willThrowException(new \Illuminate\Contracts\Cache\LockTimeoutException());
        app()->instance($runner, $mock);
        $accepted = $op->start($id, $view['confirmation'], $admin);
        self::assertSame(Execution::sole()->id, $accepted['execution_id']);
        self::assertSame($accepted, $op->receipt($id, $view['request_id'], $admin));
        self::assertSame($accepted, $op->start($id, $view['confirmation'], $admin));
        self::assertSame(1, Grant::count());
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);
    }

    public function test_manual_start_rechecks_expiry_and_never_retries_the_critical_section(): void
    {
        $registry = app(MachineFailoverServiceRegistry::class);
        $lock = Cache::lock('machine-failover:write', 120);
        self::assertTrue($lock->get());
        Sleep::fake(true, true);
        try {
            $expires = now()->timestamp + 3;
            Sleep::whenFakingSleep(function () use ($expires, $lock) {
                Carbon::setTestNow(Carbon::createFromTimestampUTC($expires));
                $lock->release();
            });
            $this->code('operator_confirmation_expired', fn () => $registry->lockedStart($expires, fn () => self::fail('expired start')));
            $calls = 0;
            try {
                $registry->lockedStart($expires + 10, function () use (&$calls) {
                    ++$calls;
                    throw new \Illuminate\Contracts\Cache\LockTimeoutException();
                });
                self::fail('nested timeout was swallowed');
            } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                self::assertSame(1, $calls);
            }
            self::assertTrue($registry->locked(fn () => true));
        } finally {
            $lock->release();
            Sleep::fake(false);
            Carbon::setTestNow();
        }
    }

    public function test_managed_operator_reuses_one_enrollment_after_limit_changes_but_never_reuses_a_confirmation(): void
    {
        [$service, $source, $op, $member] = $this->plannedOperator();
        $this->handoverSchema();
        [$key, $original] = $this->enrollManualRecord($service, $op, $member);
        $id = $service['id']; $admin = $this->admin->id;
        $preview = fn () => $op->preview($id, $service['revision'], $admin, $member);
        $old = ManagedRecord::query()->sole();
        $first = $op->start($id, $preview()['confirmation'], $admin);
        $firstGrant = Grant::query()->sole();
        $view = $this->runner()->view(Execution::query()->findOrFail($first['execution_id']));
        $this->runner()->stop($first['execution_id'], $view['revision'], str_repeat('5', 32), $admin);
        $oldPreview = $preview();
        $p = $source['policy']->fresh();
        $input = $p->only(['name', 'machine_id', 'provider', 'credential_group_id', 'catalog_fingerprint', 'region', 'size', 'image', 'failure_threshold', 'stale_after_seconds',
            'dns_credential_id', 'dns_hostname', 'isolation_confirmed']);
        app(\App\Services\ServerMachine\Cloud\MachineFailoverPolicyService::class)->save($input + ['id' => $p->id,
            'expected_revision' => $p->revision, 'daily_limit' => 8, 'cooldown_seconds' => 900], $admin);
        $p->refresh();
        self::assertSame($p->revision, MachineOwnedInstance::query()->where('active_policy_id', $p->id)->sole()->policy_revision);
        $this->sourceReport($source, true);
        $this->code('operator_scope_changed', fn () => $op->start($id, $oldPreview['confirmation'], $admin));
        $ready = $preview();
        self::assertNull($ready['blocker'], json_encode($ready));
        self::assertSame(1, ManagedRecord::query()->count()); self::assertSame(1, Grant::query()->count());
        $this->code('managed_dns_scope_changed', fn () => app(\App\Services\ServerMachine\Cloud\MachineFailoverManagedDns::class)
            ->assertCurrent($old, app(MachineFailoverServiceRegistry::class)->snapshot($id, $service['revision']), $admin, $member, initiating: true));
        $this->records[$key]['Remark'] = 'changed';
        self::assertSame('managed_dns_identity_changed', $preview()['blocker']);
        $this->records[$key] = $original;
        $p->fill(['failure_threshold' => $p->failure_threshold + 1])->save();
        self::assertSame('managed_dns_scope_changed', $preview()['blocker']);
        $p->fill(['failure_threshold' => $p->failure_threshold - 1])->save();
        $accepted = $op->start($id, $ready['confirmation'], $admin);
        self::assertSame($accepted, $op->start($id, $ready['confirmation'], $admin));
        $next = ManagedRecord::query()->where('active_service_id', $id)->sole();
        self::assertSame($old->id, $next->payload['previous_binding']);
        self::assertNull($old->fresh()->active_service_id);
        self::assertSame($old->payload['pin'], $next->payload['pin']);
        self::assertSame($old->payload['stop_receipt']['manual_attestation_sha256'], $next->payload['stop_receipt']['manual_attestation_sha256']);
        $grant = Grant::query()->where('execution_id', $accepted['execution_id'])->sole();
        self::assertSame($next->context_hash, $grant->context_hash);
        self::assertSame($next->id, $grant->stop_receipt['managed_record_id']);
        self::assertSame($old->id, app(\App\Services\ServerMachine\Cloud\MachineFailoverManagedDns::class)->forGrant($firstGrant->fresh())->id);
        $this->code('run_active', fn () => app(\App\Services\ServerMachine\Cloud\MachineFailoverPolicyService::class)
            ->save($input + ['id' => $p->id, 'expected_revision' => $p->revision, 'daily_limit' => 6, 'cooldown_seconds' => 950], $admin));
        self::assertSame(8, $p->fresh()->daily_limit);
        Bus::assertDispatchedTimes(MachineFailoverOperatorRunJob::class, 2);
        self::assertCount(0, $this->posts); self::assertSame(0, $this->dnsWrites);
    }

    public function test_replacing_member_size_preserves_existing_a_and_invalidates_old_confirmation(): void
    {
        [$service, $source, $op, $member] = $this->plannedOperator();
        $this->handoverSchema();
        [$key, $original] = $this->enrollManualRecord($service, $op, $member);
        $admin = $this->admin->id; $id = $service['id']; $revision = $service['revision'];
        $before = $op->preview($id, $revision, $admin, $member);
        $p = $source['policy']->fresh();
        $pool = app(\App\Services\ServerMachine\Cloud\MachineFailoverCredentials::class)->pool($p->credential_group_id, $p->provider);
        $cacheKey = 'machine-cloud:catalog:v2:' . $pool['fingerprint'];
        $catalog = Cache::get($cacheKey);
        $catalog['sizes'][] = ['id' => 'g6-standard-2', 'regions' => [$p->region], 'disk_gib' => 80];
        Cache::put($cacheKey, $catalog, 600);
        $input = $p->only(['name', 'machine_id', 'provider', 'credential_group_id', 'catalog_fingerprint', 'region', 'image',
            'failure_threshold', 'stale_after_seconds', 'dns_credential_id', 'dns_hostname', 'isolation_confirmed', 'daily_limit', 'cooldown_seconds']);
        app(\App\Services\ServerMachine\Cloud\MachineFailoverPolicyService::class)->save($input + ['id' => $p->id,
            'expected_revision' => $p->revision, 'size' => 'g6-standard-2',
            'member_template' => ['service_id' => $id, 'member_id' => $member, 'revision' => $revision]], $admin);
        self::assertSame($original, $this->records[$key]);
        $this->code('config_changed', fn () => $op->start($id, $before['confirmation'], $admin));
        $this->sourceReport($source, true);
        $after = $op->preview($id, $revision + 1, $admin, $member);
        self::assertNull($after['blocker'], json_encode($after));
        self::assertNotSame($before['confirmation'], $after['confirmation']);
        self::assertSame(1, ManagedRecord::query()->count()); self::assertSame(0, Grant::query()->count());
        self::assertCount(0, $this->posts); self::assertSame(0, $this->dnsWrites);
    }

    public function test_managed_operator_legacy_binding_needs_exact_evidence_before_a_settings_edit(): void
    {
        [$service, , $op, $member] = $this->plannedOperator();
        $this->handoverSchema();
        $this->enrollManualRecord($service, $op, $member);
        $binding = ManagedRecord::query()->sole();
        $payload = $binding->payload;
        unset($payload['settings_scope']);
        $binding->fill(['payload' => $payload])->save();
        $registry = app(MachineFailoverServiceRegistry::class);
        $input = ['id' => $service['id'], 'expected_revision' => $service['revision'], 'name' => $service['name'], 'max_parallel' => 1,
            'attempt_limit' => 3, 'members' => [array_intersect_key($service['members'][0], array_flip(['policy_id','policy_revision','priority','enabled','name']))]];
        $view = $registry->save($input, $this->admin->id);
        self::assertArrayHasKey('settings_scope', $binding->fresh()->payload);
        $preview = fn () => $op->preview($service['id'], $view['revision'], $this->admin->id, $member);
        self::assertNull($preview()['blocker']);
        $binding->fresh()->fill(['payload' => $payload])->save();
        self::assertSame('managed_dns_scope_changed', $preview()['blocker']);
        self::assertSame(0, Grant::query()->count());
    }

    #[DataProvider('managedEnrollmentCases')]
    public function test_managed_planned_operator_holds_unknown_create_and_blocks_new_work(bool $manual): void
    {
        $this->fixtures[0]['policy']->fill(['daily_limit' => 1])->save();
        $this->fixtures[0]['source']->fill(['created_at' => time() - 3600])->save();
        [$service, , $operator, $member] = $this->plannedOperator();
        $this->handoverSchema();
        if ($manual) $this->enrollManualRecord($service, $operator, $member);
        else $this->managedRecord($service);
        $preview = fn () => $operator->preview($service['id'], $service['revision'], $this->admin->id, $member);
        $ready = $preview();
        self::assertNull($ready['blocker'], json_encode($ready));
        $this->mode = 'unknown_absent';
        $run = $operator->start($service['id'], $ready['confirmation'], $this->admin->id);
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->first()->handle($this->runner());
        self::assertCount(1, $this->posts);
        self::assertSame('outcome_unknown', $this->task()->status);
        $view = $this->runner()->view(Execution::query()->findOrFail($run['execution_id']));
        $this->runner()->stop($run['execution_id'], $view['revision'], str_repeat('8', 32), $this->admin->id);
        self::assertSame(1, Grant::query()->sole()->writer_slot);
        self::assertNull($preview()['confirmation']);
        self::assertCount(1, $this->posts);
        self::assertSame(0, $this->dnsWrites);
        self::assertSame(0, $this->candidateDeletes);
        $grant = Grant::query()->sole();
        $policy = $this->operatorPolicy($service);
        $this->operatorControl($policy, 'revoke', ['grant_id' => $grant->id]);
        $scope = $this->operatorControl($policy, 'closure-scope', ['grant_id' => $grant->id])['scope'];
        self::assertSame(ManagedRecord::query()->sole()->id, $scope['managed_record_id']);
        self::assertNotEmpty($scope['operations']);
        self::assertSame(1, $grant->fresh()->writer_slot);
        if ($manual) {
            self::assertArrayHasKey('manual_attestation_sha256', $scope);
            self::assertArrayNotHasKey('legacy_fence_sha256', $scope);
            $input = ['grant_id' => $grant->id, 'proof' => HandoverEvidenceFixture::close($scope)];
            $this->code('handover_authority_changed', fn () => $this->operatorControl($policy, 'close', $input));
            $policy['old_writer'] = 'manual';
            self::assertSame(['released' => true], $this->operatorControl($policy, 'close', $input));
        }
    }

    public function test_managed_planned_operator_can_start_again_after_an_undispatched_stop(): void
    {
        [$service, , $operator, $member] = $this->plannedOperator();
        $this->handoverSchema();
        $this->managedRecord($service);
        $preview = fn () => $operator->preview($service['id'], $service['revision'], $this->admin->id, $member);
        $start = fn (array $scope) => $operator->start($service['id'], $scope['confirmation'], $this->admin->id);
        $first = $preview();
        $run = $start($first);
        $view = $this->runner()->view(Execution::query()->findOrFail($run['execution_id']));
        $this->runner()->stop($run['execution_id'], $view['revision'], str_repeat('5', 32), $this->admin->id);
        $released = Grant::query()->sole();
        self::assertNull($released->writer_slot);
        self::assertSame('not_dispatched', $released->closure_receipt['result']);
        self::assertSame($run['execution_id'], $start($first)['execution_id']);
        $ready = $preview();
        self::assertNull($ready['blocker'], json_encode($ready));
        $next = $start($ready);
        self::assertNotSame($run['execution_id'], $next['execution_id']);
        self::assertSame(2, Grant::query()->count());
        self::assertSame($next['execution_id'], Grant::query()->whereNotNull('writer_slot')->sole()->execution_id);
        self::assertSame(1, ManagedRecord::query()->count());
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);
    }

    public static function preCreateFailureStages(): array { return [[false], [true]]; }

    #[DataProvider('preCreateFailureStages')]
    public function test_planned_preflight_and_worker_share_catalog_failure_and_never_create_without_it(bool $hasTask): void
    {
        [$service, $source, $operator, $member] = $this->plannedOperator();
        $this->handoverSchema();
        $this->enrollManualRecord($service, $operator, $member);
        $admin = $this->admin->id;
        $preview = fn () => $operator->preview($service['id'], $service['revision'], $admin, $member);
        $policy = $source['policy'];
        $pool = app(\App\Services\ServerMachine\Cloud\MachineFailoverCredentials::class)->pool($policy->credential_group_id, $policy->provider);
        $key = 'machine-cloud:catalog:v2:' . $pool['fingerprint'];
        Cache::forget($key);
        $this->mode = 'catalog_unavailable';
        $blocked = $preview();
        self::assertSame(['provider_unavailable'], $blocked['blockers'] ?? null, json_encode($blocked));
        self::assertNull($blocked['confirmation']);
        self::assertFalse(Cache::has($key));
        self::assertSame(0, Execution::query()->count());
        self::assertSame(0, Grant::query()->count());
        Bus::assertNotDispatched(MachineFailoverOperatorRunJob::class);

        $this->mode = 'success';
        $ready = $preview();
        self::assertNull($ready['blocker'], json_encode($ready));
        self::assertNotNull($ready['confirmation']);
        self::assertFalse(Cache::has($key), 'The browser check must not publish a cloud catalog.');
        $accepted = $operator->start($service['id'], $ready['confirmation'], $admin);
        $catalogFails = function () use ($key) {
            Cache::forget($key);
            $this->mode = 'catalog_unavailable';
        };
        if ($hasTask) $this->duringPreflight = $catalogFails;
        else $catalogFails(); // The worker need not share the Web container's catalog cache.
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->sole()->handle($this->runner());
        $m = Member::query()->sole();
        self::assertSame('replacement_guard_failed', $m->reason,
            json_encode([$m->phase, Execution::query()->sole()->status, Attempt::query()->pluck('status'), count($this->posts)]));
        $attempt = Attempt::query()->sole();
        if ($hasTask) {
            $task = Task::query()->findOrFail($attempt->task_id);
            self::assertNull($task->dispatched_at);
            self::assertSame(['provider_unavailable'], $task->evidence['replacement_diagnostic']['failed_fields'] ?? null);
        } else {
            self::assertSame('released', $attempt->status);
            self::assertNull($attempt->task_id);
            self::assertSame(['provider_unavailable'], $m->payload['replacement_diagnostic']['failed_fields'] ?? null);
        }
        self::assertNull(Grant::query()->sole()->writer_slot);
        $this->mode = 'success';
        $budget = \App\Services\ServerMachine\Cloud\MachineFailoverBudget::class;
        app()->forgetInstance($budget);
        $report = app($budget)->report($accepted['execution_id'], $admin);
        $row = $hasTask ? $report['members'][0]['attempts'][0] : $report['members'][0];
        self::assertSame('provider_unavailable', $row[$hasTask ? 'task_reason' : 'reason']);
        self::assertSame(['provider_unavailable'], $row['replacement_diagnostic']['failed_fields'] ?? null);
        self::assertStringNotContainsString('private-provider-details', json_encode($report));
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);
    }

    public function test_incomplete_dns_runtime_blocks_preview_and_an_existing_confirmation_before_dispatch(): void
    {
        [$service, , $operator, $member] = $this->plannedOperator();
        $this->handoverSchema();
        $this->enrollManualRecord($service, $operator, $member);
        $admin = $this->admin->id;
        $preview = fn () => $operator->preview($service['id'], $service['revision'], $admin, $member);
        $token = $preview()['confirmation'];
        self::assertIsString($token);
        app()->bind(\App\Services\ServerMachine\Cloud\MachineUsdo1SingleAExecution::class,
            static fn () => throw new \RuntimeException('private-deployment-details'));
        $view = $preview();
        self::assertSame('operator_dns_runtime_incomplete', $view['blocker']);
        self::assertNull($view['confirmation']);
        self::assertStringNotContainsString('private-deployment-details', json_encode($view));
        $this->code('operator_dns_runtime_incomplete', fn () => $operator->start($service['id'], $token, $admin));
        self::assertSame(0, Grant::query()->count());
        self::assertSame(0, Execution::query()->count());
        Bus::assertNotDispatched(MachineFailoverOperatorRunJob::class);
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);
    }

    public function test_managed_operator_releases_provably_unused_reservation_after_bootstrap_failure(): void
    {
        [$service, $source, $operator, $member] = $this->plannedOperator();
        $this->handoverSchema();
        $this->enrollManualRecord($service, $operator, $member);
        $admin = $this->admin->id;
        $preview = fn () => $operator->preview($service['id'], $service['revision'], $admin, $member);
        $start = fn () => $operator->start($service['id'], $preview()['confirmation'], $admin);
        $start();
        app()->instance(ProvisionBootstrap::class, new class extends ProvisionBootstrap {
            public function build(\App\Models\ServerMachine $machine, string $origin, string $task, string $installation,
                string $secret, ?\App\Services\ServerMachine\Cloud\MachineUsdo1LaunchScope $usdo1 = null, bool $managedFirstInstall = false, ?array $release = null): string
            {
                throw new \App\Services\ServerMachine\Cloud\CloudException('bootstrap_templates_missing');
            }
        });
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->first()->handle($this->runner());
        $memberRow = Member::query()->sole();
        self::assertSame('bootstrap_templates_missing', $memberRow->reason);
        $prior = Attempt::query()->sole();
        self::assertSame('released', $prior->status);
        self::assertNull($prior->task_id);
        self::assertSame('not_dispatched', Grant::query()->sole()->closure_receipt['result']);
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);

        // Simulate the earlier installed version's unlinked but still-reserved row.
        $prior->fill(['status' => 'reserved'])->save();
        app()->forgetInstance(ProvisionBootstrap::class);
        app()->forgetInstance(MachineProvisionService::class);
        $task = $source['source']->fresh();
        $original = $task->request_key;
        $task->fill(['request_key' => hash('sha256', $admin . ':' . $prior->request_id)])->save();
        $this->code('handover_execution_pending', $start);
        self::assertSame('reserved', $prior->fresh()->status);
        self::assertSame(1, Execution::query()->count());
        $task->fill(['request_key' => $original])->save();
        $start();
        self::assertSame('released', $prior->fresh()->status);
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->last()->handle($this->runner());
        self::assertCount(1, $this->posts);
        self::assertNull($prior->fresh()->task_id);
        self::assertSame(0, $this->dnsWrites);
    }

    public function test_default_agent_must_be_unique_active_and_have_both_hashes(): void
    {
        $current = fn () => MachineFailoverAgentRelease::current();
        $other = $this->release->replicate();
        $other->fill(['version'=>'v0.1.1000', 'platform'=>'linux-arm64'])->save();
        self::assertSame($this->release->id, $current()['id']);
        $other->fill(['platform'=>'linux-x86_64'])->save();
        $this->code('release_unavailable', $current);
        $this->release->update(['is_default'=>false]);
        $other->update(['status'=>'disabled']);
        $this->code('release_unavailable', $current);
        $other->update(['status'=>'active', 'sha256'=>'invalid']);
        $this->code('release_unavailable', $current);
        $other->update(['sha256'=>str_repeat('c',64),'binary_sha256'=>null]);
        $this->code('release_unavailable', $current);
    }

    public function test_planned_shared_release_is_selected_at_start_and_not_from_dns_or_later_panel_changes(): void
    {
        [$service, $source, $operator, $member] = $this->plannedOperator();
        $this->handoverSchema();
        $this->enrollManualRecord($service, $operator, $member);
        // A pre-upgrade binding still carries the original signed release. Do not rewrite it.
        $binding = ManagedRecord::query()->sole();
        $legacy = ['release' => $this->release->only(['id', 'component', 'platform', 'version', 'sha256', 'binary_sha256']),
            'authority_sha256' => \App\Services\ServerMachine\Cloud\MachineFailoverHandoverEvidence::hash(
                config('machine_failover.manual_record_enrollment_scopes')[$service['id']])] + $binding->payload;
        $binding->fill(['payload' => $legacy])->save();
        $admin = $this->admin->id;
        $preview = fn () => $operator->preview($service['id'], $service['revision'], $admin, $member);
        $this->release->fill(['is_default' => false])->save();
        self::assertContains('release_unavailable', $preview()['blockers']);
        self::assertCount(0, $this->posts);
        $new = $this->release->replicate();
        $new->fill(['version' => 'v0.1.1000', 'sha256' => str_repeat('c', 64), 'binary_sha256' => str_repeat('d', 64), 'is_default' => true])->save();
        $id = $operator->start($service['id'], $preview()['confirmation'], $admin)['execution_id'];
        $run = Execution::findOrFail($id);
        $pin = $run->payload['release'];
        self::assertSame($new->id, $pin['id']);
        self::assertEquals($pin, Grant::query()->sole()->release);
        self::assertEquals($legacy, $binding->fresh()->payload);
        $new->fill(['is_default' => false])->save();
        $this->release->fill(['is_default' => true])->save();
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->first()->handle($this->runner());
        $task = $this->task();
        self::assertEquals($pin, $task->payload['agent_release']);
        $file = \Symfony\Component\Yaml\Yaml::parse(base64_decode($task->payload['request']['metadata']['user_data']))['write_files'][0];
        $script = gzdecode(base64_decode($file['content']));
        self::assertStringContainsString('--version v0.1.1000 --panel-first-install', $script);
        self::assertStringContainsString('KELI_TASK_ARCHIVE_SHA256='.$new->sha256, $script);
        self::assertStringContainsString('KELI_TASK_BINARY_SHA256='.$new->binary_sha256, $script);
        $next = $task->installation_id;
        self::assertTrue(app(MachineProvisionService::class)->callback($task->id, $next, $this->callbackSecret($task), 'succeeded'));
        $pair = MachineFailoverReportPair::current($source['machine']->fresh());
        self::assertNotNull($pair);
        $row = fn ($v, $h) => [$next => ['installation_id' => $next, 'at' => $task->dispatched_at + 1,
            'ips' => [['ip' => $task->public_ips[0], 'observed' => false]],
            'runtime' => ['version' => $v, 'binary_sha256' => $h, 'configured_nodes' => []]]];
        $good = $row($new->version, $new->binary_sha256);
        self::assertSame($good, $pair->reports($good));
        self::assertSame([], $pair->reports($row($new->version, $this->release->binary_sha256)));
        self::assertSame([], $pair->reports($row($this->release->version, $new->binary_sha256)));
        $pending = fn ($rows) => \App\Services\ServerMachine\Cloud\MachineFailoverPendingReportPair::candidateReport($task, $task->public_ips[0], $rows);
        self::assertSame($good, $pending($good));
        self::assertSame([], $pending($row($this->release->version, $this->release->binary_sha256)));
        $new->fill(['sha256' => str_repeat('f', 64)])->save();
        self::assertSame([], $pending($good));
        $this->code('release_changed', fn () => \App\Services\ServerMachine\Cloud\MachineFailoverAgentRelease::checked($pin));
        self::assertCount(1, $this->posts);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_planned_shared_expired_candidate_is_identity_only_during_and_after_stop(bool $review): void
    {
        [$source, $machine, $task, $run] = $this->plannedOverlapFixture($review);
        $peer = $this->addOverlapPeer($source, $run);
        DB::table(MachineFailoverServiceAuto::TABLE)->insert(['service_id' => $run->service_id, 'enabled' => true,
            'generation' => 1, 'service_revision' => $run->service_revision, 'admin_id' => $this->admin->id, 'changed_at' => time()-60]);
        $redis = $this->overlapRedis();
        $primary = MachineOwnedInstance::where('task_id', $source['source']->id)->sole();
        $ids = [$primary->installation_id, $peer->installation_id, $task->installation_id];
        if ($review) {
            $step = Member::where('execution_id', $run->id)->sole();
            $attempt = Attempt::findOrFail($step->attempt_id);
            $journal = ['state'=>'observing', 'failures'=>2, 'threshold'=>2, 'source_ip'=>$task->public_ips[0]];
            $attempt->fill(['status'=>'dispatched', 'payload'=>['candidate_retry'=>$journal]+$attempt->payload])->save();
            $task->fill(['status'=>'waiting_ipv4_probe'])->save();
            $step->fill(['phase'=>'needs_review','reason'=>'provider_unavailable'])->save();
            $run->fill(['status'=>'needs_review'])->save();
            Runtime::whereKey($run->id)->update(['state'=>'finished','ticket_hash'=>null,'lease_until'=>null]);
        } else {
            // An already dispatched task predates the new per-task snapshot.
            $payload = $task->payload;
            unset($payload['agent_release']);
            $task->fill(['payload' => $payload])->save();
            $run->fill(['deadline_at' => time()])->save();
            Grant::query()->where('execution_id', $run->id)->update(['expires_at' => time()]);
        }
        $check = function () use ($machine, $redis, $ids, $primary, $peer, $task) {
            MachineFailoverReportConflict::observe($redis, $machine->id, 180, $ids);
            self::assertSame($ids, MachineFailoverReportConflict::pair($redis, $machine->id));
            self::assertNull(MachineFailoverReportPair::current($machine));
            $rows = [];
            foreach ([$primary, $peer, $task] as $i) {
                $id = $i->installation_id;
                $row = ['installation_id' => $id, 'at' => time()+1, 'ips' => [['ip' => $i->ip ?? $task->public_ips[0], 'observed' => false]],
                    'runtime' => ['version' => $peer->version, 'binary_sha256' => $peer->binary_sha256, 'configured_nodes' => []]];
                $rows = MachineFailoverReportConflict::mergeReports($redis, $machine, $rows, fn () => [$id => $row], $id);
            }
            self::assertSame(array_slice($ids, 0, 2), array_keys($rows));
            $read = fn () => MachineFailoverReportConflict::workerReports($redis, $machine, fn () => $rows);
            foreach ([$primary, $peer] as $i) {
                self::assertSame([$i->installation_id], array_keys(MachineFailoverAcceptedReports::forMonitoring($i->policy_id, $read)));
            }
            self::assertSame([], $read());
        };
        $check();
        if ($review) {
            $run->fill(['deadline_at'=>time()])->save();
            Grant::where('execution_id',$run->id)->update(['expires_at'=>time()]);
            $check();
            self::assertNotNull(Grant::where('execution_id',$run->id)->sole()->writer_slot);
            self::assertFalse(MachineFailoverAcceptedReports::recognized($machine, [...$ids, str_repeat('8', 32)]));
            $step->fill(['reason'=>'ownership_mismatch'])->save();
            self::assertFalse(MachineFailoverAcceptedReports::recognized($machine, $ids));
            $step->fill(['reason'=>'provider_unavailable'])->save();
            $attempt->fill(['payload'=>['candidate_retry'=>$journal+['delete_dispatched_at'=>time()]]+$attempt->payload])->save();
            self::assertFalse(MachineFailoverAcceptedReports::recognized($machine, $ids));
            self::assertCount(1, $this->posts);
            self::assertSame(0, $this->candidateDeletes);
            return;
        }
        $lock = \Illuminate\Support\Facades\Cache::lock('machine-native:run:' . $run->id, 120);
        self::assertTrue($lock->get());
        try {
            self::assertSame(0, $this->runner()->advanceOperator()['stopped']);
            $check();
        } finally {
            $lock->release();
        }
        self::assertSame(1, $this->runner()->advanceOperator()['stopped']);
        self::assertSame('native_stop_requested', $task->fresh()->reason);
        $check();
        self::assertFalse(MachineFailoverAcceptedReports::recognized($machine, [...$ids, str_repeat('8', 32)]));
        $task->fill(['public_ips' => [$peer->ip]])->save();
        self::assertFalse(MachineFailoverAcceptedReports::recognized($machine, $ids));
        self::assertCount(1, $this->posts);
    }

    public function test_123_upgrade_keeps_1231_and_the_in_flight_candidate_on_their_own_release(): void
    {
        $this->release->update(['version'=>'v0.1.392']);
        MachineOwnedInstance::query()->sole()->update(['version'=>$this->release->version]);
        [$source, $machine, $candidate, $run] = $this->plannedOverlapFixture();
        $peer = $this->addOverlapPeer($source, $run);
        $owner = MachineOwnedInstance::where('task_id', $source['source']->id)->sole();
        $policy = $source['policy']->fresh();
        $admission = app(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class);
        $pin = $admission->sourcePin($policy, $owner);
        $peerBefore = $peer->fresh()->getAttributes();
        $candidateBefore = $candidate->fresh()->payload['agent_release'];
        $initial = $this->release;
        $next = $initial->replicate();
        $next->fill(['version'=>'v0.1.396','sha256'=>str_repeat('c',64),'binary_sha256'=>str_repeat('d',64),
            'is_default'=>false,'status'=>'disabled'])->save();
        $runtime = ['version'=>$next->version,'binary_sha256'=>$next->binary_sha256,'observation_session'=>str_repeat('f',32)];
        $report = fn ($id, $ip, $override = []) => MachineFailoverAgentRelease::observeUpgrade(
            $machine, $id, ['public_ipv4'=>$ip], $override + $runtime);
        $report($owner->installation_id, $owner->ip);
        self::assertSame($initial->id, $owner->fresh()->release_id);
        $next->update(['status'=>'active']);
        $report($owner->installation_id, $peer->ip);
        $report($peer->installation_id, $owner->ip);
        $report($owner->installation_id, $owner->ip, ['binary_sha256'=>$initial->binary_sha256]);
        $report($owner->installation_id, $owner->ip, ['version'=>'v0.1.397']);
        $report($candidate->installation_id, $candidate->public_ips[0]);
        self::assertSame($initial->id, $owner->fresh()->release_id);
        self::assertSame($peerBefore, $peer->fresh()->getAttributes());
        self::assertSame($candidateBefore, $candidate->fresh()->payload['agent_release']);

        Cache::put('machine_installations:'.$machine->id, [$peer->installation_id=>time()], 180);
        $request = \Illuminate\Http\Request::create('/status', 'POST', [
            'machine_id'=>$machine->id, 'token'=>$machine->token,
            'status'=>['ip'=>['public_ipv4'=>$owner->ip], 'version'=>$next->version,
                'runtime'=>['binary_sha256'=>$next->binary_sha256, 'node_statuses'=>[],
                    'observation'=>['schema'=>1,'session'=>$runtime['observation_session'],'pid'=>11,'started_at'=>time()-40,'uptime_seconds'=>40]]],
        ]);
        $request->headers->set('X-Keli-Instance-Id', $owner->installation_id);
        $response = app(\App\Http\Controllers\V2\Server\MachineController::class)->status($request);
        self::assertTrue($response->getData(true)['identity_conflict']);
        $owner->refresh();
        self::assertSame($next->id, $owner->release_id);
        self::assertSame($next->binary_sha256, $owner->binary_sha256);
        self::assertSame($next->version, $owner->version);
        self::assertSame($pin, $admission->sourcePin($policy, $owner));
        self::assertNotNull($admission->acceptedReportSince(
            \App\Models\MachineFailoverMember::where('policy_id',$policy->id)->sole(), $owner, $source['source']->fresh()));
        $registered = $owner->getAttributes();
        $report($owner->installation_id, $owner->ip);
        $report($owner->installation_id, $owner->ip, $initial->only(['version','binary_sha256']));
        self::assertSame($registered, $owner->fresh()->getAttributes());
        DB::table(MachineFailoverServiceAuto::TABLE)->insert(['service_id'=>$run->service_id,'enabled'=>true,
            'generation'=>1,'service_revision'=>$run->service_revision,'admin_id'=>$this->admin->id,'changed_at'=>time()-60]);
        $ids = [$owner->installation_id, $peer->installation_id, $candidate->installation_id];
        $redis = $this->overlapRedis();
        MachineFailoverReportConflict::observe($redis, $machine->id, 180, $ids);
        $rows = [];
        foreach ([$owner,$peer] as $i) {
            $id = $i->installation_id;
            $row = ['installation_id'=>$id,'at'=>time(),'ips'=>[['ip'=>$i->ip,'observed'=>false]],
                'runtime'=>$i->only(['version','binary_sha256'])];
            $rows = MachineFailoverReportConflict::mergeReports($redis,$machine,$rows,fn () => [$id=>$row],$id);
            self::assertSame([$id=>$row], MachineFailoverAcceptedReports::forMonitoring($i->policy_id,
                fn () => MachineFailoverReportConflict::workerReports($redis,$machine,fn () => $rows)));
        }
        self::assertSame($peerBefore, $peer->fresh()->getAttributes());
        self::assertSame($candidateBefore, $candidate->fresh()->payload['agent_release']);
        self::assertSame(0, $this->dnsWrites);
        self::assertCount(1, $this->posts);
    }

    public function test_shared_monitoring_keeps_both_sources_after_confirmed_candidate_release(): void
    {
        [$source, $machine, $task, $run] = $this->plannedOverlapFixture();
        $admin = $this->admin->id;
        $this->runner()->stop($run->id, $this->runner()->view($run->fresh())['revision'], str_repeat('6', 32), $admin);
        $grant = Grant::where('execution_id', $run->id)->sole();
        app(MachineFailoverHandover::class)->revoke($grant->id, $admin);
        $cleanup = app(MachineFailoverStoppedCandidateCleanup::class);
        $advance = fn () => $cleanup->advance($run->id, $task->external_id, $admin);
        $this->mode = 'success';
        Carbon::setTestNow(now());
        try {
            self::assertSame(0, $advance()['absence_reads']);
            Carbon::setTestNow(now()->addSeconds(10));
            self::assertSame(1, $advance()['absence_reads']);
            Carbon::setTestNow(now()->addSeconds(10));
            self::assertSame('closed', $advance()['state']);
        } finally {
            Carbon::setTestNow();
        }
        $task->refresh();
        $grant->refresh();
        $run->refresh();
        $peer = $this->addOverlapPeer($source, $run);
        DB::table(MachineFailoverServiceAuto::TABLE)->insert(['service_id' => $run->service_id, 'enabled' => true,
            'generation' => 1, 'service_revision' => $run->service_revision, 'admin_id' => $admin, 'changed_at' => time()-60]);
        $primary = MachineOwnedInstance::where('task_id', $source['source']->id)->sole();
        $ids = [$primary->installation_id, $peer->installation_id, $task->installation_id];
        $redis = $this->overlapRedis();
        $this->retryClock = new class extends \App\Services\ServerMachine\Cloud\MachineCandidateRetry {
            public int $at;
            protected function clock(): int { return $this->at; }
        };
        $this->retryClock->at = $task->finished_at;
        app()->instance(\App\Services\ServerMachine\Cloud\MachineCandidateRetry::class, $this->retryClock);
        $step = Member::where('execution_id', $run->id)->sole();
        $attempt = Attempt::findOrFail($step->attempt_id);
        foreach (['stopped', 'needs_review'] as $state) {
            if ($state === 'needs_review') {
                // Recovery preserves the original review outcome and releases the same writer slot.
                $run->fill(['status' => $state])->save();
                $step->fill(['phase' => $state, 'reason' => 'provider_unavailable'])->save();
                Runtime::whereKey($run->id)->update(['state' => 'finished', 'stop_requested_at' => null]);
            }
            MachineFailoverReportConflict::observe($redis, $machine->id, 180, $ids);
            self::assertSame($ids, MachineFailoverReportConflict::pair($redis, $machine->id));
            $rows = [];
            foreach ([$primary,$peer,$task] as $i) {
                $id = $i->installation_id;
                $row = ['installation_id' => $id, 'at' => time()+1, 'ips' => [['ip' => $i->ip ?? $task->public_ips[0], 'observed' => false]],
                    'runtime' => ['version' => $peer->version, 'binary_sha256' => $peer->binary_sha256, 'configured_nodes' => []]];
                $rows = MachineFailoverReportConflict::mergeReports($redis, $machine, $rows, fn () => [$id => $row], $id);
            }
            self::assertSame(array_slice($ids, 0, 2), array_keys($rows));
            $read = fn () => MachineFailoverReportConflict::workerReports($redis, $machine, fn () => $rows);
            foreach ([$primary,$peer] as $i) {
                self::assertSame([$i->installation_id], array_keys(MachineFailoverAcceptedReports::forMonitoring($i->policy_id, $read)));
            }
            self::assertSame([], $read());
        }
        $recognized = fn () => MachineFailoverAcceptedReports::recognized($machine, $ids);
        $unknown = [...$ids, str_repeat('8', 32)];
        self::assertFalse(MachineFailoverAcceptedReports::recognized($machine, $unknown));
        $conflicted = $this->overlapRedis();
        MachineFailoverReportConflict::observe($conflicted, $machine->id, 180, $unknown);
        MachineFailoverReportConflict::observe($conflicted, $machine->id, 180, $ids);
        self::assertNull(MachineFailoverReportConflict::pair($conflicted, $machine->id));
        $receipt = $grant->closure_receipt;
        $grant->fill(['closure_receipt' => ['instance_id' => $source['source']->external_id] + $receipt])->save();
        self::assertFalse($recognized());
        $grant->fill(['closure_receipt' => $receipt])->save();
        $payload = $attempt->payload;
        $key = MachineFailoverStoppedCandidateCleanup::KEY;
        $first = $payload[$key]['absent_at'][0];
        foreach ([[$first], [$first,$first+9]] as $times) {
            $bad = $payload;
            $bad[$key]['absent_at'] = $times;
            $attempt->fill(['payload' => $bad])->save();
            $grant->fill(['closure_receipt' => ['journal_sha256' => MachineFailoverHandoverEvidence::hash($bad[$key])] + $receipt])->save();
            self::assertFalse($recognized());
        }
        $attempt->fill(['payload' => $payload])->save();
        self::assertFalse($recognized());
        $grant->fill(['closure_receipt' => $receipt])->save();
        self::assertTrue($recognized());
        $this->retryClock->at += max(180, (int) admin_setting('server_push_interval', 60) * 3) + 1;
        self::assertFalse($recognized());
        MachineFailoverReportConflict::observe($redis, $machine->id, 180, array_slice($ids, 0, 2));
        self::assertTrue(MachineFailoverReportConflict::unambiguous($redis, $machine->id));
        self::assertSame(1, $this->candidateDeletes);
        self::assertSame(0, $this->dnsWrites);
    }

    protected function plannedOverlapFixture(bool $pooled = false): array
    {
        [$service, $source, $operator, $member] = $this->plannedOperator();
        $this->handoverSchema();
        $this->enrollManualRecord($service, $operator, $member);
        $admin = $this->admin->id;
        if ($pooled) {
            (require base_path('database/migrations/2026_12_07_000002_create_machine_failover_pool.php'))->up();
            $other = $service['id'] + 100;
            $slot = DB::transaction(fn () => \App\Services\ServerMachine\Cloud\MachineFailoverPool::reserve($other, 'other.example.test'));
            Grant::create(['id' => (string) Str::uuid(), 'service_id' => $other, 'service_revision' => 1,
                'admin_id' => $admin, 'release' => [], 'context_hash' => str_repeat('1', 64),
                'evidence_sha256' => bin2hex(random_bytes(32)), 'execution_id' => (string) Str::uuid(),
                'writer_slot' => $slot['slot'], 'issued_at' => time(), 'expires_at' => time() + 300,
                'stop_receipt' => ['managed_record_id' => 'other', 'pool' => $slot]]);
        }
        $view = $operator->preview($service['id'], $service['revision'], $admin, $member);
        $accepted = $operator->start($service['id'], $view['confirmation'], $admin);
        self::assertSame($pooled ? 3 : 1, Grant::where('execution_id', $accepted['execution_id'])->sole()->writer_slot);
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->first()->handle($this->runner());
        $machine = $source['machine']->fresh();
        self::assertNull(MachineFailoverReportPair::current($machine));
        $task = $this->task();
        $next = $task->installation_id;
        self::assertTrue(app(MachineProvisionService::class)->callback($task->id, $next, $this->callbackSecret($task), 'succeeded'));
        $task->refresh();
        $pair = MachineFailoverReportPair::current($machine);
        self::assertNotNull($pair);
        $run = Execution::query()->findOrFail($accepted['execution_id']);
        return [$source, $machine, $task, $run, $pair, $this->release];
    }

    private function overlapRedis(): Connection
    {
        return new class extends Connection {
            public array $values = [];
            public function createSubscription($channels, \Closure $callback, $method = 'subscribe') {}
            public function command($method, array $parameters = [])
            {
                return match ($method) {
                    'get' => $this->values[$parameters[0]] ?? false,
                    'setex' => $this->values[$parameters[0]] = $parameters[2],
                    default => throw new \LogicException('unexpected Redis operation'),
                };
            }
        };
    }

    private function addOverlapPeer(array $source, Execution $run, string $peerIp = '9.9.9.11'): MachineOwnedInstance
    {
        foreach (['2026_12_03_230000_scope_failover_members_to_independent_policies','2026_12_04_000001_add_failover_member_auto_enrollment'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        if (!\Illuminate\Support\Facades\Schema::hasTable(MachineFailoverServiceAuto::TABLE))
            (require base_path('database/migrations/2026_12_03_000001_create_machine_failover_service_auto.php'))->up();
        $pin = ['id' => bin2hex(random_bytes(16)), 'service' => $run->service_id];
        $policy = $source['policy']->fresh()->replicate();
        $policy->fill(['slot' => \App\Services\ServerMachine\Cloud\MachineFailoverPendingSource::slot($pin),
            'dns_credential_id' => null, 'dns_scope' => null, 'dns_hostname' => ''])->save();
        $member = \App\Models\MachineFailoverMember::where('policy_id', $source['policy']->id)->sole()->replicate();
        $member->forceFill(['policy_id' => $policy->id, 'name' => 'peer', 'auto_joined_at' => time()-60])->save();
        $instance = MachineOwnedInstance::where('task_id', $source['source']->id)->sole()->replicate();
        $resource = \App\Models\MachineCloudResource::findOrFail($instance->resource_id)->replicate();
        $installation = bin2hex(random_bytes(16));
        $resource->fill(['installation_id' => $installation, 'external_id' => '9991', 'public_ips' => [$peerIp]])->save();
        $task = $source['source']->fresh()->replicate();
        $task->forceFill(['id' => (string) Str::uuid(), 'slot' => $policy->slot, 'request_key' => hash('sha256', $installation),
            'marker' => 'synthetic-peer', 'installation_id' => $installation, 'external_id' => '9991', 'public_ips' => $resource->public_ips,
            'payload' => ['pending_source' => $pin] + $task->payload,
            'evidence' => ['ipv4_probe' => 'reachable', 'first_resource_id' => $resource->id]])->save();
        $instance->fill(['policy_id' => $policy->id, 'active_policy_id' => $policy->id, 'resource_id' => $resource->id,
            'task_id' => $task->id, 'ip' => $resource->public_ips[0], 'installation_id' => $installation])->save();
        $this->priorSourceReceipt($source, $run);
        return $instance;
    }

    // The original member on a shared host must also have its own sealed acceptance.
    private function priorSourceReceipt(array $source, Execution $run): void
    {
        $task = $source['source']->fresh();
        $instance = MachineOwnedInstance::where('task_id', $task->id)->sole();
        $previous = $run->replicate();
        $previous->forceFill(['id' => (string) Str::uuid(), 'request_key' => hash('sha256', $task->id.'prior'),
            'status' => 'completed', 'payload' => []])->save();
        $member = Member::where('execution_id', $run->id)->sole()->replicate();
        $attempt = Attempt::findOrFail($member->attempt_id)->replicate();
        $attemptId = (string) Str::uuid();
        $member->forceFill(['execution_id' => $previous->id, 'episode_key' => hash('sha256', $attemptId),
            'phase' => 'completed', 'attempt_id' => $attemptId, 'payload' => []])->save();
        $receipt = ['execution_id' => $previous->id, 'attempt_id' => $attemptId, 'completed_at' => time()-60,
            'published_pin' => app(\App\Services\ServerMachine\Cloud\MachineNativeDnsAdmission::class)->sourcePin($source['policy']->fresh(), $instance)];
        $receipt['seal'] = hash_hmac('sha256', 'native-dns-admission-v1:' .
            \App\Services\ServerMachine\Cloud\MachineIntentJson::encode($receipt), config('app.key'));
        $attempt->forceFill(['id' => $attemptId, 'execution_member_id' => $member->id, 'task_id' => $task->id,
            'request_id' => bin2hex(random_bytes(16)), 'status' => 'completed', 'payload' => ['native_completion' => $receipt]])->save();
        $task->fill(['evidence' => ['acceptance_instance_id' => $instance->id, 'readiness_verified' => true,
            'ipv4_probe' => 'reachable', 'native_dns_completion' => $receipt['seal']]])->save();
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false], 'exclusive grant')]
    #[\PHPUnit\Framework\Attributes\TestWith([true], 'two concurrent grants')]
    public function test_active_replacement_keeps_collecting_siblings_even_if_a_scan_is_lost(bool $pooled): void
    {
        [$source, $machine, $task, $run] = $this->plannedOverlapFixture($pooled);
        $peer = $this->addOverlapPeer($source, $run);
        $peerTask = Task::findOrFail($peer->task_id);
        (require base_path('database/migrations/2026_12_03_000003_add_machine_failover_check_timing.php'))->up();
        $prefs = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id', $run->service_id);
        $seed = $source['source']->fresh();
        $seed->fill(['payload' => $seed->payload + ['initial_source' => ['policy_id' => $source['policy']->id]],
            'evidence' => $seed->evidence + ['initial_source_verified' => true]])->save();
        $base = time() + 10;
        $prefs->insert(['service_id' => $run->service_id, 'enabled' => true, 'generation' => 1,
            'service_revision' => $run->service_revision, 'admin_id' => $this->admin->id, 'changed_at' => $base-60,
            'next_check_at' => $base, 'check_interval_seconds' => 5]);
        $auto = app(MachineFailoverServiceAuto::class);
        $collector = app(MachineFailoverSourceCollector::class);
        $publish = function (int $at) use ($source, $seed, $peerTask, $peer, $task) {
            Carbon::setTestNow(Carbon::createFromTimestampUTC($at));
            $this->report($source, $seed, $source['sourceIp'], true, $at, true);
            $this->report($source, $peerTask, $peer->ip, true, $at, true);
            $this->report($source, $task, $task->public_ips[0], false, $at, true);
        };
        $samples = fn () => DB::table('v2_machine_failover_observation')->where('observed_at', '>=', $base);
        $publish($base);
        $auto->schedule();
        $lost = Bus::dispatched(MachineFailoverServiceAutoCheckJob::class)->sole();
        $prefs->update(['scan_ticket' => null]);
        $lease = $base + 180;
        $this->operatorConsumer(false);
        $locks = [];
        foreach (['machine-failover:write', 'machine-cloud:credential-groups', 'machine-cloud:account:'.$seed->account_id] as $name) {
            $locks[] = $lock = \Illuminate\Support\Facades\Cache::lock($name, 300);
            self::assertTrue($lock->get());
        }
        try {
            self::assertSame(['policies_checked' => 1, 'errors' => 0, 'executed' => false],
                app(MachineFailoverObserver::class)->collectOperator());
            self::assertSame(0, $samples()->count());
            // No heartbeat, no queue consumption, execution locks held throughout all three stages.
            foreach (['creating', 'waiting_reports', 'checking_ipv4', 'confirming_candidate_cleanup'] as $i => $phase) {
                Member::where('execution_id', $run->id)->update(['phase' => $phase]);
                for ($j = 0; $j < 3; ++$j) {
                    $at = $base + ($i * 3 + $j) * 5;
                    $publish($at);
                    $result = $collector->tick();
                    self::assertSame([], $result['errors'], json_encode($result));
                    self::assertSame(2, $result['checked']);
                    self::assertSame(0, $collector->tick()['checked']);
                    $auto->schedule();
                    $lost->handle($auto);
                    (new MachineFailoverServiceAutoCheckJob($run->service_id, 1, null, $lease, $at+5))->handle($auto);
                    $publish($at + 1);
                    app(MachineFailoverSourceCollector::class)->tick();
                    self::assertSame(($i * 3 + $j + 1) * 2, $samples()->count(), $phase);
                }
            }
            foreach ([$source['policy']->id => $seed->installation_id, $peer->policy_id => $peer->installation_id] as $policy => $identity) {
                $rows = $samples()->where('policy_id', $policy)->orderBy('id')->get();
                self::assertSame(range($base, $base + 55, 5), $rows->pluck('observed_at')->all());
                self::assertSame([$identity], $rows->pluck('installation_id')->unique()->values()->all());
                self::assertSame(['healthy'], $rows->pluck('state')->unique()->values()->all());
                self::assertSame([0], $rows->pluck('consecutive_failures')->unique()->values()->all());
            }
            self::assertSame($lease, (clone $prefs)->value('next_check_at'));
            self::assertNull((clone $prefs)->value('last_checked_at'));
            Bus::assertDispatchedTimes(MachineFailoverServiceAutoCheckJob::class, 1);
            $prefs->update(['check_interval_seconds' => 60]);
            $publish($base + 60);
            $collector->tick();
            self::assertSame(26, $samples()->count());
            $publish($base + 115);
            $collector->tick();
            self::assertSame(28, $samples()->count());
            $prefs->update(['enabled' => false, 'generation' => 2]);
            $publish($base + 175);
            $collector->tick();
            self::assertSame(28, $samples()->count());
            self::assertNull(MachineFailoverAcceptedReports::reading());
            self::assertCount(1, $this->posts);
            self::assertSame(0, $this->candidateDeletes);
            self::assertSame(0, $this->dnsWrites);
        } finally {
            foreach ($locks as $lock) $lock->release();
            Carbon::setTestNow();
        }
    }

    public function test_collector_revision_includes_the_loaded_pool_and_report_rules(): void
    {
        $command = app(\App\Console\Commands\CollectMachineFailoverSources::class);
        $read = fn () => (new \ReflectionMethod($command, 'samplingRevision'))->invoke($command);
        $before = $read();
        self::assertSame($before, $read());
        foreach ([MachineFailoverReportPair::class, MachineFailoverAcceptedReports::class,
            \App\Services\ServerMachine\Cloud\MachineFailoverPool::class] as $class) {
            $source = new \ReflectionClass($class);
            $key = substr($source->getShortName(), strlen('MachineFailover'));
            self::assertSame(hash_file('sha256', $source->getFileName()), $before[$key]);
        }
    }

    private function sharedSamplingFixture(): array
    {
        [$source, , , $run] = $this->plannedOverlapFixture();
        $peer = $this->addOverlapPeer($source, $run);
        $peerTask = Task::findOrFail($peer->task_id);
        $seed = $source['source']->fresh();
        $seed->fill(['payload' => $seed->payload + ['initial_source' => ['policy_id' => $source['policy']->id]],
            'evidence' => $seed->evidence + ['initial_source_verified' => true]])->save();
        (require base_path('database/migrations/2026_12_03_000003_add_machine_failover_check_timing.php'))->up();
        $base = time()+10;
        $service = \App\Models\MachineFailoverService::findOrFail($run->service_id);
        foreach ([$source['policy']->id => '123', $peer->policy_id => '1231'] as $policy => $name) {
            \App\Models\MachineFailoverMember::where('policy_id', $policy)->update(['name' => $name]);
        }
        DB::table(MachineFailoverServiceAuto::TABLE)->insert(['service_id' => $service->id, 'enabled' => true,
            'generation' => 1, 'service_revision' => $run->service_revision, 'admin_id' => $this->admin->id,
            'changed_at' => $base-60, 'check_interval_seconds' => 60, 'next_check_at' => $base+60]);
        return [$source, $seed, $peer, $peerTask, $service, $base];
    }

    public function test_active_run_scan_preserves_the_previous_completed_decision_and_does_not_dispatch(): void
    {
        [, , , , $service, $base] = $this->sharedSamplingFixture();
        $migration = require base_path('database/migrations/2026_12_24_000001_add_failover_decision_time.php');
        $migration->up();
        $prefs = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id', $service->id);
        $prefs->update(['last_checked_at'=>$base-5, 'last_decision_at'=>$base-60,
            'scan_due_at'=>$base-1, 'scan_ticket'=>null, 'next_check_at'=>$base+180]);
        try {
            Carbon::setTestNow(Carbon::createFromTimestampUTC($base));
            $view = fn () => MachineFailoverServiceAuto::present((clone $prefs)->first(), true);
            self::assertSame('scanning', $view()['scan_state']);
            $ticket = bin2hex(random_bytes(16));
            $prefs->update(['scan_ticket'=>$ticket]);
            app(MachineFailoverServiceAuto::class)->check($service->id, 1, $ticket);
            self::assertSame('run_active', $view()['blocker']);
            self::assertSame($base, $view()['last_checked_at']);
            self::assertSame($base-60, $view()['last_decision_at']);
            self::assertNull($view()['scan_state']);
            self::assertCount(1, $this->posts);
            self::assertSame(0, $this->candidateDeletes);
            self::assertSame(0, $this->dnsWrites);
            $migration->down();
            self::assertArrayNotHasKey('last_decision_at', $view());
        } finally { Carbon::setTestNow(); }
    }

    public function test_service_list_monitor_samples_are_independent_of_expansion_and_bound_to_each_installation(): void
    {
        [$source, $seed, $peer, $peerTask, $service, $base] = $this->sharedSamplingFixture();
        app(\App\Services\ServerMachine\Cloud\MachineFailoverBudget::class)->shouldReceive('available')->andReturnTrue();
        $rows = fn (?int $open = null) => collect(app(MachineFailoverServiceRegistry::class)->overview($open)['services'])
            ->firstWhere('id', $service->id);
        $samples = fn (array $row) => collect($row['members'])->pluck('monitor_sample', 'name')->all();
        $observations = fn () => DB::table('v2_machine_failover_observation')->where('policy_id', $peer->policy_id);
        try {
            Carbon::setTestNow(Carbon::createFromTimestampUTC($base));
            $this->report($source, $seed, $source['sourceIp'], true, $base, true);
            $this->report($source, $peerTask, $peer->ip, false, $base, true);
            self::assertSame([], app(MachineFailoverSourceCollector::class)->tick()['errors']);
            $collapsed = $rows();
            $expanded = $rows($service->id);
            self::assertSame([], array_column($collapsed['members'], 'check_evidence'));
            self::assertCount(2, array_column($expanded['members'], 'check_evidence'));
            $pair = $samples($collapsed);
            self::assertSame($pair, $samples($expanded));
            self::assertSame('healthy', $pair['123']['state']);
            self::assertSame('failed', $pair['1231']['state']);
            self::assertSame(['state','checked_at','valid_until','stored_at'], array_keys($pair['123']));
            self::assertSame($base, $pair['123']['stored_at']);
            self::assertSame($base, $pair['1231']['stored_at']);
            self::assertSame($base, $pair['123']['checked_at']);
            self::assertFalse($collapsed['collection_interrupted']);

            $observations()->update(['threshold_reached' => true]);
            self::assertSame('unreachable', $samples($rows())['1231']['state']);
            $observations()->update(['reason' => \App\Services\ServerMachine\Cloud\MachineFailoverOffline::FAILED]);
            self::assertSame('report_missing', $samples($rows())['1231']['state']);
            $observations()->update(['installation_id' => $seed->installation_id]);
            self::assertNull($samples($rows())['1231']);
            $observations()->update(['installation_id' => $peer->installation_id, 'policy_revision' => $peer->policy_revision + 1]);
            self::assertNull($samples($rows())['1231']);
            $observations()->update(['policy_revision' => $peer->policy_revision, 'checked_at' => $base + 1]);
            self::assertSame('unknown', $samples($rows())['1231']['state']);
            $observations()->update(['checked_at' => $base, 'valid_until' => $base - 1]);
            self::assertTrue($rows()['collection_interrupted']);
            self::assertSame($pair['123'], $samples($rows())['123']);

            $observations()->delete();
            self::assertNull($samples($rows())['1231']);
            DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id', $service->id)->update(['enabled' => false]);
            self::assertSame([], array_column($rows()['members'], 'monitor_sample'));
            Bus::assertNotDispatched(MachineFailoverServiceAutoCheckJob::class);
        } finally { Carbon::setTestNow(); }
    }

    public function test_123_and_1231_collect_staggered_probes_independently_of_the_sixty_second_scan(): void
    {
        [$source, $seed, $peer, $peerTask, $service, $base] = $this->sharedSamplingFixture();
        $collector = app(MachineFailoverSourceCollector::class);
        $observer = app(MachineFailoverObserver::class);
        $original = $source['policy']->id;
        $prefs = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id', $service->id);
        $history = fn ($policy) => DB::table('v2_machine_failover_observation')->where('policy_id', $policy)
            ->where('observed_at', '>=', $base)->orderBy('id')->get();
        app(\App\Services\ServerMachine\Cloud\MachineFailoverBudget::class)->shouldReceive('available')->andReturnTrue();
        $alert = fn () => collect(app(MachineFailoverServiceRegistry::class)->overview()['services'])
            ->firstWhere('id', $service->id)['collection_interrupted'];
        try {
            for ($s = 0; $s <= 65; ++$s) {
                Carbon::setTestNow(Carbon::createFromTimestampUTC($base+$s));
                if ($s % 5 === 0) $this->report($source, $seed, $source['sourceIp'], !in_array($s, [55,60], true), $base+$s, true);
                // The peer's first report arrived three seconds late. Its next probe is still due at +2.
                if ($s === 0 || $s % 5 === 2) $this->report($source, $peerTask, $peer->ip, true, $s === 0 ? $base-3 : $base+$s, true);
                self::assertSame([], $collector->tick()['errors']);
                if ($s === 47 || $s === 59) self::assertFalse($alert());
                if ($s === 60) {
                    self::assertSame([], app(MachineFailoverSourceCollector::class)->tick()['errors']);
                    self::assertTrue($observer->latestRegistered($original)['threshold_reached']);
                    self::assertFalse($observer->latestRegistered($peer->policy_id)['threshold_reached']);
                    $view = collect(app(MachineFailoverServiceRegistry::class)->present($service, true)['members'])
                        ->pluck('check_evidence', 'name');
                    self::assertSame(2, $view['123']['failures']);
                    self::assertSame('unreachable', $view['123']['diagnostic']['state']);
                    self::assertSame(0, $view['1231']['failures']);
                    self::assertSame('current', $view['1231']['diagnostic']['state']);
                    self::assertSame($base+62, $view['1231']['diagnostic']['next_sample_at']);
                }
            }
            self::assertSame(range($base, $base+65, 5), $history($original)->pluck('observed_at')->all());
            self::assertSame([$base, ...range($base+2, $base+62, 5)], $history($peer->policy_id)->pluck('observed_at')->all());
            self::assertSame([0,1,2,0], $history($original)->slice(-4)->pluck('consecutive_failures')->all());
            self::assertSame([0], $history($peer->policy_id)->pluck('consecutive_failures')->unique()->all());
            self::assertSame($base+60, (clone $prefs)->value('next_check_at'));
            self::assertNull((clone $prefs)->value('last_checked_at'));
            Carbon::setTestNow(Carbon::createFromTimestampUTC($base+106));
            self::assertTrue($alert());
            Bus::assertNotDispatched(MachineFailoverServiceAutoCheckJob::class);
            self::assertCount(1, $this->posts);
            self::assertSame(0, $this->candidateDeletes);
            self::assertSame(0, $this->dnsWrites);
        } finally { Carbon::setTestNow(); }
    }

    public function test_123_and_1231_diagnostics_join_reports_to_only_their_own_observations(): void
    {
        [$source, $seed, $peer, $peerTask, $service, $base] = $this->sharedSamplingFixture();
        $at = fn ($s) => Carbon::setTestNow(Carbon::createFromTimestampUTC($base+$s));
        $view = fn () => collect(app(MachineFailoverServiceRegistry::class)->present($service, true)['members'])
            ->pluck('check_evidence.diagnostic', 'name')->all();
        $tick = fn () => self::assertSame([], app(MachineFailoverSourceCollector::class)->tick()['errors']);
        try {
            $at(0);
            $this->report($source, $seed, $source['sourceIp'], true, $base, true);
            $this->report($source, $peerTask, $peer->ip, true, $base, true);
            $tick();
            $at(5);
            self::assertSame('waiting_sample', $view()['123']['state']);
            $at(6);
            $this->report($source, $seed, $source['sourceIp'], false, $base+6, true);
            self::assertSame('pending', $view()['123']['state']);
            $at(9);
            $both = $view();
            self::assertSame('delayed', $both['123']['state']);
            self::assertSame(5, $both['123']['probe_interval_seconds']);
            self::assertSame($base+5, $both['123']['next_sample_at']);
            self::assertSame([$base+6,$base+6,$base], array_values(array_intersect_key($both['123'],
                array_flip(['reported_at','probe_at','stored_at']))));
            self::assertSame('waiting_sample', $both['1231']['state']);
            self::assertSame([$base], array_column($both['1231']['samples'], 'probe_at'));
            self::assertNull(collect($both['123']['samples'])->firstWhere('probe_at', $base+6)['stored_at']);
            self::assertSame($both, $view()); // Reading does not collect or advance either member.
            $at(10);
            $this->report($source, $peerTask, $peer->ip, true, $base+10, true);
            $tick();
            self::assertSame('unknown', $view()['123']['state']); // Only one confirmed failed probe.
            self::assertSame('current', $view()['1231']['state']);
            $at(16);
            $this->report($source, $seed, $source['sourceIp'], false, $base+16, true);
            $tick();
            $both = $view();
            self::assertSame('unreachable', $both['123']['state']);
            self::assertSame([$base,$base+10,$base+16], collect($both['123']['samples'])
                ->where('probe_at', '>=', $base)->pluck('stored_at')->values()->all());
            self::assertSame([$base,$base+10], array_column($both['1231']['samples'], 'stored_at'));
            $at(300);
            $tick();
            $both = $view();
            self::assertSame('unknown', $both['123']['state']);
            self::assertSame([], $both['123']['samples']);
            self::assertSame($base+16, $both['123']['probe_at']);
            self::assertSame($base+300, $both['123']['stored_at']);
            $at(301);
            $this->report($source, $seed, $source['sourceIp'], true, $base+301, true);
            $recovering = collect(app(MachineFailoverServiceRegistry::class)->present($service, true)['members'])
                ->firstWhere('name', '123')['check_evidence'];
            self::assertSame('pending', $recovering['collection']);
            self::assertNull($recovering['previous_failures']);
            self::assertSame('pending', $recovering['diagnostic']['state']);
            $tick();
            self::assertSame('current', $view()['123']['state']);
        } finally { Carbon::setTestNow(); }
    }

    public function test_123_and_1231_offline_checks_are_independent_and_require_live_ingress(): void
    {
        [$source, $machine, , $run] = $this->plannedOverlapFixture();
        $peer = $this->addOverlapPeer($source, $run);
        $seed = $source['source']->fresh();
        $seed->fill(['payload' => $seed->payload + ['initial_source' => ['policy_id' => $source['policy']->id]],
            'evidence' => $seed->evidence + ['initial_source_verified' => true]])->save();
        foreach (['2026_12_03_000003_add_machine_failover_check_timing','2026_12_10_090000_track_failover_source_presence'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        $base = time()+10;
        $prefs = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$run->service_id);
        $prefs->insert(['service_id'=>$run->service_id,'enabled'=>true,'generation'=>1,'service_revision'=>$run->service_revision,
            'admin_id'=>$this->admin->id,'changed_at'=>$base-60,'check_interval_seconds'=>60]);
        $at = fn ($s) => Carbon::setTestNow(Carbon::createFromTimestampUTC($base+$s));
        $observer = app(MachineFailoverObserver::class);
        $tick = fn () => self::assertSame([],app(MachineFailoverSourceCollector::class)->tick()['errors']);
        $read = fn () => $observer->latestRegistered($peer->policy_id);
        $hear = function ($id, $machineId = null) use ($machine) {
            $request = \Illuminate\Http\Request::create('/');
            $request->headers->set('X-Keli-Instance-Id',$id);
            app(\App\Services\ServerMachine\MachineIdentityGuard::class)->observe($machineId ?? $machine->id,$request);
        };
        $sibling = function () use ($source,$seed,$hear) {
            $hear($seed->installation_id);
            $this->report($source,$seed,$source['sourceIp'],true,now()->timestamp,true);
        };
        try {
            $at(0); $sibling(); $hear($peer->installation_id);
            $this->report($source,Task::findOrFail($peer->task_id),$peer->ip,true,$base,true);
            $tick();
            $at(300); $tick();
            self::assertFalse((bool)($read()['threshold_reached'] ?? false));
            $at(310); $tick(); // No fresh corroborating ingress for either installation.
            self::assertSame([], $read());
            $at(312); $sibling(); $hear($peer->installation_id,$machine->id+100); $tick();
            $first=$read();
            self::assertSame('agent_report_missing',$first['reason']);
            self::assertSame(1,$first['consecutive_failures']);
            self::assertSame($peer->installation_id,$first['installation_id']);
            self::assertSame('healthy',$observer->latestRegistered($source['policy']->id)['state']);
            $at(371); $tick(); self::assertSame($first['id'],$read()['id']);
            $at(372); $sibling(); $tick();
            $qualified=$read(); self::assertTrue($qualified['threshold_reached']);
            self::assertSame(2,$qualified['consecutive_failures']);
            $policy=\App\Models\MachineFailoverPolicy::findOrFail($peer->policy_id);
            $member=\App\Models\MachineFailoverMember::where('policy_id',$peer->policy_id)->sole();
            $observation=\App\Models\MachineFailoverObservation::findOrFail($qualified['id']);
            $admission = function () use ($peer,$policy,$member,$prefs,$observation) {
                $engine = app(\App\Services\ServerMachine\Cloud\MachineFailoverChildReplacement::class);
                (new \ReflectionMethod($engine,'requireFailure'))->invoke($engine,$policy,$member,$peer,$prefs->first(),
                    ['context'=>$observation->context_key,'first_failure'=>$observation->first_failure_at]);
            };
            $admission();
            $live=$observer->summary($policy,now()->timestamp,$peer->installation_id);
            self::assertTrue($live['evidence_current']);
            self::assertSame([], $live['probe']['targets']);
            $view=collect(app(MachineFailoverServiceRegistry::class)->present(\App\Models\MachineFailoverService::findOrFail($run->service_id),true)['members'])
                ->firstWhere('policy_id',$peer->policy_id)['check_evidence'];
            self::assertSame('report_missing',$view['diagnostic']['state']);
            self::assertSame($base,$view['diagnostic']['probe_at']);
            self::assertSame($base+372,$view['diagnostic']['stored_at']);
            $at(373); $hear($peer->installation_id);
            self::assertSame([],$read()); // Revoke the missed-report proof even before another probe is available.
            try { $admission(); self::fail('Heartbeat recovery did not revoke the dispatch proof'); }
            catch (\App\Services\ServerMachine\Cloud\CloudException $e) { self::assertSame('replacement_evidence_changed',$e->getMessage()); }
            $at(377);
            $this->report($source,Task::findOrFail($peer->task_id),$peer->ip,true,now()->timestamp,true);
            $tick();
            self::assertSame('healthy', $read()['state'] ?? null);
            self::assertSame(0, $read()['consecutive_failures']);
            $at(700); $sibling(); $tick(); self::assertSame(1,$read()['consecutive_failures']);
            $at(820); $sibling(); $tick(); self::assertSame(1,$read()['consecutive_failures']);
            $at(880); $prefs->update(['enabled'=>false]); $tick();
            self::assertFalse((bool)($observer->summary(\App\Models\MachineFailoverPolicy::findOrFail($peer->policy_id),now()->timestamp)['threshold_reached']));

            // A legacy installation has no heartbeat journal. Old cache entries must not backdate an outage.
            $peer->newQuery()->whereKey($peer->id)->update(['agent_seen_at'=>null]);
            $prefs->update(['enabled'=>true,'generation'=>2]);
            $at(900); $sibling(); $tick(); self::assertEmpty($read()['threshold_reached'] ?? null);
            $at(1199); $sibling(); $tick(); self::assertEmpty($read()['threshold_reached'] ?? null);
            $at(1200); $tick(); self::assertSame(1,$read()['consecutive_failures']);
            $at(1260); $sibling(); $tick(); self::assertTrue($read()['threshold_reached']);
            $at(1580); $hear($peer->installation_id);
            $this->report($source,Task::findOrFail($peer->task_id),$peer->ip,true,now()->timestamp,true);
            $tick(); self::assertSame(1,$observer->latestRegistered($source['policy']->id)['consecutive_failures']);
            $at(1640); $hear($peer->installation_id);
            $this->report($source,Task::findOrFail($peer->task_id),$peer->ip,true,now()->timestamp,true);
            $tick(); self::assertSame('healthy',$read()['state']);
            self::assertTrue($observer->latestRegistered($source['policy']->id)['threshold_reached']);
            $hear(str_repeat('7',32));
            self::assertSame([],$observer->latestRegistered($source['policy']->id), 'Unknown installation must block an offline decision');
        } finally { Carbon::setTestNow(); }
    }

    public function test_stopped_instance_without_another_reporting_agent_uses_original_instance_reads(): void
    {
        [$source, , , $run] = $this->plannedOverlapFixture();
        $service = ['id'=>$run->service_id,'revision'=>$run->service_revision];
        $this->priorSourceReceipt($source,$run);
        $task = $source['source']->fresh();
        $task->fill(['payload'=>$task->payload + ['initial_source'=>['policy_id'=>$source['policy']->id]],
            'evidence'=>$task->evidence + ['initial_source_verified'=>true]])->save();
        foreach (['2026_12_03_000001_create_machine_failover_service_auto','2026_12_03_000003_add_machine_failover_check_timing',
            '2026_12_10_090000_track_failover_source_presence'] as $name)
            (require base_path("database/migrations/$name.php"))->up();
        $base = time()+10;
        $prefs = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id',$service['id']);
        $prefs->insert(['service_id'=>$service['id'],'enabled'=>true,'generation'=>1,'service_revision'=>$service['revision'],
            'admin_id'=>$this->admin->id,'changed_at'=>$base-60,'check_interval_seconds'=>5]);
        $owner = MachineOwnedInstance::where('task_id',$task->id)->sole();
        $resource = \App\Models\MachineCloudResource::findOrFail($owner->resource_id);
        $provider = $this->createMock(LinodeClient::class);
        $state = 'offline'; $reads = 0;
        $provider->method('instance')->willReturnCallback(function ($account,$id) use ($task,$resource,&$state,&$reads) {
            $reads++;
            self::assertSame($task->external_id,$id); self::assertSame($task->account_id,$account->id);
            if ($state === 'denied') throw new CloudRequestFailure(app(\App\Services\ServerMachine\Cloud\CloudFailurePolicy::class)
                ->response('linode','GET',403,[]));
            if ($state === 'missing') throw new CloudRequestFailure(app(\App\Services\ServerMachine\Cloud\CloudFailurePolicy::class)
                ->response('linode','GET',404,[]));
            return ['external_id'=>$id,'provider_created_at'=>$state === 'wrong' ? '2000-01-01T00:00:00Z' : $task->provider_created_at,
                'status'=>$state === 'wrong' ? 'offline' : $state,'public_ips'=>$resource->public_ips];
        });
        app()->instance(LinodeClient::class,$provider);
        $at = fn ($s) => Carbon::setTestNow(Carbon::createFromTimestampUTC($base+$s));
        $tick = fn () => self::assertSame([],app(MachineFailoverSourceCollector::class)->tick()['errors']);
        $check = fn () => app(\App\Services\ServerMachine\Cloud\MachineFailoverPowerRead::class)->refresh((clone $prefs)->first());
        $read = fn () => app(MachineFailoverObserver::class)->latestRegistered($source['policy']->id);
        $count = Task::count();
        try {
            $at(0); \App\Services\ServerMachine\Cloud\MachineFailoverOffline::heard($task->machine_id,$task->installation_id,now()->timestamp);
            $this->report($source,$task,$source['sourceIp'],true,now()->timestamp,true);
            $tick(); $check(); self::assertSame(0,$reads);
            $at(310); $tick();
            $run->update(['status'=>'completed']);
            $registry = app(MachineFailoverServiceRegistry::class);
            $ticket = bin2hex(random_bytes(16));
            (clone $prefs)->update(['context_hash'=>$registry->fingerprint($registry->latestSnapshot($service['id'])),
                'scan_ticket'=>$ticket,'next_check_at'=>now()->timestamp+60]);
            app(MachineFailoverServiceAuto::class)->check($service['id'],1,$ticket);
            self::assertSame(1,$reads,'The authorized automatic scan must perform the first GET');
            $check(); self::assertSame(1,$reads);
            self::assertSame(1,$owner->fresh()->power_read_receipt['count']);
            $at(339); $tick(); $check(); self::assertSame(1,$reads); self::assertSame([],$read());
            $at(340); $check(); $tick(); self::assertSame(1,$read()['consecutive_failures']);
            $at(345); $tick(); self::assertTrue($read()['threshold_reached']);
            $policy = $source['policy']->fresh();
            $signal = MachineFailoverAcceptedReports::forObservation($policy->id,
                fn () => app(\App\Services\ServerMachine\Cloud\MachineFailoverReadOnlyAdapter::class)->read($policy,now()->timestamp)['source']);
            self::assertTrue($signal['threshold_reached']); self::assertTrue($signal['evidence_current']);
            self::assertSame(0,$signal['total_targets']);
            $at(370); $state = 'running'; $check(); self::assertSame([],$read());
            $at(400); $state = 'offline'; $check(); self::assertSame(1,$owner->fresh()->power_read_receipt['count']);
            $at(430); $state = 'wrong'; $check(); self::assertSame([],$read());
            $at(460); $state = 'offline'; $check(); self::assertSame(1,$owner->fresh()->power_read_receipt['count']);
            $at(490); $state = 'denied'; $check(); self::assertSame(0,$owner->fresh()->power_read_receipt['count']);
            $at(520); $check(); self::assertSame(7,$reads); self::assertSame([],$read());
            (clone $prefs)->update(['enabled'=>false]); $at(2400); $check(); self::assertSame(7,$reads);
            (clone $prefs)->update(['enabled'=>true,'generation'=>2,'changed_at'=>$base+2400,'check_interval_seconds'=>120]);
            $at(2410); $state = 'missing'; $tick(); $check();
            self::assertSame(8,$reads);
            self::assertSame(0,$owner->fresh()->power_read_receipt['count']);
            $at(2530); $state = 'offline'; $check(); $tick(); self::assertSame(1,$owner->fresh()->power_read_receipt['count']); self::assertSame([],$read());
            $at(2650); $check(); $tick(); self::assertSame(2,$owner->fresh()->power_read_receipt['count']); self::assertSame(1,$read()['consecutive_failures']);
            $at(2770); $tick(); self::assertSame([],$read(), 'Expired cloud evidence is never actionable');
            $check(); $at(2771); $tick(); self::assertTrue($read()['threshold_reached']);
            $at(2772); \App\Services\ServerMachine\Cloud\MachineFailoverOffline::heard($task->machine_id,$task->installation_id,now()->timestamp);
            self::assertSame([],$read(), 'A recovered Agent revokes even a cloud-confirmed outage');
            self::assertSame($count,Task::count());
        } finally { Carbon::setTestNow(); }
    }

    public function test_pinned_collector_keeps_both_members_sampling_across_worker_and_web_rollout(): void
    {
        $compose = \Symfony\Component\Yaml\Yaml::parseFile(base_path('docs/operations/compose.failover-collector.yaml'));
        self::assertSame(['collector'], array_keys($compose['services']));
        $service = $compose['services']['collector'];
        self::assertTrue($service['read_only']);
        self::assertSame(['/www', '/run/keli-failover-operator-config/config.php', '/run/keli-failover-operator'],
            array_column($service['volumes'], 'target'));
        foreach ($service['volumes'] as $mount) {
            self::assertTrue($mount['read_only']);
            self::assertFalse($mount['bind']['create_host_path']);
        }
        self::assertStringStartsWith('/opt/keliboard-failover-collector/releases/${COLLECTOR_RELEASE:?', $service['volumes'][0]['source']);

        [$source, , , $run] = $this->plannedOverlapFixture();
        $peer = $this->addOverlapPeer($source, $run);
        $peerTask = Task::findOrFail($peer->task_id);
        $seed = $source['source']->fresh();
        $seed->fill(['payload' => $seed->payload + ['initial_source' => ['policy_id' => $source['policy']->id]],
            'evidence' => $seed->evidence + ['initial_source_verified' => true]])->save();
        (require base_path('database/migrations/2026_12_03_000003_add_machine_failover_check_timing.php'))->up();
        $base = time() + 10;
        DB::table(MachineFailoverServiceAuto::TABLE)->insert(['service_id' => $run->service_id, 'enabled' => true,
            'generation' => 1, 'service_revision' => $run->service_revision, 'admin_id' => $this->admin->id,
            'changed_at' => $base-60, 'check_interval_seconds' => 5]);
        $command = app(\App\Console\Commands\CollectMachineFailoverSources::class);
        $command->setLaravel(app());
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        $appPath = app_path();
        $root = sys_get_temp_dir().'/collector-'.Str::uuid();
        $cloud = 'Services/ServerMachine/Cloud';
        $changed = "$cloud/MachineFailoverObserver.php";
        $pinned = "$root/collector/releases/r1/app";
        $step = -1;
        $active = true;
        try {
            foreach ([$pinned, "$root/web", "$root/worker", "$root/web-next", "$root/worker-next"] as $path) {
                mkdir("$path/$cloud", 0755, true);
                foreach ((new \ReflectionMethod($command, 'samplingRevision'))->invoke($command) as $name => $hash) {
                    $file = $name === 'Ipv4Observation' ? 'Services/RiskCenter/Ipv4Observation.php' : "$cloud/MachineFailover{$name}.php";
                    if (!is_dir(dirname("$path/$file"))) mkdir(dirname("$path/$file"), 0755, true);
                    self::assertTrue(copy("$appPath/$file", "$path/$file"));
                }
                if (str_ends_with($path, '-next')) file_put_contents("$path/$changed", "\n// next\n", FILE_APPEND);
            }
            app()->useAppPath($pinned);
            $deadline = microtime(true) + 35;
            DB::listen(function ($query) use (&$active, &$step, $deadline, $base, $root, $pinned, $changed, $source, $seed, $peer, $peerTask) {
                if (!$active) return;
                if (microtime(true) > $deadline) self::fail('Collector did not stop on its own code change');
                if (!str_contains($query->sql, 'from "'.MachineFailoverServiceAuto::TABLE.'"')
                    || !str_contains($query->sql, 'order by "service_id" asc')) return;
                ++$step;
                self::assertLessThanOrEqual(10, $step);
                Carbon::setTestNow(Carbon::createFromTimestampUTC($base + $step));
                if ($step === 3 || $step === 6) {
                    $role = $step === 3 ? 'web' : 'worker';
                    self::assertTrue(rename("$root/$role", "$root/$role-old"));
                    self::assertTrue(rename("$root/$role-next", "$root/$role"));
                    self::assertNotSame(hash_file('sha256', "$root/$role/$changed"), hash_file('sha256', "$pinned/$changed"));
                }
                if ($step % 5 === 0) {
                    $this->report($source, $seed, $source['sourceIp'], true, $base+$step, true);
                    $this->report($source, $peerTask, $peer->ip, true, $base+$step, true);
                }
                if ($step === 10) file_put_contents("$pinned/$changed", "\n// guarded change\n", FILE_APPEND);
            });
            self::assertSame(0, $tester->execute([]));
            $active = false;
            self::assertSame(10, $step);
            self::assertSame('collector_source_changed', trim($tester->getDisplay()));
            foreach (['123' => [$source['policy']->id, $seed], '1231' => [$peer->policy_id, $peerTask]] as $member => [$policy, $task]) {
                $rows = DB::table('v2_machine_failover_observation')->where('policy_id', $policy)
                    ->where('observed_at', '>=', $base)->orderBy('id')->get();
                self::assertSame([$base, $base+5, $base+10], $rows->pluck('observed_at')->all(), (string) $member);
                self::assertSame([$task->installation_id], $rows->pluck('installation_id')->unique()->values()->all());
                self::assertSame(['healthy'], $rows->pluck('state')->unique()->values()->all());
            }
        } finally {
            $active = false;
            Carbon::setTestNow();
            app()->useAppPath($appPath);
            \Illuminate\Queue\Queue::createPayloadUsing(null);
            (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($root);
        }
    }

    public function test_collector_cli_without_a_consumer_owns_sampling_but_not_execution_tickets(): void
    {
        [$source, , $task, $run] = $this->plannedOverlapFixture();
        $peer = $this->addOverlapPeer($source, $run);
        $seed = $source['source']->fresh();
        $seed->fill(['payload' => $seed->payload + ['initial_source' => ['policy_id' => $source['policy']->id]],
            'evidence' => $seed->evidence + ['initial_source_verified' => true]])->save();
        $at = time() + 10;
        $prefs = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id', $run->service_id);
        $prefs->insert(['service_id' => $run->service_id, 'enabled' => true, 'generation' => 1,
            'service_revision' => $run->service_revision, 'admin_id' => $this->admin->id, 'changed_at' => $at - 60]);
        try {
            Carbon::setTestNow(Carbon::createFromTimestampUTC($at));
            $this->report($source, $seed, $source['sourceIp'], true, $at, true);
            $this->report($source, Task::findOrFail($peer->task_id), $peer->ip, true, $at, true);
            $auto = app(MachineFailoverServiceAuto::class);
            $auto->schedule();
            Bus::dispatched(MachineFailoverServiceAutoCheckJob::class)->sole()->handle($auto);
            $before = (array) (clone $prefs)->first();
            self::assertSame('run_active', $before['blocker']);
            $samples = fn () => DB::table('v2_machine_failover_observation')->where('observed_at', $at)->count();
            self::assertSame(0, $samples());
            $this->operatorConsumer(false);
            $command = new \App\Console\Commands\CollectMachineFailoverSources();
            $command->setLaravel(app());
            $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
            self::assertSame(0, $tester->execute(['--once' => true]), $tester->getDisplay());
            self::assertSame(2, $samples());
            self::assertSame($before, (array) (clone $prefs)->first());
            self::assertNull(Cache::get(MachineFailoverQueue::OPERATOR_HEARTBEAT));
            Bus::assertDispatchedTimes(MachineFailoverServiceAutoCheckJob::class, 1);
            self::assertCount(1, $this->posts);
            self::assertSame(0, $this->candidateDeletes);
            self::assertSame(0, $this->dnsWrites);
        } finally { Carbon::setTestNow(); }
    }

    public function test_collector_rechecks_late_probes_every_second_without_recounting_failures_or_delaying_siblings(): void
    {
        [$source, , , $run] = $this->plannedOverlapFixture();
        $peer = $this->addOverlapPeer($source, $run);
        $peerTask = Task::findOrFail($peer->task_id);
        $seed = $source['source']->fresh();
        $seed->fill(['payload' => $seed->payload + ['initial_source' => ['policy_id' => $source['policy']->id]],
            'evidence' => $seed->evidence + ['initial_source_verified' => true]])->save();
        $base = time() + 10;
        DB::table(MachineFailoverServiceAuto::TABLE)->insert(['service_id' => $run->service_id, 'enabled' => true,
            'generation' => 1, 'service_revision' => $run->service_revision, 'admin_id' => $this->admin->id, 'changed_at' => $base - 60]);
        $collector = app(MachineFailoverSourceCollector::class);
        $history = fn ($policy) => DB::table('v2_machine_failover_observation')->where('policy_id', $policy)
            ->where('observed_at', '>=', $base)->orderBy('id')->get();
        $original = $source['policy']->id;
        try {
            for ($second = 0; $second <= 15; $second++) {
                Carbon::setTestNow(Carbon::createFromTimestampUTC($base + $second));
                if ($second % 5 === 0) $this->report($source, $peerTask, $peer->ip, true, $base + $second, true);
                // The probe completed at +5, but wasn't visible until +6. A too-close report at +12 is not another failure.
                $probe = [0 => 0, 6 => 5, 12 => 9, 13 => 10][$second] ?? null;
                if ($probe !== null) $this->report($source, $seed, $source['sourceIp'], $probe === 0, $base + $probe, true);
                $expected = (int) ($second % 5 === 0) + (int) in_array($second, [0, 5, 6, 10, 11, 12, 13, 15], true);
                self::assertSame(['checked' => $expected, 'errors' => []], $collector->tick(), "second $second");
                self::assertSame(0, $collector->tick()['checked']);
                if ($second === 12) self::assertSame([0, 1], $history($original)->pluck('consecutive_failures')->all());
            }
            $rows = $history($original);
            self::assertSame([$base, $base+6, $base+13], $rows->pluck('observed_at')->all());
            self::assertSame([$base, $base+5, $base+10], $rows->pluck('checked_at')->all());
            self::assertSame([0, 1, 2], $rows->pluck('consecutive_failures')->all());
            self::assertSame(range($base, $base+15, 5), $history($peer->policy_id)->pluck('observed_at')->all());

            // An expired probe records a diagnostic, not a new sampling deadline, even across a restart.
            $expired = $rows->last()->valid_until + 1;
            Carbon::setTestNow(Carbon::createFromTimestampUTC($expired));
            self::assertSame([], $collector->tick()['errors']);
            self::assertSame('unknown', $history($original)->last()->state);
            Carbon::setTestNow(now()->addSecond());
            $this->report($source, $seed, $source['sourceIp'], true, $expired + 1, true);
            self::assertSame([], app(MachineFailoverSourceCollector::class)->tick()['errors']);
            $recovered = $history($original)->last();
            self::assertSame('healthy', $recovered->state);
            self::assertSame($expired + 1, $recovered->observed_at);
            self::assertSame(0, $recovered->consecutive_failures);
            self::assertSame([], $collector->tick()['errors']);
            self::assertCount(5, $history($original));
            Bus::assertNotDispatched(MachineFailoverServiceAutoCheckJob::class);
            self::assertCount(1, $this->posts);
            self::assertSame(0, $this->candidateDeletes);
            self::assertSame(0, $this->dnsWrites);
        } finally { Carbon::setTestNow(); }
    }

    public function test_collector_gives_healthy_sibling_priority_over_a_contended_policy_retry(): void
    {
        [$source, $seed, $peer, $peerTask, , $base] = $this->sharedSamplingFixture();
        $real = app(MachineFailoverObserver::class);
        $observer = $this->createMock(MachineFailoverObserver::class);
        $first = $source['policy']->id;
        $order = [];
        $observer->method('collectLocked')->willReturnCallback(function ($policy) use ($real, &$order, $first) {
            $order[] = $policy->id;
            if ($policy->id === $first) throw new \Illuminate\Contracts\Cache\LockTimeoutException();
            return $real->collectLocked($policy);
        });
        $collector = new MachineFailoverSourceCollector($observer, app(MachineFailoverServiceRegistry::class));
        try {
            foreach ([$base, $base + 5, $base + 10] as $at) {
                Carbon::setTestNow(Carbon::createFromTimestampUTC($at));
                $this->report($source, $seed, $source['sourceIp'], false, $at, true);
                $this->report($source, $peerTask, $peer->ip, true, $at, true);
                self::assertSame(1, $collector->tick()['checked']);
                self::assertSame($at, $real->latestRegistered($peer->policy_id)['checked_at']);
            }
            self::assertSame([$first, $peer->policy_id, $peer->policy_id, $first, $peer->policy_id, $first], $order);
        } finally { Carbon::setTestNow(); }
    }

    public function test_collector_retries_only_the_busy_member_and_never_promotes_stale_evidence(): void
    {
        [$source, , $task, $run] = $this->plannedOverlapFixture();
        $peer = $this->addOverlapPeer($source, $run);
        $seed = $source['source']->fresh();
        $seed->fill(['payload' => $seed->payload + ['initial_source' => ['policy_id' => $source['policy']->id]],
            'evidence' => $seed->evidence + ['initial_source_verified' => true]])->save();
        $prefs = DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id', $run->service_id);
        $base = time() + 10;
        $prefs->insert(['service_id' => $run->service_id, 'enabled' => true, 'generation' => 1,
            'service_revision' => $run->service_revision, 'admin_id' => $this->admin->id, 'changed_at' => $base - 60]);
        $real = app(MachineFailoverObserver::class);
        $observer = $this->createMock(MachineFailoverObserver::class);
        $busy = true;
        $observer->method('collectLocked')->willReturnCallback(function ($policy) use ($real, &$busy, $source) {
            if ($busy && $policy->id === $source['policy']->id) throw new \Illuminate\Contracts\Cache\LockTimeoutException();
            return $real->collectLocked($policy);
        });
        $collector = new MachineFailoverSourceCollector($observer, app(MachineFailoverServiceRegistry::class));
        $original = $source['policy']->id;
        try {
            Carbon::setTestNow(Carbon::createFromTimestampUTC($base - 5));
            $this->report($source, $seed, $source['sourceIp'], true, $base - 5, true);
            self::assertSame('healthy', $real->observeRegistered($original)['state']);
            Carbon::setTestNow(Carbon::createFromTimestampUTC($base));
            $this->report($source, $seed, $source['sourceIp'], false, $base, true);
            $this->report($source, Task::findOrFail($peer->task_id), $peer->ip, true, $base, true);
            $result = $collector->tick();
            self::assertCount(1, $result['errors']);
            self::assertSame(1, $result['checked']);
            self::assertSame($base, $real->latestRegistered($peer->policy_id)['checked_at']);
            $busy = false;
            Carbon::setTestNow(now()->addSecond());
            self::assertSame(['checked' => 1, 'errors' => []], $collector->tick());
            $first = $real->latestRegistered($original);
            self::assertSame(1, $first['consecutive_failures']);
            Carbon::setTestNow(now()->addSeconds(5));
            $collector->tick();
            self::assertSame($first['id'], $real->latestRegistered($original)['id']);
            self::assertFalse($real->latestRegistered($original)['threshold_reached']);
            Carbon::setTestNow(Carbon::createFromTimestampUTC($first['valid_until'] + 1));
            self::assertSame([], $real->latestRegistered($original));
            $prefs->update(['enabled' => false, 'generation' => 2]);
            $run->update(['payload' => ['automatic_generation' => 1] + $run->payload]);
            $at = now()->timestamp + 10;
            Carbon::setTestNow(Carbon::createFromTimestampUTC($at));
            $this->report($source, $seed, $source['sourceIp'], true, $at, true);
            $this->report($source, Task::findOrFail($peer->task_id), $peer->ip, true, $at, true);
            self::assertSame(['checked' => 1, 'errors' => []], $collector->tick());
            self::assertSame($at, $real->latestRegistered($original)['checked_at']);
            self::assertSame($base, DB::table('v2_machine_failover_observation')->where('policy_id', $peer->policy_id)->max('checked_at'));
            $run->update(['status' => 'cancelled']);
            Carbon::setTestNow(now()->addSeconds(5));
            self::assertSame(['checked' => 0, 'errors' => []], $collector->tick());
            self::assertNull(MachineFailoverAcceptedReports::reading());
            Bus::assertNotDispatched(MachineFailoverServiceAutoCheckJob::class);
            self::assertSame(0, $this->candidateDeletes);
            self::assertSame(0, $this->dnsWrites);
        } finally { Carbon::setTestNow(); }
    }

    public function test_planned_shared_reports_isolate_the_worker_and_sibling_and_reject_unknown_installations(): void
    {
        [$source, $machine, $task, $run] = $this->plannedOverlapFixture();
        $peer = $this->addOverlapPeer($source, $run);
        $redis = $this->overlapRedis();
        $origin = $source['source']->installation_id;
        $other = $peer->installation_id;
        $next = $task->installation_id;
        $ids = [$other, $next, $origin];
        $observe = fn ($ids) => MachineFailoverReportConflict::observe($redis, $machine->id, 180, $ids);
        $publish = fn ($id, $rows, $row) => MachineFailoverReportConflict::mergeReports($redis, $machine, $rows, fn () => [$id => $row], $id);
        $row = fn ($id, $ip) => ['installation_id' => $id, 'at' => $task->dispatched_at+1, 'ips' => [['ip' => $ip, 'observed' => false]],
            'runtime' => ['version' => $peer->version, 'binary_sha256' => $peer->binary_sha256, 'configured_nodes' => []]];
        $candidate = $row($next, $task->public_ips[0]);
        $sibling = $row($other, $peer->ip);
        $task->fill(['bootstrap_state' => null])->save();
        $known = app(\App\Services\ServerMachine\Cloud\MachineInstanceOwnership::class)->siblings($machine, null, $run->service_id);
        self::assertCount(2, $known);
        self::assertNotNull(MachineFailoverReportPair::shared($machine, $run->service_id, $known));
        $known->firstWhere('id', $peer->id)->ip = $task->public_ips[0];
        self::assertNull(MachineFailoverReportPair::shared($machine, $run->service_id, $known));
        $observe($ids);
        self::assertSame($ids, MachineFailoverReportConflict::pair($redis, $machine->id));
        self::assertSame([], $publish($next, [], $candidate));
        $rows = $publish($other, [], $sibling);
        self::assertSame([$other => $sibling], $rows);
        $task->fill(['bootstrap_state' => 'succeeded'])->save();
        self::assertSame($rows, $publish($next, $rows, $row($next, $peer->ip)));
        self::assertSame($rows, $publish($next, $rows, ['runtime' => ['version' => 'bad'] + $candidate['runtime']] + $candidate));
        $rows = $publish($next, $rows, $candidate);
        $read = fn () => MachineFailoverReportConflict::workerReports($redis, $machine, fn () => $rows);
        self::assertSame([], $read());
        self::assertSame([$next => $candidate], MachineFailoverOperatorPermit::worker($run, $read));
        self::assertSame([$other => $sibling], MachineFailoverAcceptedReports::forMonitoring($peer->policy_id, $read));
        $observe([$origin, $next]);
        self::assertSame($sibling, $publish($next, $rows, ['at' => $candidate['at']+1]+$candidate)[$other]);
        $observe([...$ids, str_repeat('9', 32)]);
        $observe($ids);
        self::assertSame([], MachineFailoverOperatorPermit::worker($run, $read));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true], 'reachable after three reports')]
    #[\PHPUnit\Framework\Attributes\TestWith([false], 'unreachable closes after two absences without reissuing')]
    #[\PHPUnit\Framework\Attributes\TestWith([false, 'revision'], 'intervening probe revision')]
    #[\PHPUnit\Framework\Attributes\TestWith([false, 'error'], 'intervening probe error')]
    #[\PHPUnit\Framework\Attributes\TestWith([false, 'legacy'], 'old count without a timed window')]
    public function test_planned_shared_candidate_follows_its_own_probe_and_never_reissues(bool $reachable, string $interruption = 'reachable'): void
    {
        [$source, $machine, $task, $run] = $this->plannedOverlapFixture();
        $peer = $this->addOverlapPeer($source, $run);
        DB::table(MachineFailoverServiceAuto::TABLE)->insert(['service_id' => $run->service_id, 'enabled' => true,
            'generation' => 1, 'service_revision' => $run->service_revision, 'admin_id' => $this->admin->id, 'changed_at' => time()-60]);
        $redis = $this->overlapRedis();
        MachineFailoverReportConflict::observe($redis, $machine->id, 180,
            [$source['source']->installation_id, $peer->installation_id, $task->installation_id]);
        app()->instance(\App\Services\ServerMachine\MachineAddressInventory::class,
            new class($redis) extends \App\Services\ServerMachine\MachineAddressInventory {
                public function __construct(private Connection $redis) {}
                public function snapshots(iterable $machines, bool $strict = false): array
                {
                    $rows = parent::snapshots($machines, $strict);
                    foreach ($machines as $machine) {
                        $private = [];
                        foreach ($rows[$machine->id] ?? [] as $id => $row) {
                            $private = MachineFailoverReportConflict::mergeReports($this->redis, $machine, $private, fn () => [$id => $row], $id);
                        }
                        $rows[$machine->id] = MachineFailoverReportConflict::workerReports($this->redis, $machine, fn () => $private);
                    }
                    return $rows;
                }
            });
        $this->retryClock = new class extends \App\Services\ServerMachine\Cloud\MachineCandidateRetry {
            public int $at;
            protected function clock(): int { return $this->at; }
        };
        app()->instance(\App\Services\ServerMachine\Cloud\MachineCandidateRetry::class, $this->retryClock);
        $base = $this->retryClock->at = time();
        $task->fill(['dispatched_at' => $base-90])->save();
        $tick = fn () => $this->operatorTick(['id' => $run->id]);
        $this->report($source, Task::findOrFail($peer->task_id), $peer->ip, true, $base-1, true, uptime: 200);
        $start = $reachable ? -14 : -82;
        $this->retryClock->at = $base+$start+1;
        foreach ([$start,$start+1] as $i) $this->report($source, $task, $task->public_ips[0], false, $base+$i, true, uptime: 200+$i);
        $result = $tick();
        self::assertSame('waiting_reports', $result['members'][0]['phase'], json_encode($result));
        $this->retryClock->at = $base+$start+2;
        $this->report($source, $task, $task->public_ips[0], false, $this->retryClock->at, true, uptime: 202+$start);
        $result = $tick();
        if ($reachable) {
            self::assertSame('checking_ipv4', $result['members'][0]['phase']);
            $this->retryClock->at += 5;
            $this->report($source, $task, $task->public_ips[0], true, $this->retryClock->at, true, uptime: 207+$start);
            $result = $tick();
            self::assertSame('awaiting_dns', $result['members'][0]['phase'], json_encode($result));
            self::assertSame('active', $peer->fresh()->status);
            self::assertCount(1, $this->posts);
            self::assertSame(0, $this->candidateDeletes);
            self::assertSame(0, $this->dnsWrites);
            return;
        }
        self::assertSame('checking_ipv4', $result['members'][0]['phase'], json_encode($result));
        $tick();
        self::assertSame(0, $this->candidateDeletes);
        // Interrupt the evidence between worker polls; a pair of fresh red reports may hide that break.
        if ($interruption === 'legacy') {
            $attempt = Attempt::where('task_id', $task->id)->sole();
            $payload = $attempt->payload;
            unset($payload['candidate_retry']['first_failed_at']);
            $payload['candidate_retry']['failures'] = $payload['candidate_retry']['threshold'];
            $attempt->update(['payload' => $payload]);
            $tick();
            self::assertSame(0, $this->candidateDeletes);
        } elseif ($interruption === 'reachable') {
            $this->report($source, $task, $task->public_ips[0], true, $base-73, true, uptime: 127);
        } else {
            // Read the inbound inventory here, before the worker's per-installation projection.
            $inventory = new \App\Services\ServerMachine\MachineAddressInventory();
            $probe = $inventory->snapshots([$machine])[$machine->id][$task->installation_id]['entry_probe'];
            $probe['checked_at'] = $base-73;
            if ($interruption === 'error') $probe['state'] = 'error';
            else $probe['revision'] = str_repeat('a', 64);
            $inventory->record($machine, $task->installation_id, null, $base-73, [], $probe);
        }
        $this->report($source, $task, $task->public_ips[0], false, $base-67, true, uptime: 133);
        foreach ([-62,-32,-8] as $i) {
            $this->retryClock->at = $base+$i;
            $this->report($source, $task, $task->public_ips[0], false, $base+$i, true, uptime: 200+$i);
            $tick();
            self::assertSame(0, $this->candidateDeletes);
        }
        $this->retryClock->at = $base-2;
        $tick(); // The same old report is not a second confirmation.
        self::assertSame(0, $this->candidateDeletes);
        $this->report($source, $task, $task->public_ips[0], false, $base-2, true, uptime: 198);
        $result = $tick();
        self::assertSame('confirming_candidate_cleanup', $result['members'][0]['phase'], json_encode($result));
        $tick();
        self::assertNotNull(Grant::query()->sole()->writer_slot);
        $this->retryClock->at += 10;
        $result = $tick();
        self::assertSame('cancelled', $result['status'], json_encode($result));
        self::assertNull(Grant::query()->sole()->writer_slot);
        self::assertSame('candidate_cleaned', Grant::query()->sole()->closure_receipt['result']);
        self::assertSame('active', $peer->fresh()->status);
        self::assertSame(1, $this->candidateDeletes);
        self::assertCount(1, $this->posts);
        self::assertSame(0, $this->dnsWrites);

        $ids = [$source['source']->installation_id, $peer->installation_id, $task->installation_id];
        MachineFailoverReportConflict::observe($redis, $machine->id, 180, $ids);
        $monitor = fn ($policy) => MachineFailoverAcceptedReports::forMonitoring($policy, fn () =>
            app(\App\Services\ServerMachine\MachineAddressInventory::class)->snapshots([$machine], true)[$machine->id]);
        self::assertSame([$peer->installation_id], array_keys($monitor($peer->policy_id)));
        self::assertSame([$ids[0]], array_keys($monitor($source['policy']->id)));
        self::assertSame([], MachineFailoverReportConflict::mergeReports($redis, $machine, [], fn () =>
            throw new \LogicException('deleted reporter cannot publish'), $task->installation_id));
        $this->retryClock->at += 3600;
        self::assertFalse(MachineFailoverAcceptedReports::recognized($machine, $ids));
    }

    public function test_planned_agent_overlap_only_accepts_the_bound_pair_and_fresh_provider_identity(): void
    {
        [$source, $machine, $task, $run, $pair] = $this->plannedOverlapFixture();
        $origin = $source['source']->installation_id;
        $next = $task->installation_id;
        $third = str_repeat('5', 32);
        self::assertTrue($pair->matches([$next, $origin]));
        self::assertFalse($pair->matches([$origin, $next, $third]));
        self::assertFalse($pair->matches([$origin, $third]));
        self::assertFalse($pair->matches([$next, $next]));
        self::assertFalse($pair->allowsWorker());
        MachineFailoverOperatorPermit::worker($run, fn () => self::assertTrue($pair->allowsWorker()));

        $old = ['installation_id' => $origin, 'ips' => [['ip' => $source['sourceIp'], 'observed' => false]]];
        $candidate = ['installation_id' => $next, 'at' => $task->dispatched_at + 1,
            'ips' => [['ip' => $task->public_ips[0], 'observed' => false]],
            'runtime' => ['binary_sha256' => $this->release->binary_sha256, 'configured_nodes' => [],
                'version' => ltrim($this->release->version, 'v')]];
        self::assertSame([$origin => $old, $next => $candidate], $pair->reports(
            [$origin => $old, $next => $candidate, $third => array_replace($candidate, ['installation_id' => $third])]));
        $redis = $this->overlapRedis();
        $key = 'state:conflict:' . $machine->id;
        MachineFailoverReportConflict::observe($redis, $machine->id, 180, [$origin, $next]);
        self::assertSame('1', $redis->get($key));
        $private = MachineFailoverReportConflict::mergeReports($redis, $machine, [$origin => $old],
            fn ($rows) => $rows + [$next => $candidate, $third => $candidate]);
        self::assertSame([$origin => $old, $next => $candidate], $private);
        $publish = fn ($id, $rows, $merge) => MachineFailoverReportConflict::mergeReports($redis, $machine, $rows, $merge, $id);
        self::assertSame($private, $publish($next, [$origin => $old], fn ($r) => $r + [$next => $candidate]));
        self::assertSame($private, $publish($next, $private, fn ($r) => [$next => ['at' => 0] + $candidate]));
        $never = fn () => throw new \LogicException('unexpected evidence merge');
        self::assertSame($private, $publish($third, $private, $never));
        unset($redis->values[$key]);
        self::assertSame($private, $publish($next, $private, $never));
        $redis->values[$key] = '1';
        self::assertSame([], $publish($next, [], function () use ($redis, $machine, $origin, $next, $third, $candidate) {
            MachineFailoverReportConflict::observe($redis, $machine->id, 180, [$origin, $next, $third]);
            return [$next => $candidate];
        }));
        unset($redis->values[$key . ':ambiguous']);
        $read = fn () => MachineFailoverReportConflict::workerReports($redis, $machine, fn () => $private);
        self::assertSame([], $read());
        self::assertSame($private, MachineFailoverOperatorPermit::worker($run, $read));
        MachineFailoverReportConflict::observe($redis, $machine->id, 180, [$origin, $next, $third]);
        MachineFailoverReportConflict::observe($redis, $machine->id, 180, [$origin, $next]);
        self::assertNull(MachineFailoverReportConflict::scope($redis, $machine));
        self::assertSame([], MachineFailoverOperatorPermit::worker($run, $read));
        unset($redis->values[$key . ':ambiguous']); // Simulate expiration, then a legacy report with no installation list.
        MachineFailoverReportConflict::observe($redis, $machine->id, 180, []);
        self::assertSame([], MachineFailoverOperatorPermit::worker($run, $read));
        foreach ([
            ['at' => $task->dispatched_at], ['ips' => [['ip' => $source['sourceIp'], 'observed' => false]]],
            ['ips' => [['ip' => $task->public_ips[0], 'observed' => true]]],
            ['runtime' => ['binary_sha256' => str_repeat('f', 64)] + $candidate['runtime']],
            ['runtime' => ['configured_nodes' => [['id' => 1]]] + $candidate['runtime']],
        ] as $invalid) {
            self::assertSame([$origin => $old], $pair->reports([$origin => $old, $next => $invalid + $candidate]));
        }
        unset($redis->values[$key . ':ambiguous']);
        app()->instance(\App\Services\ServerMachine\MachineAddressInventory::class,
            new class($redis) extends \App\Services\ServerMachine\MachineAddressInventory {
                public function __construct(private Connection $redis) {}
                public function snapshots(iterable $machines, bool $strict = false): array
                {
                    $rows = parent::snapshots($machines, $strict);
                    foreach ($machines as $machine) {
                        if ($this->redis->get('state:conflict:' . $machine->id) === '1') {
                            $ordinary = $rows[$machine->id] ?? [];
                            $rows[$machine->id] = MachineFailoverReportConflict::workerReports($this->redis, $machine,
                                fn () => MachineFailoverReportConflict::mergeReports($this->redis, $machine, [], fn () => $ordinary));
                        }
                    }
                    return $rows;
                }
            });
        $now = time();
        $task->fill(['dispatched_at' => $now - 15])->save();
        $this->report($source, $task, $task->public_ips[0], true, $now - 8, true, uptime: 100);
        $this->report($source, $task, $task->public_ips[0], true, $now - 7, true, uptime: 101);
        self::assertSame('waiting_reports', $this->operatorTick(['id' => $run->id])['members'][0]['phase']);
        $this->report($source, $task, $task->public_ips[0], true, $now - 6, true, uptime: 102);
        self::assertSame('awaiting_dns', $this->operatorTick(['id' => $run->id])['members'][0]['phase']);
        self::assertCount(1, $this->posts);
        self::assertSame(0, $this->dnsWrites);

        self::assertSame([], $publish($next, [], function () use ($run, $next, $candidate) {
            Runtime::query()->whereKey($run->id)->update(['stop_requested_at' => time()]);
            return [$next => $candidate];
        }));
        self::assertNull(MachineFailoverReportPair::current($machine));
        Runtime::query()->whereKey($run->id)->update(['stop_requested_at' => null]);
        Grant::query()->sole()->fill(['expires_at' => time()])->save();
        self::assertNull(MachineFailoverReportPair::current($machine));
        self::assertSame([], $publish($next, [], $never));
        self::assertSame(0, $this->dnsWrites);
    }

    public static function retainedCandidateCleanupCases(): array
    {
        return ['normal' => [false], 'delete_response_lost' => [true],
            'DigitalOcean acknowledged without audit access' => [false, 'digitalocean'], 'Vultr acknowledged without audit access' => [false, 'vultr'],
            'DigitalOcean lost delete response' => [true, 'digitalocean'], 'Vultr lost delete response' => [true, 'vultr']];
    }

    #[DataProvider('retainedCandidateCleanupCases')]
    public function test_stopped_candidate_cleanup_requires_exact_target_and_two_independent_absence_reads(bool $lost, string $provider = 'linode'): void
    {
        if ($provider !== 'linode') $this->fixtures = [$this->fixture(2, $provider)];
        [$service, $source, $operator, $member] = $this->plannedOperator();
        $this->handoverSchema();
        [$recordKey, $record] = $this->enrollManualRecord($service, $operator, $member);
        $admin = $this->admin->id;
        $preview = fn () => $operator->preview($service['id'], $service['revision'], $admin, $member);
        $id = $operator->start($service['id'], $preview()['confirmation'], $admin)['execution_id'];
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->first()->handle($this->runner());
        $task = $this->task();
        self::assertTrue(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'succeeded'));
        $view = $this->runner()->view(Execution::query()->findOrFail($id));
        $this->runner()->stop($id, $view['revision'], str_repeat('6', 32), $admin);
        $grant = Grant::query()->sole();
        app(MachineFailoverHandover::class)->revoke($grant->id, $admin);
        $cleanup = app(MachineFailoverStoppedCandidateCleanup::class);
        $target = $task->external_id;
        $advance = fn () => $cleanup->advance($id, $target, $admin);
        $this->code('stopped_candidate_scope_changed', fn () => $cleanup->advance($id, $source['source']->external_id, $admin));
        $this->records[$recordKey]['Value'] = $task->public_ips[0];
        $this->code('managed_dns_identity_changed', $advance);
        $this->records[$recordKey] = $record;
        $node = DB::table('v2_server')->insertGetId(['machine_id' => 99999, 'enabled' => false, 'type' => 'hysteria',
            'host' => $task->public_ips[0], 'port' => 443, 'server_port' => 443]);
        $this->code('stopped_candidate_scope_changed', $advance);
        DB::table('v2_server')->where('id', $node)->delete();
        self::assertTrue($cleanup->review($id, $target, $admin)['present']);
        self::assertSame(0, $this->candidateDeletes);
        self::assertSame(1, $grant->fresh()->writer_slot);

        $this->mode = $lost ? 'delete_response_lost' : 'success';
        Carbon::setTestNow(now());
        try {
            self::assertSame(0, $advance()['absence_reads']);
            self::assertSame(1, $this->candidateDeletes);
            self::assertSame(1, $grant->fresh()->writer_slot);
            self::assertSame(0, $advance()['absence_reads']);
            self::assertSame(1, $this->candidateDeletes);
            Carbon::setTestNow(now()->addSeconds(10));
            if ($provider !== 'linode') {
                $events = $this->jsonDestructions;
                $this->jsonDestructions = [];
                if ($lost) {
                    $this->code('provider_scope_unverified', $advance);
                    self::assertSame(1, $grant->fresh()->writer_slot);
                    self::assertSame(1, $this->candidateDeletes);
                    $this->jsonDestructions = $events;
                }
            }
            self::assertSame(1, $advance()['absence_reads']);
            self::assertSame(1, $advance()['absence_reads']);
            self::assertSame(1, $grant->fresh()->writer_slot);

            $account = \App\Models\MachineCloudAccount::findOrFail($task->account_id);
            $limits = app(\App\Services\ServerMachine\Cloud\MachineProvisionLimits::class);
            self::assertContains($target, $limits->usage($account)['external_ids']);
            if ($lost) {
                Carbon::setTestNow(now()->addSeconds(10));
                $this->duringInstanceRead = fn () => Http::response([], 503);
                self::assertSame(0, $advance()['absence_reads']);
                self::assertSame(1, $grant->fresh()->writer_slot);
                $this->duringInstanceRead = null;
                Carbon::setTestNow(now()->addSeconds(10));
                self::assertSame(1, $advance()['absence_reads']);
            }
            Carbon::setTestNow(now()->addSeconds(10));
            self::assertSame(['state' => 'closed', 'instance_id' => $target, 'absence_reads' => 2], $advance());
            self::assertSame('closed', $advance()['state']);
            self::assertNotContains($target, $limits->usage($account)['external_ids']);
            // The readback window can outlive both the worker heartbeat and the probe.
            $observed = now();
            $this->sourceReport($source, true, $observed->timestamp);
            Carbon::setTestNow($observed);
            $this->operatorConsumer(true);
            self::assertNull($preview()['blocker']);
        } finally {
            Carbon::setTestNow();
        }
        self::assertSame(1, $this->candidateDeletes);
        self::assertNull($grant->fresh()->writer_slot);
        self::assertSame('candidate_confirmed_absent', $grant->fresh()->closure_receipt['result']);
        self::assertSame('stopped', Execution::query()->findOrFail($id)->status);
        self::assertSame('stopped_candidate_absent', $task->fresh()->reason);
        self::assertSame('released', Attempt::query()->sole()->status);
        self::assertCount(1, $this->posts);
        self::assertSame(0, $this->dnsWrites);
        self::assertSame($record, $this->records[$recordKey]);
        self::assertSame('active', MachineOwnedInstance::query()->where('task_id', $source['source']->id)->sole()->status);
        self::assertSame(1, ManagedRecord::query()->count());
    }

    public function test_managed_planned_operator_refuses_an_external_remark_change_after_confirmation(): void
    {
        [$service, , $operator, $member] = $this->plannedOperator();
        $this->handoverSchema();
        [$key] = $this->managedRecord($service);
        $preview = $operator->preview($service['id'], $service['revision'], $this->admin->id, $member);
        self::assertNull($preview['blocker'], json_encode($preview));
        $operator->start($service['id'], $preview['confirmation'], $this->admin->id);
        $this->records[$key]['Remark'] = 'another-writer';
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->first()->handle($this->runner());
        self::assertSame('managed_dns_identity_changed', $this->task()->reason);
        self::assertNull($this->task()->dispatched_at);
        self::assertSame('another-writer', $this->records[$key]['Remark']);
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);
        self::assertNull(Grant::query()->sole()->writer_slot);
    }

    public function test_planned_operator_cannot_dispatch_after_the_handover_is_revoked(): void
    {
        [$service, , $operator, $member] = $this->plannedOperator();
        $this->issueHandover($service['id'], $service['revision'], operator: true);
        $preview = $operator->preview($service['id'], $service['revision'], $this->admin->id, $member);
        self::assertNull($preview['blocker'], json_encode($preview));
        $operator->start($service['id'], $preview['confirmation'], $this->admin->id);
        $this->revokeHandover();
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->last()->handle($this->runner());
        self::assertSame(0, Attempt::query()->count());
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);
    }

    public function test_planned_operator_rechecks_source_identity_at_confirmation(): void
    {
        [$service, $source, $operator, $member] = $this->plannedOperator();
        $this->issueHandover($service['id'], $service['revision'], operator: true);
        $preview = $operator->preview($service['id'], $service['revision'], $this->admin->id, $member);
        self::assertNull($preview['blocker'], json_encode($preview));
        $source['source']->update(['external_id' => '999999']);
        $this->code('native_source_identity_changed', fn () =>
            $operator->start($service['id'], $preview['confirmation'], $this->admin->id));
        self::assertSame(0, Execution::query()->count());
        self::assertSame(0, Plan::query()->where('status', MachineFailoverPlannedReplacement::MODE)->count());
        Bus::assertNotDispatched(MachineFailoverOperatorRunJob::class);
        self::assertCount(0, $this->posts);
    }

    public function test_planned_operator_reports_both_handover_and_dns_ownership_blockers_before_create(): void
    {
        [$service, , $operator, $member] = $this->plannedOperator();
        $this->handoverSchema();
        $key = array_key_first(array_filter($this->records, fn ($row) => isset($row['DomainName'])));
        $original = $this->records[$key]['Remark'];
        $this->records[$key]['Remark'] = 'manually-managed';
        $preview = fn () => $operator->preview($service['id'], $service['revision'], $this->admin->id, $member);
        $blocked = $preview();
        self::assertSame(['handover_not_authorized', 'dns_foreign_record'], $blocked['blockers']);
        self::assertArrayNotHasKey('scope_hash', $blocked);
        self::assertNull($blocked['confirmation']);
        $this->issueHandover($service['id'], $service['revision'], createSchema: false, operator: true);
        $blocked = $preview();
        self::assertSame(['dns_foreign_record'], $blocked['blockers']);
        self::assertNull($blocked['confirmation']);
        $this->records[$key]['Remark'] = $original;
        self::assertNotNull($preview()['confirmation']);
        self::assertSame(0, Execution::query()->count());
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);
    }

    private function deferredOperator(bool $managed = false, bool $bound = false): array
    {
        [$service, , $operator, $member] = $this->plannedOperator($bound);
        if ($managed) {
            $this->handoverSchema();
            $this->enrollManualRecord($service, $operator, $member);
        } else $this->issueHandover($service['id'], $service['revision'], operator: true);
        (require base_path('database/migrations/2026_12_07_000001_create_failover_operator_requests.php'))->up();
        config(['queue.connections.'.MachineFailoverQueue::OPERATOR_CONNECTION => [
            'driver' => 'redis', 'connection' => 'failover_operator', 'queue' => MachineFailoverQueue::OPERATOR_NAME,
            'retry_after' => MachineFailoverQueue::RETRY_AFTER,
        ]]);
        $admin = $this->admin->id;
        $preview = function (bool $retryDefault = false) use ($operator, $service, $admin, $member) {
            if (!$retryDefault) return $operator->preview($service['id'], $service['revision'], $admin, $member);
            $request = \Illuminate\Http\Request::create('/synthetic', 'GET', [
                'service_id' => (string) $service['id'], 'service_revision' => (string) $service['revision'],
                'planned_member_id' => (string) $member, 'retry_default' => '1',
            ]);
            $request->setUserResolver(fn () => $this->admin);
            $response = app(\App\Http\Controllers\V2\Admin\Server\MachineFailoverOperatorController::class)->preview($request, $operator);
            return $response->getData(true);
        };
        return [$service['id'], $operator, $admin, $preview];
    }

    private function deliverStart(MachineFailoverOperatorStartJob $job, MachineFailoverOperator $operator,
        string $connection = MachineFailoverQueue::OPERATOR_CONNECTION): void
    {
        $delivery = $this->createStub(\Illuminate\Contracts\Queue\Job::class);
        $delivery->method('getConnectionName')->willReturn($connection);
        $delivery->method('getQueue')->willReturn(MachineFailoverQueue::OPERATOR_NAME);
        $job->setJob($delivery);
        $job->handle($operator);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true], 'explicit single round')]
    #[\PHPUnit\Framework\Attributes\TestWith([false], 'legacy single ticket')]
    public function test_retry_default_never_upgrades_a_single_confirmation(bool $modern): void
    {
        [$id, $operator, $admin, $preview] = $this->deferredOperator(true);
        (require base_path('database/migrations/2026_12_03_000001_create_machine_failover_service_auto.php'))->up();
        $revision = $preview()['service_revision'];
        app(MachineFailoverServiceAuto::class)->configure($id, $revision, 0, true, $admin);
        $view = $modern ? $preview(true)['data'] : $preview();
        $operator->start($id, $view[$modern ? 'single_confirmation' : 'confirmation'], $admin);
        $this->deliverStart(Bus::dispatched(MachineFailoverOperatorStartJob::class)->sole(), $operator);
        self::assertArrayNotHasKey('planned_retry', Member::query()->sole()->payload);
        self::assertSame([], $this->posts);
    }

    public function test_retry_default_rejects_stale_service_scope_instead_of_silent_one_shot(): void
    {
        [$id, , $admin, $preview] = $this->deferredOperator(true);
        (require base_path('database/migrations/2026_12_03_000001_create_machine_failover_service_auto.php'))->up();
        $revision = $preview()['service_revision'];
        app(MachineFailoverServiceAuto::class)->configure($id, $revision, 0, true, $admin);
        DB::table(MachineFailoverServiceAuto::TABLE)->where('service_id', $id)->increment('service_revision');
        self::assertSame('operator_scope_changed', $preview(true)['message']);
        Bus::assertNotDispatched(MachineFailoverOperatorStartJob::class);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false], 'unreachable, cool down and succeed')]
    #[\PHPUnit\Framework\Attributes\TestWith([true], 'disable and re-enable cancels further rounds')]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true], 'shared source with both previous and current candidate reporters')]
    #[\PHPUnit\Framework\Attributes\TestWith([false, false, true], 'two unreachable pooled rounds get exactly one successor each')]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true, false, 'shared'], 'admin stops between two absence reads on a shared machine')]
    #[\PHPUnit\Framework\Attributes\TestWith([false, false, false, 'restart'], 'admin stops then explicitly replaces again')]
    #[\PHPUnit\Framework\Attributes\TestWith([false, false, false, 'uncertain'], 'admin stops with uncertain readback')]
    #[\PHPUnit\Framework\Attributes\TestWith([false, false, false, 'early'], 'admin stops before first absence read')]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true, false, 'scheduled'], 'admin stops and the dedicated service scan confirms deletion')]
    #[\PHPUnit\Framework\Attributes\TestWith([false, false, false, '', true], 'bound business node confirms cleanup and retries')]
    public function test_planned_retry_requires_opt_in_two_absences_cooldown_and_same_generation(bool $cancel, bool $shared = false, bool $twice = false, string $stop = '', bool $bound = false): void
    {
        [$id, $operator, $admin, $preview] = $this->deferredOperator(true, $bound);
        $modern = $shared || $twice;
        if ($modern) (require base_path('database/migrations/2026_12_07_000002_create_machine_failover_pool.php'))->up();
        self::assertArrayNotHasKey('retry_confirmation', $preview());
        (require base_path('database/migrations/2026_12_03_000001_create_machine_failover_service_auto.php'))->up();
        $auto = app(MachineFailoverServiceAuto::class);
        $revision = $preview()['service_revision'];
        $auto->configure($id, $revision, 0, true, $admin);
        $view = $modern ? $preview(true)['data'] : $preview();
        self::assertSame(300, $this->fixtures[0]['policy']->cooldown_seconds);
        self::assertSame(60, $view['retry_cooldown']);
        self::assertNotSame($view['confirmation'], $view[$modern ? 'single_confirmation' : 'retry_confirmation']);
        $request = \Illuminate\Http\Request::create('/synthetic', 'POST', [
            'service_id' => $id, 'confirmation' => $view[$modern ? 'confirmation' : 'retry_confirmation'], 'confirmed' => true,
        ]);
        $request->setUserResolver(fn () => $this->admin);
        $response = app(\App\Http\Controllers\V2\Admin\Server\MachineFailoverOperatorController::class)->start($request, $operator);
        self::assertSame('queued', $response->getData(true)['data']['status']);
        $manualScopes = config('machine_failover.manual_record_enrollment_scopes');
        config(['machine_failover.manual_record_enrollment_scopes' => []]);
        $this->deliverStart(Bus::dispatched(MachineFailoverOperatorStartJob::class)->sole(), $operator);
        $run = Execution::query()->sole();
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->sole()->handle($this->runner());
        $task = $this->task();
        self::assertTrue(app(MachineProvisionService::class)->callback($task->id, $task->installation_id, $this->callbackSecret($task), 'succeeded'));
        $task->refresh();
        $this->retryClock = new class extends \App\Services\ServerMachine\Cloud\MachineCandidateRetry {
            public int $at;
            protected function clock(): int { return $this->at; }
        };
        app()->instance(\App\Services\ServerMachine\Cloud\MachineCandidateRetry::class, $this->retryClock);
        $base = $this->retryClock->at = time();
        $task->fill(['dispatched_at' => $base - 75])->save();
        $report = function ($n) use ($base, $task, $bound) {
            $this->retryClock->at = $base+$n;
            $this->report($this->fixtures[0], $task, $task->public_ips[0], false, $base+$n, !$bound, uptime: 200+$n);
        };
        $tick = fn () => $this->operatorTick(['id' => $run->id]);
        $row = DB::table(MachineFailoverServiceAuto::TABLE)->sole();
        $next = fn ($row) => \App\Services\ServerMachine\Cloud\MachinePlannedRetry::next($row, $run->payload['snapshot']['members']);
        $progress = function () use ($run) {
            $steps = app(\App\Services\ServerMachine\Cloud\MachineCandidateProgress::class)->read([$run->id], true);
            return array_values($steps[$run->id])[0];
        };
        $report(-70); $report(-69); $tick();
        self::assertSame(2, $progress()['reports']);
        $report(-68); $tick();
        foreach ([-39,-9] as $i) {
            $report($i); $tick();
            self::assertSame(0, $this->candidateDeletes);
        }
        self::assertSame(3, $progress()['reports']);
        self::assertSame('round_failed', $progress()['probe']);
        self::assertSame(0, $progress()['reachable']);
        self::assertSame(2, $progress()['failed_rounds']);
        $activity = app(\App\Services\ServerMachine\Cloud\MachineFailoverServiceActivity::class)->overview([$id])[$id];
        self::assertSame('checking_ipv4', $activity['phase']);
        $list = $activity['candidate'];
        self::assertSame(3, $list['reports']);
        self::assertArrayNotHasKey('attempt', $list);
        self::assertStringNotContainsString($task->installation_id, json_encode($list));
        $report(-4); $this->retryClock->at = $base; $tick();
        if ($stop !== 'early') $tick();
        self::assertSame($stop === 'early' ? 0 : 1, $progress()['absences']);
        self::assertNull($progress()['retry_at']);
        self::assertNull($next($row));
        self::assertNotNull(Grant::query()->sole()->writer_slot);
        if ($stop !== '') {
            $source = $this->fixtures[0];
            $machine = $source['machine']->fresh();
            $peer = $shared ? $this->addOverlapPeer($source, $run) : null;
            $this->runner()->stop($run->id, $this->runner()->view($run->fresh())['revision'], str_repeat('6', 32), $admin);
            self::assertSame('stopped', $run->fresh()->status);
            self::assertSame('needs_review', $task->fresh()->status);
            if ($peer) {
                $ids = [$source['source']->installation_id, $peer->installation_id, $task->installation_id];
                $redis = $this->overlapRedis();
                MachineFailoverReportConflict::observe($redis, $machine->id, 180, $ids);
                self::assertSame($ids, MachineFailoverReportConflict::pair($redis, $machine->id));
                self::assertFalse(MachineFailoverAcceptedReports::recognized($machine, [...$ids, str_repeat('8', 32)]));
                self::assertSame([], MachineFailoverAcceptedReports::verified($machine, $ids, $task->installation_id,
                    fn () => throw new \LogicException('stopped reporter must not publish')));
            }
            $advance = fn () => $this->runner()->advanceOperator();
            if ($stop === 'early') {
                $this->runner()->advanceOperator(true);
                self::assertSame(0, $progress()['absences']);
                $advance();
                self::assertSame(1, $progress()['absences']);
            }
            $this->retryClock->at += 9;
            $advance();
            self::assertSame(1, $progress()['absences']);
            self::assertNotNull(Grant::query()->sole()->writer_slot);
            ++$this->retryClock->at;
            if ($stop === 'uncertain') {
                $original = $task->external_id;
                $reads = 0;
                $client = $this->createMock(\App\Services\ServerMachine\Cloud\MachineCandidateCleanupClient::class);
                $client->expects(self::never())->method('delete');
                $client->expects(self::exactly(3))->method('inspect')->willReturnCallback(
                    function ($checked) use ($original, &$reads, $advance) {
                        self::assertSame($original, $checked->external_id);
                        if (++$reads === 1) throw new \App\Services\ServerMachine\Cloud\CloudException('provider_unavailable');
                        if ($reads === 2) $advance(); // competing worker, same pending read
                        return null;
                    });
                app()->instance(\App\Services\ServerMachine\Cloud\MachineCandidateCleanupClient::class, $client);
                $task->refresh()->fill(['external_id' => '999999999'])->save();
                $advance();
                self::assertSame(0, $reads);
                $task->refresh()->fill(['external_id' => $original])->save();
                $advance();
                $advance();
                self::assertSame(1, $reads);
                self::assertSame(0, $progress()['absences']);
                $this->retryClock->at += 10;
                $advance();
                self::assertSame(2, $reads);
                self::assertSame(1, $progress()['absences']);
                self::assertNotNull(Grant::query()->sole()->writer_slot);
                $this->retryClock->at += 10;
            }
            if ($stop === 'scheduled') {
                $auto->schedule();
                $scan = Bus::dispatched(MachineFailoverServiceAutoCheckJob::class)->sole();
                $scan->handle($auto);
                $scan->handle($auto);
            } else {
                $advance();
            }
            self::assertSame(2, $progress()['absences']);
            self::assertSame('cleaned', Attempt::where('task_id', $task->id)->sole()->status);
            self::assertSame('candidate_cleaned', Grant::query()->sole()->closure_receipt['result']);
            self::assertNull(Grant::query()->sole()->writer_slot);
            self::assertSame('stopped', $run->fresh()->status);
            self::assertSame('cancelled_by_admin', Member::where('execution_id', $run->id)->sole()->reason);
            $closedId = Attempt::where('task_id', $task->id)->sole()->id;
            self::assertArrayHasKey($closedId, app(\App\Services\ServerMachine\Cloud\MachineFailoverHistory::class)->cleanedAttempts([$closedId]));
            self::assertNull($progress()['retry_at']);
            $this->retryClock->at += 61;
            $advance();
            self::assertNull($next($row));
            self::assertCount(1, $this->posts);
            self::assertSame(1, $this->candidateDeletes);
            self::assertSame(0, $this->dnsWrites);
            if ($peer) {
                MachineFailoverReportConflict::observe($redis, $machine->id, 180, $ids);
                self::assertSame($ids, MachineFailoverReportConflict::pair($redis, $machine->id));
            } elseif ($stop === 'restart') {
                $this->sourceReport($source, true);
                config(['machine_failover.manual_record_enrollment_scopes' => $manualScopes]);
                $again = $preview(true);
                self::assertNotEmpty($again['data']['confirmation'], json_encode($again['data']['blockers'] ?? $again['data']['reason'] ?? array_keys($again['data'])));
                self::assertSame([], \App\Services\ServerMachine\Cloud\MachinePlannedRetry::cooled($source['policy']));
                self::assertFalse(\App\Services\ServerMachine\Cloud\MachinePlannedRetry::staleReport(
                    $source['policy'], $task->installation_id, $base + 11));
                $operator->start($id, $again['data']['confirmation'], $admin);
                $this->deliverStart(Bus::dispatched(MachineFailoverOperatorStartJob::class)->last(), $operator);
                self::assertSame(2, Execution::query()->count());
                $freshIntent = Member::where('execution_id', '!=', $run->id)->sole()->payload['planned_retry'];
                self::assertNull($freshIntent['parent']);
                self::assertSame($task->installation_id, $freshIntent['cleaned'][$task->id]['installation']);
                $newJob = Bus::dispatched(MachineFailoverOperatorRunJob::class)->last();
                $newJob->handle($this->runner());
                $newJob->handle($this->runner());
                self::assertCount(2, $this->posts, json_encode(Member::query()->pluck('reason')));
                self::assertSame(1, $this->candidateDeletes);
            }
            return;
        }
        $this->retryClock->at += 10;
        self::assertSame('cancelled', $tick()['status']);
        self::assertSame(2, $progress()['absences']);
        self::assertSame($base + 70, $progress()['retry_at']);
        self::assertNull($progress()['next']);
        self::assertNull($next($row));
        $this->retryClock->at += 59;
        self::assertNull($next($row));
        ++$this->retryClock->at;
        self::assertSame($run->id, $next($row)['parent']);
        if ($bound) {
            $intent = $next($row);
            $key = 'node_instances:'.$task->machine_id;
            $previous = Cache::get($key);
            $rows = $previous;
            $rows[$task->installation_id]['last_seen_at'] = $intent['cleaned'][$task->id]['at'] + 1;
            Cache::put($key,$rows,300);
            try {
                \App\Services\ServerMachine\Cloud\MachinePlannedRetry::duringContinuation($intent,
                    fn () => app(\App\Services\ServerMachine\Cloud\MachineInstanceOwnership::class)->assertExclusive($this->fixtures[0]['policy']));
                self::fail('A new report after confirmed deletion must block the retry');
            } catch (\App\Services\ServerMachine\Cloud\CloudException $error) {
                self::assertSame('shared_node_group',$error->getMessage());
            } finally {
                Cache::put($key,$previous,300);
            }
        }
        if ($cancel) {
            $auto->configure($id, $revision, 1, false, $admin);
            self::assertNull($progress()['retry_at']);
            self::assertNull($next(DB::table(MachineFailoverServiceAuto::TABLE)->sole()));
            config(['machine_failover.manual_record_enrollment_scopes' => $manualScopes]);
            $auto->configure($id, $revision, 2, true, $admin);
            self::assertNull($next(DB::table(MachineFailoverServiceAuto::TABLE)->sole()));
            self::assertCount(1, $this->posts);
            return;
        }
        // Keep the recent task and stale reporter intact: only its own continuation may discount them.
        self::assertSame([], \App\Services\ServerMachine\Cloud\MachinePlannedRetry::cooled($this->fixtures[0]['policy']));
        $this->sourceReport($this->fixtures[0], true);
        $new = $this->release->replicate();
        $new->fill(['version' => 'v0.1.1000', 'sha256' => str_repeat('c', 64), 'binary_sha256' => str_repeat('d', 64)])->save();
        $this->release->fill(['is_default' => false])->save();
        $auto->schedule();
        $scan = Bus::dispatched(\App\Jobs\MachineFailoverServiceAutoCheckJob::class)->sole();
        $scan->handle($auto);
        $scan->handle($auto);
        self::assertSame(2, Execution::query()->count(), DB::table(MachineFailoverServiceAuto::TABLE)->value('blocker') ?? '');
        $operator->continuePlanned($row, $run->payload['snapshot']['members']);
        self::assertSame(1, Grant::query()->whereNotNull('writer_slot')->count());
        $second = Execution::query()->where('status', 'running')->sole();
        self::assertSame($second->id, $progress()['next']);
        self::assertSame($run->id, Member::where('execution_id', $second->id)->sole()->payload['planned_retry']['parent']);
        self::assertSame($second->id, app(\App\Services\ServerMachine\Cloud\MachineFailoverServiceActivity::class)->overview([$id])[$id]['execution']);
        self::assertNull($progress()['retry_at']);
        self::assertSame($new->id, $second->payload['release']['id']);
        self::assertNotSame($new->id, $run->payload['release']['id']);
        $this->release = $new;
        $job = Bus::dispatched(MachineFailoverOperatorRunJob::class)->sole(fn ($job) => $job->execution === $second->id);
        $job->handle($this->runner());
        $job->handle($this->runner());
        self::assertCount(2, $this->posts, json_encode(app(MachineFailoverNativeBridge::class)->report($second->id, $admin)));
        self::assertNotSame($task->id, $this->task(1)->id);
        self::assertSame(1, $this->candidateDeletes);
        self::assertSame(0, $this->dnsWrites);
        $nextTask = $this->task(1);
        self::assertTrue(app(MachineProvisionService::class)->callback($nextTask->id, $nextTask->installation_id, $this->callbackSecret($nextTask), 'succeeded'));
        $nextTask->refresh();
        if ($twice) {
            // Provisioning uses wall time. Start the second cleanup clock from
            // its real callback, not the first round's simulated cooldown.
            $at = $this->retryClock->at = time();
            $nextTask->fill(['dispatched_at' => $at - 75])->save();
            $secondTick = function () use ($second, $nextTask) {
                $nextTask->refresh()->fill(['next_check_at' => 0])->save();
                return $this->operatorTick(['id' => $second->id]);
            };
            foreach ([-70,-69,-68,-38,-8] as $offset) {
                $this->retryClock->at = $at+$offset;
                $this->report($this->fixtures[0], $nextTask, $nextTask->public_ips[0], false, $at+$offset, true, uptime: 200+$offset);
                if ($offset !== -70) $secondTick();
            }
            $secondTick();
            self::assertNull($next($row));
            $this->retryClock->at += 10;
            $result = $secondTick();
            self::assertSame('cancelled', $result['status'], json_encode($result));
            self::assertSame(2, $this->candidateDeletes);
            $this->retryClock->at += 59;
            self::assertNull($next($row));
            ++$this->retryClock->at;
            self::assertSame($second->id, $next($row)['parent']);
            $this->assertRetryHistory($run, $second, $id, $revision, $admin);
            self::assertSame($second->id, $next($row)['parent']);
            $this->sourceReport($this->fixtures[0], true);
            for ($i = 0; $i < 2; ++$i) $operator->continuePlanned($row, $run->payload['snapshot']['members']);
            $third = Execution::where('status', 'running')->sole();
            $thirdJob = Bus::dispatched(MachineFailoverOperatorRunJob::class)->sole(fn ($job) => $job->execution === $third->id);
            $thirdJob->handle($this->runner());
            $thirdJob->handle($this->runner());
            self::assertCount(3, $this->posts);
            self::assertSame(0, $this->dnsWrites);
            return;
        }
        if ($shared) {
            $machine = $this->fixtures[0]['machine']->fresh();
            $peer = $this->addOverlapPeer($this->fixtures[0], $second, '9.9.9.12');
            $ids = [$this->fixtures[0]['source']->installation_id, $peer->installation_id, $task->installation_id, $nextTask->installation_id];
            self::assertTrue(MachineFailoverAcceptedReports::recognized($machine, $ids));
            self::assertFalse(MachineFailoverAcceptedReports::recognized($machine, [...$ids, str_repeat('f', 32)]));
            self::assertSame([], MachineFailoverAcceptedReports::verified($machine, $ids, $task->installation_id,
                fn () => throw new \LogicException('deleted reporter cannot publish')));
            return;
        }
        $nextTask->fill(['dispatched_at' => time() - 15])->save();
        foreach ([-8, -7, -6] as $i) {
            $this->report($this->fixtures[0], $nextTask, $nextTask->public_ips[0], true, time()+$i, !$bound, uptime: 110+$i);
        }
        $target = ['id' => $second->id];
        for ($i = 0; $i < 14 && ($target['status'] ?? 'running') === 'running'; ++$i) {
            $nextTask->refresh()->fill(['next_check_at' => 0])->save();
            $target = $this->operatorTick($target);
        }
        self::assertSame('completed', $target['status'], json_encode($target));
        self::assertSame(1, $this->dnsWrites);
        self::assertNull($next($row));
        $operator->continuePlanned($row, $run->payload['snapshot']['members']);
        self::assertSame(2, Execution::query()->count());
        self::assertCount(2, $this->posts);
    }

    public function test_deferred_operator_only_uses_the_web_verified_binding_without_enrollment_access(): void
    {
        [$id, $operator, $admin, $preview] = $this->deferredOperator(true);
        $view = $preview();
        $path = 'machine_failover.manual_record_enrollment_scopes';
        $policy = config($path);
        config([$path => []]);
        $this->code('managed_dns_scope_changed', fn () => $operator->start($id, $view['confirmation'], $admin));
        Bus::assertNotDispatched(MachineFailoverOperatorStartJob::class);
        config([$path => $policy]);
        $operator->start($id, $view['confirmation'], $admin);
        config([$path => []]);
        $this->deliverStart(Bus::dispatched(MachineFailoverOperatorStartJob::class)->sole(), $operator);
        $read = $operator->receipt($id, $view['request_id'], $admin);
        self::assertNotNull($read['execution_id'], json_encode($read));
        self::assertSame('registered', DB::table('v2_failover_operator_request')->sole()->status);
        self::assertSame([], config($path));
        self::assertSame(1, ManagedRecord::query()->count());
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);
    }

    public function test_deferred_operator_receipt_survives_lost_reply_and_duplicate_delivery(): void
    {
        [$id, $operator, $admin, $preview] = $this->deferredOperator();
        $first = $preview();
        $second = $preview();
        $submit = fn ($view) => $operator->start($id, $view['confirmation'], $admin);
        $read = fn () => $operator->receipt($id, $first['request_id'], $admin);
        $accepted = $submit($first);
        self::assertSame('queued', $accepted['status']);
        self::assertSame($first['request_id'], $accepted['request_id']);
        self::assertSame($accepted, $read());
        self::assertSame($accepted, $submit($first));
        $this->code('run_active', fn () => $submit($second));
        $job = Bus::dispatched(MachineFailoverOperatorStartJob::class)->sole();
        self::assertSame(MachineFailoverQueue::OPERATOR_CONNECTION, $job->connection);
        self::assertSame(MachineFailoverQueue::OPERATOR_NAME, $job->queue);
        $job->handle($operator);
        $this->deliverStart($job, $operator, MachineFailoverQueue::CONNECTION);
        self::assertSame($accepted, $read());
        self::assertSame(0, Execution::query()->count());
        $this->deliverStart($job, $operator);
        $this->deliverStart($job, $operator);
        self::assertSame(Execution::query()->sole()->id, $read()['execution_id']);
        self::assertSame($read(), $submit($first));
        self::assertSame(MachineFailoverQueue::OPERATOR_CONNECTION, Bus::dispatched(MachineFailoverOperatorRunJob::class)->sole()->connection);
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);
    }

    public function test_deferred_operator_renews_its_heartbeat_and_finishes_a_slow_claim_once(): void
    {
        [$id, $operator, $admin, $preview] = $this->deferredOperator(true);
        $view = $preview();
        $token = json_decode(Crypt::decryptString($view['confirmation']), true, 8, JSON_THROW_ON_ERROR);
        $start = time();
        $token['expires_at'] = $start + 13;
        $confirmation = Crypt::encryptString(json_encode($token, JSON_THROW_ON_ERROR));
        self::assertSame('queued', $operator->start($id, $confirmation, $admin)['status']);
        $job = Bus::dispatched(MachineFailoverOperatorStartJob::class)->sole();

        $this->workerProfile();
        config(['queue.connections.'.MachineFailoverQueue::OPERATOR_CONNECTION.'.retry_after' => MachineFailoverQueue::RETRY_AFTER]);
        $owner = str_repeat('d', 32);
        $until = $start + 12;
        $pulses = [];
        $redis = \Mockery::mock();
        Redis::shouldReceive('connection')->with(MachineFailoverWorkerHeartbeat::CONNECTION)->andReturn($redis);
        $redis->shouldReceive('get')->with(MachineFailoverQueue::OPERATOR_HEARTBEAT)->andReturn($owner);
        $redis->shouldReceive('pttl')->with(MachineFailoverQueue::OPERATOR_HEARTBEAT)
            ->andReturnUsing(function () use (&$until) { return ($until - now()->timestamp) * 1000; });
        $redis->shouldReceive('setex')->with(MachineFailoverQueue::OPERATOR_HEARTBEAT, 15, $owner)
            ->andReturnUsing(function () use (&$pulses, &$until) {
                $pulses[] = now()->timestamp;
                $until = now()->timestamp + 15;
                return true;
            });
        app()->instance(MachineFailoverWorkerHeartbeat::class, new MachineFailoverWorkerHeartbeat($owner));
        Http::globalRequestMiddleware(function ($request) use ($start) {
            Carbon::setTestNow(Carbon::createFromTimestampUTC($start + 14));
            return $request;
        });
        try {
            Carbon::setTestNow(Carbon::createFromTimestampUTC($start));
            $this->deliverStart($job, $operator);
            $this->deliverStart($job, $operator);
            $row = DB::table('v2_failover_operator_request')->sole();
            self::assertSame([$start, $start + 14], $pulses);
            self::assertSame($start + 13, $row->expires_at);
            self::assertSame('registered', $row->status, $row->reason ?? '');
            self::assertNull($row->active_service_id);
            self::assertSame(1, Execution::query()->count());
            Bus::assertDispatchedTimes(MachineFailoverOperatorRunJob::class, 1);
            self::assertCount(0, $this->posts);
            self::assertSame(0, $this->dnsWrites);
        } finally { Carbon::setTestNow(); }
    }

    public function test_deferred_operator_refuses_registration_at_check_deadline_even_before_queue_retry(): void
    {
        [$id, $operator, $admin, $preview] = $this->deferredOperator();
        $view = $preview();
        $operator->start($id, $view['confirmation'], $admin);
        $inbox = DB::table('v2_failover_operator_request');
        $inbox->update(['status' => 'checking', 'started_at' => time() - 60]);
        $key = $inbox->sole()->request_key;
        $this->code('operator_confirmation_expired', fn () => DB::transaction(fn () =>
            \App\Services\ServerMachine\Cloud\MachineFailoverOperatorRequests::register($key)));
        self::assertSame('checking', $inbox->sole()->status);
        self::assertSame(0, Execution::query()->count());
    }

    public function test_deferred_operator_interrupted_claim_cannot_register_after_timeout(): void
    {
        [$id, $operator, $admin, $preview] = $this->deferredOperator();
        $view = $preview();
        $operator->start($id, $view['confirmation'], $admin);
        $inbox = DB::table('v2_failover_operator_request');
        $inbox->update(['status' => 'checking', 'started_at' => time() - 100]);
        $key = $inbox->sole()->request_key;
        self::assertSame('rejected', $operator->receipt($id, $view['request_id'], $admin)['status']);
        $late = fn () => DB::transaction(fn () => \App\Services\ServerMachine\Cloud\MachineFailoverOperatorRequests::register($key));
        $this->code('operator_scope_changed', $late);
        self::assertSame('queued', $operator->start($id, $preview()['confirmation'], $admin)['status']);
        $this->code('operator_scope_changed', $late);
        self::assertSame(0, Execution::query()->count());
    }

    public function test_deferred_operator_rechecks_dns_and_rejects_changed_scope_before_dispatch(): void
    {
        [$id, $operator, $admin, $preview] = $this->deferredOperator();
        $view = $preview();
        $this->replacePlannedDnsRecord('6321');
        self::assertSame('queued', $operator->start($id, $view['confirmation'], $admin)['status']);
        $job = Bus::dispatched(MachineFailoverOperatorStartJob::class)->sole();
        $this->deliverStart($job, $operator);
        $receipt = $operator->receipt($id, $view['request_id'], $admin);
        self::assertSame('rejected', $receipt['status']);
        self::assertSame('operator_scope_changed', $receipt['reason']);
        self::assertSame($receipt, $operator->start($id, $view['confirmation'], $admin));
        self::assertSame('queued', $operator->start($id, $preview()['confirmation'], $admin)['status']);
        $this->deliverStart($job, $operator);
        self::assertSame(0, Execution::query()->count());
        Bus::assertNotDispatched(MachineFailoverOperatorRunJob::class);
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);
    }

    public function test_deferred_operator_rejects_missing_dedicated_queue_and_expired_confirmation(): void
    {
        [$id, $operator, $admin, $preview] = $this->deferredOperator();
        $view = $preview();
        $path = 'queue.connections.'.MachineFailoverQueue::OPERATOR_CONNECTION.'.connection';
        config([$path => 'default']);
        $this->code('runner_disabled', fn () => $operator->start($id, $view['confirmation'], $admin));
        Bus::assertNotDispatched(MachineFailoverOperatorStartJob::class);
        config([$path => 'failover_operator']);
        $operator->start($id, $view['confirmation'], $admin);
        Carbon::setTestNow(now()->addMinutes(2));
        try {
            $this->deliverStart(Bus::dispatched(MachineFailoverOperatorStartJob::class)->sole(), $operator);
            self::assertSame('operator_confirmation_expired', $operator->receipt($id, $view['request_id'], $admin)['reason']);
            self::assertSame(0, Execution::query()->count());
        } finally { Carbon::setTestNow(); }
    }

    public function test_planned_operator_refuses_a_replaced_provider_record_even_with_the_same_address(): void
    {
        [$service, , $operator, $member] = $this->plannedOperator();
        $this->issueHandover($service['id'], $service['revision'], operator: true);
        $preview = fn () => $operator->preview($service['id'], $service['revision'], $this->admin->id, $member);
        $reviewed = $preview();
        self::assertNull($reviewed['blocker'], json_encode($reviewed));
        $fresh = $preview();
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $reviewed['scope_hash']);
        self::assertSame($reviewed['scope_hash'], $fresh['scope_hash']);
        self::assertNotSame($reviewed['request_id'], $fresh['request_id']);
        self::assertNotSame($reviewed['confirmation'], $fresh['confirmation']);
        $this->code('operator_confirmation_invalid', fn () =>
            $operator->start($service['id'], $fresh['scope_hash'], $this->admin->id));
        $this->replacePlannedDnsRecord('6321');
        $start = fn (array $scope) => $operator->start($service['id'], $scope['confirmation'], $this->admin->id);
        $this->code('operator_scope_changed', fn () => $start($reviewed));
        self::assertSame(0, Execution::query()->count());
        $changed = $preview();
        self::assertNotSame($reviewed['scope_hash'], $changed['scope_hash']);
        $start($changed);
        $this->replacePlannedDnsRecord('6322');
        Bus::dispatched(MachineFailoverOperatorRunJob::class)->last()->handle($this->runner());
        self::assertSame('planned_dns_baseline_changed', $this->task()->reason);
        self::assertNull($this->task()->dispatched_at);
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);
    }

    private function replacePlannedDnsRecord(string $id): void
    {
        $key = array_key_first(array_filter($this->records, fn ($row) => isset($row['DomainName'])));
        $record = $this->records[$key];
        unset($this->records[$key]);
        $this->records[$id] = array_replace($record, ['RecordId' => $id]);
    }

    public function test_planned_operator_respects_single_attempt_cap_even_after_proven_rejection(): void
    {
        [$service, , $operator, $member] = $this->plannedOperator();
        $this->issueHandover($service['id'], $service['revision'], operator: true);
        $preview = $operator->preview($service['id'], $service['revision'], $this->admin->id, $member);
        self::assertNull($preview['blocker'], json_encode($preview));
        $this->mode = 'reject';
        $run = $operator->start($service['id'], $preview['confirmation'], $this->admin->id);
        $job = Bus::dispatched(MachineFailoverOperatorRunJob::class)->last();
        $job->handle($this->runner());
        $job->handle($this->runner());
        self::assertSame('needs_review', Member::query()->sole()->phase);
        self::assertSame('rejected', Attempt::query()->sole()->status);
        self::assertCount(1, $this->posts);
        self::assertSame(0, $this->dnsWrites);
    }

    public function test_planned_operator_rotates_only_after_verified_empty_create(): void
    {
        [$service, , $operator, $member] = $this->plannedOperator(attempts:3);
        $this->issueHandover($service['id'], $service['revision'], operator:true);
        $preview = $operator->preview($service['id'],$service['revision'],$this->admin->id,$member);
        self::assertNull($preview['blocker'],json_encode($preview));
        $this->mode = 'reject';
        $run = $operator->start($service['id'],$preview['confirmation'],$this->admin->id);
        $first = Bus::dispatched(MachineFailoverOperatorRunJob::class)->last();
        $first->handle($this->runner());
        $old = $this->task();
        self::assertTrue(\App\Services\ServerMachine\Cloud\MachineManualCredentialRetry::proven($old), json_encode([$old->status,$old->reason,$old->evidence]));
        for ($i=0; $i<3 && count($this->posts)<2; $i++) $this->operatorTick(['id'=>$run['execution_id']]);
        $first->handle($this->runner());
        self::assertCount(2,$this->posts,json_encode(Member::query()->sole()->only(['phase','reason'])));
        self::assertNotSame($this->posts[0][0],$this->posts[1][0]);
        self::assertSame(2,Attempt::query()->count());
        self::assertNull($old->fresh()->external_id);
        self::assertSame(0,$this->dnsWrites);
    }

    public function test_operator_ticket_is_bound_to_one_run_while_the_legacy_switches_stay_closed(): void
    {
        $service = $this->operatorService(); $admin = $this->admin->id;
        $operator = app(MachineFailoverOperator::class);
        $inspect = fn () => $operator->preview($service['id'], $service['revision'], $admin);
        config(['machine_failover.operator_enabled' => false]);
        self::assertSame('orchestration_disabled', $inspect()['blocker']);
        config(['machine_failover.operator_enabled' => true]);
        $this->operatorConsumer(false);
        self::assertSame('runner_disabled', $inspect()['blocker']);
        $this->operatorConsumer(true);
        $preview = $inspect();
        self::assertNull($preview['blocker'], json_encode($preview));
        self::assertNull($operator->receipt($service['id'], $preview['request_id'], $admin)['execution_id']);
        $this->code('provisioning_disabled', fn () => app(MachineProvisionService::class)->queue([], str_repeat('a', 32), $admin));
        $this->code('orchestration_disabled', fn () => app(MachineFailoverExecutionGate::class)->assertAllowed('admission'));
        $accepted = $operator->start($service['id'], $preview['confirmation'], $admin);
        self::assertSame($accepted, $operator->start($service['id'], $preview['confirmation'], $admin));
        self::assertSame($accepted, $operator->receipt($service['id'], $preview['request_id'], $admin));
        self::assertSame(MachineFailoverOperatorPermit::MODE, Execution::query()->sole()->payload['launch_mode']);
        self::assertSame($accepted['execution_id'], Grant::query()->sole()->execution_id);
        self::assertSame(1, Runtime::query()->count());
        Bus::assertDispatchedTimes(MachineFailoverOperatorRunJob::class, 1);
        Bus::assertNotDispatched(MachineFailoverRunJob::class);
        $lost = Bus::dispatched(MachineFailoverOperatorRunJob::class)->last();
        self::assertSame(MachineFailoverQueue::OPERATOR_NAME, $lost->queue);
        config(['machine_failover.runner_enabled' => true]);
        app()->instance(MachineFailoverExecutionGate::class, new class extends MachineFailoverExecutionGate {
            public function assertAllowed(string $operation): void { if ($operation !== 'runner') parent::assertAllowed($operation); }
        });
        (new MachineFailoverRunJob($lost->execution, $lost->generation, $lost->ticket))->handle($this->runner());
        self::assertSame('queued', Runtime::query()->sole()->state);
        self::assertSame(0, Attempt::query()->count());
        config(['machine_failover.runner_enabled' => false]);
        app()->instance(MachineFailoverExecutionGate::class, new MachineFailoverExecutionGate());
        Runtime::query()->whereKey($accepted['execution_id'])->update(['next_dispatch_at' => 0]);
        self::assertSame(0, $this->runner()->advance()['queued']);
        $this->operatorConsumer(false);
        self::assertSame(0, $this->runner()->advanceOperator()['queued']);
        Bus::assertDispatchedTimes(MachineFailoverOperatorRunJob::class, 1);
        $this->operatorConsumer(true);
        self::assertSame(1, $this->runner()->advanceOperator()['queued']);
        $lost->handle($this->runner());
        self::assertCount(0, $this->posts);
        $job = Bus::dispatched(MachineFailoverOperatorRunJob::class)->last();
        $job->handle($this->runner()); $job->handle($this->runner());
        self::assertCount(1, $this->posts);
        $run = ['id' => $accepted['execution_id']];
        $task = $this->task();
        $this->code('invalid_callback', fn () => app(MachineProvisionService::class)->callback($task->id,
            $task->installation_id, str_repeat('0', 64), 'succeeded'));
        $this->runtimeReady($run);
        $run = $this->operatorTick($run);
        self::assertSame('awaiting_dns', $run['members'][0]['phase'], json_encode($run));
        self::assertSame('completed', $this->operatorTick($run)['status']);
        Runtime::query()->whereKey($run['id'])->update(['state' => 'processing', 'lease_until' => time() + 30]);
        self::assertSame(0, $this->runner()->advanceOperator(true)['queued']);
        self::assertSame('finished', Runtime::query()->findOrFail($run['id'])->state);
        self::assertSame(1, $this->dnsWrites);
        self::assertCount(1, $this->posts);
        self::assertNull(MachineFailoverOperatorPermit::current());
        self::assertFalse(config('machine_provision.allow_live'));
        self::assertFalse(config('machine_failover.runner_enabled'));
        self::assertFalse(config('machine_acceptance.allow_dns'));
        Bus::assertNotDispatched(\App\Jobs\MachineProvisionJob::class);
    }

    public static function manualCredentialBoundaries(): array
    {
        return [['rate'],['unknown_absent'],['reject_check_denied'],['reject_check_partial'],['reject_but_found'],['reject_check_rate'],['reject_all']];
    }

    #[DataProvider('manualCredentialBoundaries')]
    public function test_manual_credential_retry_is_bound_to_the_original_post(string $mode): void
    {
        [$service, , $operator,$member] = $this->plannedOperator(attempts:3);
        $this->issueHandover($service['id'],$service['revision'],operator:true);
        $preview=$operator->preview($service['id'],$service['revision'],$this->admin->id,$member);
        $this->mode=$mode;
        $reply=$operator->start($service['id'],$preview['confirmation'],$this->admin->id);
        $run=['id'=>$reply['execution_id']];
        $job=Bus::dispatched(MachineFailoverOperatorRunJob::class)->last();
        $job->handle($this->runner());
        $old=$this->task();
        self::assertCount(1,$this->posts);
        if ($mode==='reject_check_rate' || $mode==='rate') {
            self::assertGreaterThanOrEqual(time()+115,$old->next_check_at);
            $job->handle($this->runner());
            self::assertCount(1,$this->posts);
        }
        if ($mode==='reject_check_rate') {
            DB::table('v2_machine_credential_health')->where('kind','rate_limited')->update(['blocked_until'=>time()-1]);
            $this->mode='ok';
        } elseif ($mode==='unknown_absent') $this->mode='reject_check_denied';
        for ($i=0;$i<4 && Execution::findOrFail($run['id'])->status==='running';$i++) $this->operatorTick($run);
        $rotated=in_array($mode,['reject_check_rate','reject_all'],true);
        self::assertCount($rotated?2:1,$this->posts,json_encode([$mode,$old->fresh()->reason,Member::query()->sole()->reason]));
        self::assertCount(count($this->posts),array_unique(array_column($this->posts,0)));
        self::assertSame($rotated,\App\Services\ServerMachine\Cloud\MachineManualCredentialRetry::proven($old->fresh()));
        if ($mode==='reject_but_found') self::assertNotNull($old->fresh()->external_id);
        self::assertSame(0,$this->dnsWrites);
    }

    public function test_revoked_operator_ticket_cannot_claim_a_provider_intent(): void
    {
        $service = $this->operatorService(); $operator = app(MachineFailoverOperator::class); $admin = $this->admin->id;
        $preview = $operator->preview($service['id'], $service['revision'], $admin);
        $accept = $operator->start($service['id'], $preview['confirmation'], $admin);
        $job = Bus::dispatched(MachineFailoverOperatorRunJob::class)->last();
        $this->revokeHandover();
        $this->operatorConsumer(false);
        self::assertSame(1, $this->runner()->advanceOperator()['stopped']);
        $job->handle($this->runner()); $job->handle($this->runner());
        self::assertSame('stopped', $operator->receipt($service['id'], $preview['request_id'], $admin)['status']);
        self::assertSame('handover_revoked', Runtime::query()->findOrFail($accept['execution_id'])->reason);
        self::assertSame(0, Attempt::query()->count());
        self::assertCount(0, $this->posts);
        self::assertSame(0, $this->dnsWrites);
        self::assertNull(MachineFailoverOperatorPermit::current());
    }

    public function test_handover_binds_native_intent_before_enqueue_and_rejects_a_stale_ticket(): void
    {
        $run = $this->handoverStart();
        $original = Execution::query()->findOrFail($run['id']);
        $grant = Grant::query()->firstOrFail();
        $this->assertSame($run['id'], $grant->execution_id);
        $this->assertSame($grant->id, $original->payload['handover_grant_id']);
        $this->assertSame($grant->expires_at, $original->deadline_at);
        $plans = Member::query()->where('execution_id', $run['id'])->pluck('plan_id')->all();
        $native = app(MachineFailoverNativeBridge::class);
        $args = [$original->service_id, $original->service_revision, $plans, $this->release->id, str_repeat('d', 32), $this->admin->id];
        $this->assertSame($run['id'], $native->start(...[...$args, null, $grant->id])['id']);
        $this->code('request_conflict', fn () => $native->start(...$args));
        $job = Bus::dispatched(MachineFailoverRunJob::class)->last();
        $this->revokeHandover();
        $this->code('handover_revoked', fn () => $native->start(...[...$args, null, $grant->id]));
        $job->handle($this->runner()); $job->handle($this->runner());
        $this->assertSame('stopped', $original->fresh()->status);
        $this->assertSame('handover_revoked', Runtime::query()->findOrFail($run['id'])->reason);
        $this->assertSame(0, Attempt::query()->count());
        $this->assertCount(0, $this->posts);
        Bus::assertDispatchedTimes(MachineFailoverRunJob::class, 1);
    }

    public function test_handover_due_sweep_stops_expired_grants_instead_of_resubmitting(): void
    {
        $run = $this->handoverStart();
        $grant = Grant::query()->firstOrFail();
        Carbon::setTestNow(Carbon::createFromTimestampUTC($grant->expires_at));
        Runtime::query()->whereKey($run['id'])->update(['next_dispatch_at' => 0, 'next_check_at' => 0]);
        $this->assertSame(0, $this->runner()->advance()['queued']);
        $runtime = Runtime::query()->findOrFail($run['id']);
        $this->assertSame('stopped', $runtime->state);
        $this->assertSame('handover_expired', $runtime->reason);
        $this->assertCount(0, $this->posts);
        Bus::assertDispatchedTimes(MachineFailoverRunJob::class, 1);
    }

    public function test_handover_persisted_binding_blocks_dispatch_when_the_payload_tag_is_missing(): void
    {
        $run = $this->handoverStart();
        $original = Execution::query()->findOrFail($run['id']);
        $payload = $original->payload;
        unset($payload['handover_grant_id']);
        $original->fill(['payload' => $payload])->save();

        Runtime::query()->whereKey($run['id'])->update(['next_check_at' => 0, 'next_dispatch_at' => 0]);
        $this->assertSame(0, $this->runner()->advance()['queued']);
        $this->assertSame('stopped', $original->fresh()->status);
        $this->assertSame('handover_execution_changed', Runtime::query()->findOrFail($run['id'])->reason);
        $this->assertCount(0, $this->posts);
        Bus::assertDispatchedTimes(MachineFailoverRunJob::class, 1);
    }

    public static function handoverCreateBoundaries(): array
    {
        return ['preflight' => ['preflight', 0, null], 'lost ack with resource' => ['unknown_success', 1, 'matched_original'],
            'lost ack without visibility' => ['unknown_absent', 1, 'unconfirmed'], 'known ID' => ['', 1, 'matched_original']];
    }

    #[DataProvider('handoverCreateBoundaries')]
    public function test_handover_revocation_at_create_preserves_only_original_readback(string $mode, int $posts, ?string $expected): void
    {
        $run = $this->handoverStart();
        $job = Bus::dispatched(MachineFailoverRunJob::class)->last();
        if ($mode === 'preflight') $this->duringPreflight = fn () => $this->revokeHandover();
        else { $this->mode = $mode; $this->duringPost = fn () => $this->revokeHandover(); }
        $this->tick($run); $job->handle($this->runner());
        $this->assertSame('stopped', Execution::query()->findOrFail($run['id'])->status);
        $attempt = Attempt::query()->sole(); $task = $this->task();
        $this->assertCount($posts, $this->posts);
        $this->assertSame(0, $this->dnsWrites);
        $recovery = app(MachineFailoverHandoverRecovery::class);
        $this->code('handover_readback_identity', fn () => $recovery->cloud($run['id'], (string) Str::uuid(), $this->admin->id));
        if ($expected === null) {
            $this->assertNull($task->dispatched_at);
            $this->code('handover_readback_identity', fn () => $recovery->cloud($run['id'], $attempt->id, $this->admin->id));
        } else {
            $this->assertNotNull($task->dispatched_at);
            $this->assertSame('needs_review', $task->status);
            $before = $task->getRawOriginal();
            $result = $recovery->cloud($run['id'], $attempt->id, $this->admin->id);
            $this->assertSame($expected, $result['result']);
            $this->assertSame($result, $recovery->cloud($run['id'], $attempt->id, $this->admin->id));
            $this->assertSame($before, $task->fresh()->getRawOriginal());
        }
        $this->assertCount($posts, $this->posts);
        $this->assertSame(0, $this->candidateDeletes);
        $this->assertSame(1, Grant::query()->sole()->writer_slot);
    }

    public static function handoverDnsBoundaries(): array
    {
        return ['before legacy patch' => ['single', false], 'after legacy patch' => ['single', true],
            'before set patch' => ['cloudflare', false], 'after set patch' => ['cloudflare', true],
            'after Aliyun patch' => ['aliyun', true]];
    }

    #[DataProvider('handoverDnsBoundaries')]
    public function test_handover_revocation_at_dns_never_writes_again_or_promotes_a_candidate(string $provider, bool $written): void
    {
        $run = $this->tick($this->handoverStart($provider));
        $this->runtimeReady($run); $run = $this->tick($run);
        $this->assertSame('awaiting_dns', $run['members'][0]['phase'], json_encode($run));
        $task = $this->task(); $candidate = MachineOwnedInstance::query()->where('task_id', $task->id)->firstOrFail();
        $recovery = app(MachineFailoverHandoverRecovery::class);
        $attempt = Attempt::query()->sole();
        $this->code('handover_readback_not_stopped', fn () => $recovery->dns($run['id'], $attempt->id, $this->admin->id));
        $revoke = function () { $this->duringDnsRead = $this->duringDnsWrite = null; $this->revokeHandover(); };
        if ($written) $this->duringDnsWrite = $revoke;
        else $this->duringDnsRead = function () use ($provider, $revoke) { if ($provider === 'single' || DnsRun::query()->exists()) $revoke(); };
        $job = Bus::dispatched(MachineFailoverRunJob::class)->last();
        $this->tick($run); $job->handle($this->runner());
        $this->assertSame('stopped', Execution::query()->findOrFail($run['id'])->status);
        $this->assertSame($written ? 1 : 0, $this->dnsWrites);
        $this->assertNull($candidate->fresh()->active_policy_id);
        $attempt = $attempt->fresh();
        $dns = $provider === 'single' ? null : DnsRun::query()->sole();
        $inspect = fn () => $dns ? $recovery->dnsSet($run['id'], $attempt->id, $dns->id, $this->admin->id)
            : $recovery->dns($run['id'], $attempt->id, $this->admin->id);
        if ($written) {
            $recordsBefore = $this->records; $dnsBefore = $dns?->getRawOriginal();
            $this->assertSame('matched_original', $inspect()['result']); $this->assertSame($recordsBefore, $this->records);
            $this->assertSame($dnsBefore, $dns?->fresh()->getRawOriginal());
            $credentialId = $dns ? $dns->payload['snapshot']['set']['credential_id'] : $this->fixtures[0]['policy']->dns_credential_id;
            MachineDnsCredential::query()->whereKey($credentialId)->increment('revision');
            $this->code('dns_credential_changed', $inspect);
        } else $this->code('handover_readback_identity', $inspect);
        $this->assertSame($written ? 1 : 0, $this->dnsWrites);
        $this->assertCount(1, $this->posts);
        $this->assertSame(0, $this->candidateDeletes);
        $this->assertSame('needs_review', $task->fresh()->status);
        app()->instance(MachineFailoverExecutionGate::class, new MachineFailoverExecutionGate());
        $count = Http::recorded()->count();
        $this->code('orchestration_disabled', fn () => app(MachineFailoverHandoverRecovery::class)->cloud($run['id'], $attempt->id, $this->admin->id));
        $this->assertSame($count, Http::recorded()->count());
    }

    public function test_handover_closure_requires_a_settled_parent_and_separate_authority_even_with_no_dispatch(): void
    {
        $run = $this->handoverStart(); $grant = Grant::query()->sole(); $admin = $this->admin->id;
        $handover = app(MachineFailoverHandover::class);
        $scope = fn () => $handover->closureScope($grant->id, $admin);
        $job = Bus::dispatched(MachineFailoverRunJob::class)->last();
        $this->code('handover_release_not_stopped', $scope);
        $this->revokeHandover();
        $this->code('handover_release_not_stopped', $scope);
        $job->handle($this->runner());
        $closed = $scope(); $this->assertSame([], $closed['operations']);
        $proof = HandoverEvidenceFixture::close($closed);
        $oldScope = $grant->only(['service_id', 'service_revision', 'context_hash', 'release', 'evidence_sha256', 'expires_at']);
        $this->code('handover_evidence_invalid', fn () => $handover->releaseStopped($grant->id, $admin, HandoverEvidenceFixture::stop($oldScope, $admin)));
        app()->forgetInstance(MachineFailoverHandoverEvidence::class);
        $this->code('handover_authority_unavailable', fn () => $handover->releaseStopped($grant->id, $admin, $proof));
        HandoverEvidenceFixture::trust();
        Runtime::query()->whereKey($run['id'])->update(['ticket_hash' => str_repeat('f', 64)]);
        $this->code('handover_release_not_stopped', fn () => $handover->releaseStopped($grant->id, $admin, $proof));
        Runtime::query()->whereKey($run['id'])->update(['ticket_hash' => null]);
        $this->assertSame(1, $grant->fresh()->writer_slot);
        $http = Http::recorded()->count();
        try {
            DB::transaction(function () use ($handover, $grant, $admin, $proof) {
                $handover->releaseStopped($grant->id, $admin, $proof);
                throw new \RuntimeException('fixture rollback after writing closure');
            });
            $this->fail('Expected rolled-back release.');
        } catch (\RuntimeException $error) {
            $this->assertSame('fixture rollback after writing closure', $error->getMessage());
        }
        $this->assertSame(1, $grant->fresh()->writer_slot);
        $this->assertNull($grant->fresh()->closure_receipt);
        $handover->releaseStopped($grant->id, $admin, $proof);
        $this->assertNull($grant->fresh()->writer_slot);
        $this->assertArrayNotHasKey('closure_receipt', $grant->fresh()->toArray());
        $this->assertSame('fixture-reviewer', $grant->fresh()->closure_receipt['issuer']);
        $this->code('handover_release_not_stopped', fn () => $handover->releaseStopped($grant->id, $admin, $proof));
        $job->handle($this->runner());
        $this->assertSame($http, Http::recorded()->count());
        $this->assertSame(0, Attempt::query()->count());
    }

    public function test_handover_closure_after_lost_create_ack_needs_final_evidence_and_preserves_history(): void
    {
        $run = $this->handoverStart(); $grant = Grant::query()->sole(); $admin = $this->admin->id;
        $handover = app(MachineFailoverHandover::class);
        $this->mode = 'unknown_success'; $this->duringPost = fn () => $this->revokeHandover();
        $this->tick($run);
        $attempt = Attempt::query()->sole(); $task = $this->task();
        $scope = $handover->closureScope($grant->id, $admin);
        $this->assertSame(['cloud_create'], array_column($scope['operations'], 'kind'));
        $this->assertNull($scope['operations'][0]['known_outcome']);
        $review = HandoverEvidenceFixture::close($scope)['body']['outcomes'];
        foreach ([[], [array_replace($review[0], ['result' => 'unknown'])], [array_replace($review[0], ['basis' => 'inventory_empty'])]] as $outcomes) {
            $this->code('handover_closure_incomplete', fn () => $handover->releaseStopped($grant->id, $admin, HandoverEvidenceFixture::close($scope, ['outcomes' => $outcomes])));
        }
        $this->code('handover_closure_incomplete', fn () => $handover->releaseStopped($grant->id, $admin, HandoverEvidenceFixture::close($scope, ['in_flight' => 1])));
        $this->code('handover_closure_incomplete', fn () => $handover->releaseStopped($grant->id, $admin, HandoverEvidenceFixture::close($scope, ['fence_state' => 'resumed'])));
        $this->code('handover_closure_incomplete', fn () => $handover->releaseStopped($grant->id, $admin, HandoverEvidenceFixture::close($scope, ['observed_at' => $scope['settled_at'] - 1])));
        $this->code('handover_evidence_expired', fn () => $handover->releaseStopped($grant->id, $admin, HandoverEvidenceFixture::close($scope, ['valid_until' => time() - 1])));
        $proof = HandoverEvidenceFixture::close($scope);
        $task->fill(['reason' => 'fixture_changed_after_snapshot'])->save();
        $this->code('handover_evidence_scope_changed', fn () => $handover->releaseStopped($grant->id, $admin, $proof));
        $this->assertSame(1, $grant->fresh()->writer_slot);
        $readback = app(MachineFailoverHandoverRecovery::class)->cloud($run['id'], $attempt->id, $admin);
        $this->assertSame('matched_original', $readback['result']);
        $review[0]['evidence_sha256'] = $readback['observation_sha256'];
        $before = $task->refresh()->getRawOriginal(); $http = Http::recorded()->count();
        $scope = $handover->closureScope($grant->id, $admin);
        $handover->releaseStopped($grant->id, $admin, HandoverEvidenceFixture::close($scope, ['outcomes' => $review]));
        $this->assertSame($before, $task->fresh()->getRawOriginal());
        $this->assertSame('needs_review', Member::query()->sole()->phase);
        $this->assertSame($review, $grant->fresh()->closure_receipt['outcomes']);
        $this->assertNull($grant->fresh()->writer_slot);
        $this->assertCount(1, $this->posts); $this->assertSame(0, $this->dnsWrites);
        $next = $grant->only(['service_id', 'service_revision', 'context_hash', 'release', 'expires_at']);
        $next['evidence_sha256'] = hash('sha256', 'fixture: newly reviewed old-writer evidence');
        $nextId = $handover->issue($next, $admin, HandoverEvidenceFixture::stop($next, $admin));
        $this->assertNotSame($grant->id, $nextId);
        $this->assertSame($http, Http::recorded()->count());
    }

    public function test_handover_partial_dns_closure_binds_every_original_write_and_keeps_the_candidate_inactive(): void
    {
        $run = $this->tick($this->handoverStart('cloudflare'));
        $this->runtimeReady($run); $run = $this->tick($run);
        $this->duringDnsWrite = function () { $this->duringDnsWrite = null; $this->revokeHandover(); };
        $this->tick($run);
        $grant = Grant::query()->sole(); $admin = $this->admin->id; $handover = app(MachineFailoverHandover::class);
        $scope = $handover->closureScope($grant->id, $admin);
        $this->assertSame(['cloud_create', 'dns_record'], array_column($scope['operations'], 'kind'));
        $this->assertSame('confirmed_applied', $scope['operations'][0]['known_outcome']);
        $dns = DnsRun::query()->sole(); $attempt = Attempt::query()->sole();
        $original = $attempt->payload; $missingLink = $original; unset($missingLink['dns_set_runs']);
        $attempt->fill(['payload' => $missingLink])->save();
        $this->code('handover_closure_journal_changed', fn () => $handover->closureScope($grant->id, $admin));
        $attempt->fill(['payload' => $original])->save();
        $scope = $handover->closureScope($grant->id, $admin);
        $review = HandoverEvidenceFixture::close($scope)['body']['outcomes'];
        foreach ([[$review[0]], [$review[0], $review[0]], [array_replace($review[0], ['result' => 'confirmed_not_applied']), $review[1]]] as $outcomes) {
            $this->code('handover_closure_incomplete', fn () => $handover->releaseStopped($grant->id, $admin, HandoverEvidenceFixture::close($scope, ['outcomes' => $outcomes])));
        }
        $this->assertSame(1, $grant->fresh()->writer_slot);
        $readback = app(MachineFailoverHandoverRecovery::class)->dnsSet($run['id'], $attempt->id, $dns->id, $admin);
        $this->assertSame('matched_original', $readback['result']);
        $review[1]['evidence_sha256'] = $readback['observation_sha256'];
        $records = $this->records; $http = Http::recorded()->count();
        $handover->releaseStopped($grant->id, $admin, HandoverEvidenceFixture::close($scope, ['outcomes' => $review]));
        $this->assertSame($records, $this->records);
        $this->assertSame($http, Http::recorded()->count());
        $this->assertSame(1, $this->dnsWrites); $this->assertSame(0, $this->candidateDeletes);
        $this->assertSame($dns->getRawOriginal(), $dns->fresh()->getRawOriginal());
        $this->assertNull(MachineOwnedInstance::query()->where('task_id', $attempt->task_id)->firstOrFail()->active_policy_id);
        $this->assertNull($grant->fresh()->writer_slot);
    }

    public function test_handover_does_not_settle_an_unconfirmed_candidate_delete_from_one_missing_read(): void
    {
        $run = $this->retryFixture(handover: true);
        $run = $this->candidateSample($run, time() - 15, viaRunner: true);
        $run = $this->candidateSample($run, time() - 10, viaRunner: true);
        $this->assertSame('confirming_candidate_cleanup', $run['members'][0]['phase']);
        $this->revokeHandover(); $this->tick($run);
        $grant = Grant::query()->sole(); $admin = $this->admin->id; $handover = app(MachineFailoverHandover::class);
        $scope = $handover->closureScope($grant->id, $admin);
        $this->assertSame(['candidate_delete', 'cloud_create'], array_column($scope['operations'], 'kind'));
        $this->assertNull($scope['operations'][0]['known_outcome']);
        $outcomes = HandoverEvidenceFixture::close($scope)['body']['outcomes'];
        $outcomes[0]['basis'] = 'single_404';
        $this->code('handover_closure_incomplete', fn () => $handover->releaseStopped($grant->id, $admin, HandoverEvidenceFixture::close($scope, ['outcomes' => $outcomes])));
        $this->task()->fill(['external_id' => '98765'])->save();
        $this->code('candidate_cleanup_identity_changed', fn () => $handover->closureScope($grant->id, $admin));
        $this->assertSame(1, $grant->fresh()->writer_slot);
        $this->assertSame(1, $this->candidateDeletes); $this->assertCount(1, $this->posts); $this->assertSame(0, $this->dnsWrites);
    }

    public function test_handover_closure_can_release_a_revoked_completed_run_without_reopening_it(): void
    {
        $run = $this->tick($this->handoverStart());
        $this->runtimeReady($run); $run = $this->tick($run); $run = $this->tick($run);
        $this->assertSame('completed', $run['status']);
        $grant = Grant::query()->sole(); $handover = app(MachineFailoverHandover::class);
        $scope = fn () => $handover->closureScope($grant->id, $this->admin->id);
        $this->code('handover_release_not_stopped', $scope);
        $this->revokeHandover(); $closing = $scope();
        $this->assertSame(['cloud_create', 'dns_transition'], array_column($closing['operations'], 'kind'));
        $this->assertSame(['confirmed_applied', 'confirmed_applied'], array_column($closing['operations'], 'known_outcome'));
        $handover->releaseStopped($grant->id, $this->admin->id, HandoverEvidenceFixture::close($closing));
        $this->assertNull($grant->fresh()->writer_slot);
        $this->assertSame('completed', Execution::query()->findOrFail($run['id'])->status);
        $this->assertCount(1, $this->posts); $this->assertSame(1, $this->dnsWrites);
    }
}
