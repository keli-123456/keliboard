<?php

namespace App\Console;

use App\Services\Backup\BackupService;
use App\Services\Plugin\PluginManager;
use App\Utils\CacheKey;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param \Illuminate\Console\Scheduling\Schedule $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule): void
    {
        Cache::put(CacheKey::get('SCHEDULE_LAST_CHECK_AT', null), time());
        // v2board
        $schedule->command('xboard:statistics')->dailyAt('0:10')->onOneServer();
        // check
        $schedule->command('check:order')->everyMinute()->onOneServer();
        $schedule->command('machines:advance-rollouts')->everyMinute()->onOneServer()->withoutOverlapping(2);
        $schedule->command('machines:dns-sync')->everyMinute()->onOneServer()->withoutOverlapping(2);
        $schedule->command('nodes:sync-cloudflare')->everyMinute()->onOneServer()->withoutOverlapping(6)->runInBackground();
        $schedule->command('machines:advance-notices')->everyMinute()->onOneServer()->withoutOverlapping(2);
        if (config('machine_failover.observe_enabled') === true) {
            $schedule->command('machines:observe-failover')->everyFiveSeconds()->onOneServer()->withoutOverlapping(2);
        }
        if (config('machine_failover.preview_enabled') === true) {
            $schedule->command('machines:preview-failover')->everyMinute()->onOneServer()->withoutOverlapping(2)->runInBackground();
        }
        if (config('machine_failover.runner_enabled') === true) {
            $schedule->command('machines:advance-native-failover')->everyMinute()->onOneServer()->withoutOverlapping(2);
        }
        if (config('machine_failover.admission_enabled') === true) {
            $schedule->command('machines:admit-failover')->everyMinute()->onOneServer()->withoutOverlapping(2)->runInBackground();
            $initial = config('machine_failover.initial_sources', []);
            if (is_array($initial)) foreach (array_slice(array_keys($initial), 0, 5) as $service) {
                if (!is_int($service) || $service < 1) continue;
                $schedule->command('machines:seed-failover-sources', [$service])->everyMinute()->onOneServer()->withoutOverlapping(2)->runInBackground();
            }
        }
        // A stop survives worker death even while native execution remains disabled.
        $schedule->command('machines:advance-native-failover', ['--stops-only' => true])->everyMinute()->onOneServer()->withoutOverlapping(2);
        $schedule->command('check:commission')->everyMinute()->onOneServer();
        $schedule->command('agent-profit:settle')->everyFiveMinutes()->onOneServer()->withoutOverlapping(10);
        $schedule->command('check:ticket')->everyMinute()->onOneServer();
        $schedule->command('renew:auto')->everyMinute()->onOneServer()->withoutOverlapping(5);
        $schedule->command('message-dispatch:release', ['--limit' => 200])->everyMinute()->onOneServer()->withoutOverlapping(1);
        $schedule->command('message-dispatch:recover-stuck', ['--limit' => 200])->everyFiveMinutes()->onOneServer()->withoutOverlapping(4);
        $schedule->command('admin-operations:recover-stale', ['--limit' => 100])->everyFiveMinutes()->onOneServer()->withoutOverlapping(4);
        $schedule->command('admin-operations:cleanup', ['--limit' => 2000])->dailyAt('3:15')->onOneServer()->withoutOverlapping(30);
        // reset
        $schedule->command('reset:traffic')->everyMinute()->onOneServer()->withoutOverlapping(5);
        $schedule->command('reset:log')->daily()->onOneServer();
        $schedule->command('check:node-realtime-alert')->everyFiveMinutes()->onOneServer()->withoutOverlapping(4);
        // user sync (users_revision)
        $schedule->command('usersync:reconcile')->everyMinute()->onOneServer()->withoutOverlapping(2);
        $schedule->command('traffic-batches:recover', ['--limit' => 200])->everyMinute()->onOneServer()->withoutOverlapping(1);
        $schedule->command('usersync:cleanup')->dailyAt('3:10')->onOneServer();
        $schedule->command('marketing:scan')->everyTenMinutes()->onOneServer()->withoutOverlapping(8);
        $schedule->command('spam-registration:scan')->hourly()->onOneServer()->withoutOverlapping(50);
        $schedule->command('machines:reconcile-inventory')->hourly()->onOneServer()->withoutOverlapping(180)->runInBackground();
        $schedule->command('machines:prune-failover-history')->hourlyAt(17)->onOneServer()->withoutOverlapping(30)->runInBackground();
        $schedule->command('subscription-proxy:probe')->everyMinute()->onOneServer()->withoutOverlapping(2);
        $schedule->command('website-proxy:probe')->everyMinute()->onOneServer()->withoutOverlapping(2);
        $schedule->command('domain-health:scan')->everyFiveMinutes()->onOneServer()->withoutOverlapping(10);
        $schedule->command('ai-diagnostics:scan')->hourly()->onOneServer()->withoutOverlapping(50);
        $schedule->command('subscription-ai:advance')->everyMinute()->onOneServer()->withoutOverlapping(2);
        $schedule->command('machine-risk:advance')->everyMinute()->onOneServer()->withoutOverlapping(2);
        // send
        $schedule->command('send:remindMail', ['--force'])->dailyAt('11:30')->onOneServer();
        // horizon metrics
        $schedule->command('horizon:snapshot')->everyFiveMinutes()->onOneServer();
        $schedule->command('xboard:queue-health', ['--log'])->everyMinute()->onOneServer()->withoutOverlapping(1);
        $this->scheduleDatabaseBackup($schedule);
        $schedule->command('cleanup:expired-online-status')->everyMinute()->onOneServer()->withoutOverlapping(4);
        $schedule->command('cleanup:ticket-ai-logs')->dailyAt('3:40')->onOneServer()->withoutOverlapping();
        $schedule->command('cleanup:ticket')->dailyAt('3:20')->onOneServer()->withoutOverlapping();
        $schedule->command('cleanup:analytics')->dailyAt('3:25')->onOneServer()->withoutOverlapping(30);
        if (config('tickets.attachments.prewarm_schedule', false)) {
            $schedule->command('ticket:prewarm-thumbnails', [
                '--chunk' => max(50, (int) config('tickets.attachments.prewarm_schedule_chunk', 200)),
                '--limit' => max(0, (int) config('tickets.attachments.prewarm_schedule_limit', 500)),
            ])->dailyAt('3:35')->onOneServer()->withoutOverlapping();
        }

        try {
            \App\Services\RiskCenter\SubscriptionPolicy::engine()?->registerRiskSchedule($schedule);
        } catch (Throwable $e) {
            // An unready subscription policy must not prevent unrelated jobs from being scheduled.
            Log::error('Built-in subscription risk schedule unavailable', ['error_type' => $e::class]);
        }
        app(PluginManager::class)->registerPluginSchedules($schedule);

    }

    private function scheduleDatabaseBackup(Schedule $schedule): void
    {
        try {
            $settings = app(BackupService::class)->settings();
        } catch (Throwable $e) {
            Log::channel('backup')->warning('Failed to load automatic backup schedule settings', [
                'error' => $e->getMessage(),
            ]);
            return;
        }

        if (!($settings['enabled'] ?? false)) {
            return;
        }

        $schedule->command('backup:database', [
            ($settings['upload'] ?? false) ? 'true' : 'false',
            '--disk' => (string) ($settings['remote_disk'] ?? 'google_cloud'),
            '--keep' => (int) ($settings['keep'] ?? 7),
            '--trigger' => 'schedule',
        ])
            ->dailyAt((string) ($settings['time'] ?? '03:30'))
            ->onOneServer()
            ->withoutOverlapping(120);
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__ . '/Commands');

        try {
            app(PluginManager::class)->initializeEnabledPlugins();
        } catch (\Exception $e) {
        }
        require base_path('routes/console.php');
    }
}
