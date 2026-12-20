<?php

namespace App\Console\Commands;

use App\Services\ServerMachine\Cloud\MachineFailoverOperatorPermit;
use App\Services\ServerMachine\Cloud\MachineFailoverWorkerPool;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverOperatorFailureJournal;
use App\Services\ServerMachine\Cloud\MachineFailoverQueue as Queue;
use App\Services\ServerMachine\Cloud\MachineFailoverWorkerHeartbeat as Heartbeat;
use App\Services\ServerMachine\Cloud\ProvisionBootstrap;
use Illuminate\Console\Command;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher as DispatcherContract;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use App\Services\ServerMachine\Cloud\MachineFailoverDomainState;
use App\Services\ServerMachine\Cloud\MachineFailoverOperatorRedis;
use Throwable;

class WorkMachineFailoverOperator extends Command
{
    protected $signature = 'machines:work-operator-failover {--pool} {--check-dns-runtime : Check DNS handover dependencies and exit without starting a worker}';
    protected $description = 'Run the standalone manual failover queue worker';

    public function handle(): int
    {
        try {
            MachineFailoverOperatorPermit::requireDnsRuntime();
        } catch (CloudException $error) {
            $this->error($error->getMessage());
            return self::FAILURE;
        }
        if ($this->option('check-dns-runtime')) {
            $this->info('operator_dns_runtime_ready');
            return self::SUCCESS;
        }
        try {
            if (MachineFailoverDomainState::enabled()) {
                MachineFailoverOperatorRedis::assertTransport(MachineFailoverOperatorRedis::WORKER);
            }
            MachineFailoverOperatorPermit::requireEnabled();
            foreach (['pcntl_async_signals', 'pcntl_alarm', 'pcntl_signal', 'posix_kill'] as $function)
                if (!function_exists($function)) throw new RuntimeException('operator_worker_signals_unavailable');
            $path = config('machine_failover.operator_failure_directory');
            if (!is_string($path) || $path === '' || realpath($path) !== $path) throw new RuntimeException('operator_journal_path_unavailable');
            $owner = $parent = null;
            if (($identity = getenv('KELI_WORKER_POOL')) !== false) {
                if ($this->option('pool')) throw new RuntimeException('nested_worker_pool');
                [$owner, $parent, $path] = MachineFailoverWorkerPool::child($identity, $path);
            }
            $journal = new MachineFailoverOperatorFailureJournal($path);
        } catch (Throwable) {
            $this->error('Operator worker preflight failed.');
            return self::FAILURE;
        }

        try {
            ProvisionBootstrap::requireTemplates();
            if ($this->option('pool')) return (new MachineFailoverWorkerPool())->run($journal);
            return $this->runWorker($journal, $owner, $parent);
        }
        catch (Throwable $error) {
            try { $journal->workerError($error); } catch (Throwable) { /* Leave the prior durable state intact. */ }
            $this->error('Operator worker stopped. Check the dedicated failure journal.');
            return self::FAILURE;
        } finally { $journal->close(); }
    }

    private function runWorker(MachineFailoverOperatorFailureJournal $journal, ?string $owner, ?int $parent): int
    {
        $app = $this->laravel;
        $original = $app['events'];
        $directBinding = $app->isAlias(DispatcherContract::class) ? null : $app->make(DispatcherContract::class);
        // RedisJob::fail also resolves the dispatcher from the container, not from Worker.
        // Keep this dedicated CLI out of WorkCommand's failed_jobs and Horizon listeners.
        $events = new Dispatcher($app);
        $exceptions = new class($journal) implements ExceptionHandler {
            public function __construct(private MachineFailoverOperatorFailureJournal $journal) {}
            public function report(Throwable $e): void { $this->journal->workerError($e); }
            public function shouldReport(Throwable $e): bool { return true; }
            public function render($request, Throwable $e): Response { return new Response('Operator worker failed.', 500); }
            public function renderForConsole($output, Throwable $e): void { $output->writeln('Operator worker failed.'); }
        };
        $worker = new Worker($app->make(Factory::class), $events, $exceptions, fn () => $app->isDownForMaintenance(), static function () use ($app): void {
            foreach ($app['db']->getConnections() as $connection) {
                $connection->resetTotalQueryDuration();
                $connection->allowQueryDurationHandlersToRunAgain();
            }
            $app->forgetScopedInstances();
            Facade::clearResolvedInstances();
            memory_reset_peak_usage();
        });
        $apply = static function ($event, callable $record) use ($worker): void {
            if ($event->connectionName !== Queue::operatorConnection() || $event->job->getQueue() !== Queue::OPERATOR_NAME) return;
            try { $record($event); }
            catch (Throwable $error) { $worker->shouldQuit = true; throw $error; }
        };
        $events->listen(JobProcessing::class, fn ($event) => $apply($event, fn ($e) => $journal->begin($e->job)));
        $events->listen(JobExceptionOccurred::class, fn ($event) => $apply($event, fn ($e) => $journal->failed($e->job, $e->exception)));
        $events->listen(JobFailed::class, fn ($event) => $apply($event, fn ($e) => $journal->failed($e->job, $e->exception)));
        $events->listen(JobTimedOut::class, fn ($event) => $apply($event, fn ($e) => $journal->failed($e->job, timedOut: true)));
        $events->listen(JobAttempted::class, fn ($event) => $apply($event, fn ($e) => $e->successful()
            ? $journal->completed($e->job) : $journal->failed($e->job)));

        $owner ??= bin2hex(random_bytes(16)); $lastHeartbeat = 0;
        $dedicated = Queue::operatorConnection() === Queue::OPERATOR_CONNECTION;
        $heartbeat = $dedicated ? new Heartbeat($owner) : null;
        if ($heartbeat) {
            $app->instance(Heartbeat::class, $heartbeat);
            $events->listen(RequestSending::class, fn () => $heartbeat->pulse());
        }
        $events->listen(Looping::class, function (Looping $event) use ($journal, $heartbeat, $owner, $parent, &$lastHeartbeat) {
            if ($parent !== null && posix_getppid() !== $parent) throw new RuntimeException('worker_pool_stopped');
            if ($event->connectionName !== Queue::operatorConnection() || $event->queue !== Queue::OPERATOR_NAME) return;
            $journal->requireCapacity();
            if ($lastHeartbeat + 3 > time()) return;
            if ($heartbeat) $heartbeat->publish();
            elseif (!Cache::put(Queue::OPERATOR_HEARTBEAT, $owner, Queue::OPERATOR_HEARTBEAT_SECONDS))
                throw new RuntimeException('operator_heartbeat_unavailable');
            $lastHeartbeat = time();
            try { app(\App\Services\ServerMachine\Cloud\MachineFailoverServiceAuto::class)->schedule(); }
            catch (Throwable $error) { $journal->workerError($error); }
            try { \App\Services\ServerMachine\Cloud\MachineMemberIpv6Sync::schedule(); }
            catch (Throwable $error) { $journal->workerError($error); }
        });
        $app->instance('events', $events);
        if ($directBinding !== null) $app->instance(DispatcherContract::class, $events);
        Facade::clearResolvedInstance('events');
        try {
            return $worker->setCache(Cache::store($dedicated ? 'array' : null))->daemon(Queue::operatorConnection(), Queue::OPERATOR_NAME,
                new WorkerOptions(memory: 128, timeout: Queue::JOB_TIMEOUT, sleep: 1, maxTries: 1, maxJobs: 100, maxTime: 900));
        } catch (Throwable $error) {
            try { $journal->workerError($error); } catch (Throwable) { /* Leave the prior durable state intact. */ }
            throw $error;
        } finally {
            try {
                if ($dedicated) $app->forgetInstance(Heartbeat::class);
                // The dedicated key expires naturally; its ACL does not grant DEL.
                if (!$dedicated && Cache::get(Queue::OPERATOR_HEARTBEAT) === $owner) Cache::forget(Queue::OPERATOR_HEARTBEAT);
            } finally {
                $app->instance('events', $original);
                if ($directBinding !== null) $app->instance(DispatcherContract::class, $directBinding);
                Facade::clearResolvedInstance('events');
            }
        }
    }
}
