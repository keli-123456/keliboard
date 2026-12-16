<?php

declare(strict_types=1);

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount as Account;
use App\Models\MachineFailoverMember as Member;
use App\Models\MachineFailoverPolicy as Policy;

/** One local snapshot per scan, never a dispatch permit or a provider preflight. */
final class MachineFailoverReadiness
{
    private array $capacity = [];

    public function __construct(private MachineFailoverCredentials $credentials, private MachineCloudCredentialHealth $health,
        private MachineProvisionLimits $limits) {}

    public function check(int $service): ?string
    {
        $members = Member::where('service_id', $service)->where('enabled', true)->get();
        $policies = Policy::whereIn('id', $members->pluck('policy_id'))->get()->keyBy('id');
        $issue = null;
        foreach ($members as $member) {
            if ($member->auto_task_id || $member->credential_wait_task_id) continue;
            $policy = $policies->get($member->policy_id);
            $reason = $policy && $policy->revision === $member->policy_revision
                ? $this->policy($policy) : 'config_changed';
            if (!$reason) continue;
            if (!$issue || MachineFailoverServiceAuto::transient($issue)) $issue = $reason;
        }
        return $issue;
    }

    public function policy(Policy $policy): ?string
    {
        try {
            $provider = $this->credentials->provider($policy);
            if (!$provider || !MachineProvisionProviders::validTemplateIds($provider, (string)$policy->region,
                (string)$policy->size, (string)$policy->image)) return 'template_unavailable';
            $ids = $this->credentials->ids($policy);
            $blocked = [];
            foreach (Account::whereIn('id', $ids)->get() as $account) {
                if ($account->provider !== $provider || (!$this->credentials->grouped($policy)
                    && $account->revision !== $policy->account_revision)) return 'account_changed';
                $health = $this->health->status($account, $policy->only(['region','size','image']));
                if (!$health['available']) return 'readiness_unconfirmed';
                if (!$health['eligible']) {
                    $blocked[] = $health['state'] === 'cooldown' && $health['retry_at'] ? 'credential_cooldown' : 'waiting_for_credential';
                    continue;
                }
                // Cache only within this diagnostic. The real selection and POST take fresh quota reads.
                if (!array_key_exists($account->id, $this->capacity)) {
                    try {
                        $this->limits->assertAvailable($account);
                        $this->capacity[$account->id] = null;
                    } catch (CloudException $error) {
                        $this->capacity[$account->id] = match ($error->getMessage()) {
                            'task_active' => 'capacity_busy',
                            'daily_budget', 'credential_capacity_full', 'candidate_cleanup_unconfirmed' => $error->getMessage(),
                            default => 'readiness_unconfirmed',
                        };
                    }
                }
                if (!$this->capacity[$account->id]) return null;
                $blocked[] = $this->capacity[$account->id];
            }
            foreach (['capacity_busy','credential_cooldown','daily_budget','candidate_cleanup_unconfirmed',
                'readiness_unconfirmed','credential_capacity_full'] as $code)
                if (in_array($code, $blocked, true)) return $code;
            return 'waiting_for_credential';
        } catch (CloudException $error) {
            return in_array($error->getMessage(), ['credential_group_empty','group_missing'], true)
                ? 'waiting_for_credential' : 'readiness_unconfirmed';
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return 'readiness_unconfirmed';
        }
    }
}
