<?php

namespace Plugin\SubscriptionControl;

use App\Services\Plugin\AbstractPlugin;
use App\Services\RiskCenter\SubscriptionChecks;
use App\Services\RiskCenter\SubscriptionPolicy;
use Illuminate\Console\Scheduling\Schedule;

/** Legacy adapter, inactive once the panel owns the subscription policy. */
class Plugin extends AbstractPlugin
{
    use SubscriptionChecks {
        checkSubscribeAccess as private legacyAccess;
        attachSubscribeNotice as private legacyNotice;
    }

    public function checkSubscribeAccess($servers, $user, $request)
    {
        return SubscriptionPolicy::builtin() ? $servers : $this->legacyAccess($servers, $user, $request);
    }

    public function attachSubscribeNotice($subscribe)
    {
        return SubscriptionPolicy::builtin() ? $subscribe : $this->legacyNotice($subscribe);
    }

    public function boot(): void
    {
        if (SubscriptionPolicy::builtin()) return;
        $this->filter('client.subscribe.access', [$this, 'checkSubscribeAccess'], 5);
        $this->filter('user.subscribe.response', [$this, 'attachSubscribeNotice'], 5);
    }

    public function schedule(Schedule $schedule): void
    {
        if (!SubscriptionPolicy::builtin()) $this->registerRiskSchedule($schedule);
    }
}
