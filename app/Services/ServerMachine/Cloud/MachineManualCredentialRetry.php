<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineProvisionTask as Task;

final class MachineManualCredentialRetry
{
    public static function pending(Task $task): ?array
    {
        $p = $task->evidence['manual_denied_post'] ?? [];
        $failure = $p['failure'] ?? [];
        if (!$task->dispatched_at || !self::emptyIdentity($task) || !self::denied($failure)
            || ($failure['provider'] ?? null) !== ($task->payload['plan']['provider'] ?? 'linode')
            || !hash_equals(self::seal($task,'create',$failure), $p['seal'] ?? '')) return null;
        return $failure;
    }

    public static function denied(array $failure): bool
    {
        return ($failure['outcome'] ?? null) === 'rejected' && ($failure['rotation_candidate'] ?? null) === true
            && ($failure['requires_review'] ?? null) === false
            && in_array($failure['kind'] ?? null, ['auth_invalid','permission_denied','billing_locked','quota_exhausted'], true)
            && in_array($failure['http_status'] ?? null, [400,401,402,403,422], true);
    }

    public static function emptyIdentity(Task $task): bool
    {
        return $task->external_id === null && $task->provider_created_at === null && $task->bootstrap_at === null && $task->bootstrap_state === null
            && empty($task->public_ips) && empty($task->evidence['first_resource_id']);
    }

    // A preflight stopped before the durable dispatch boundary. This is never
    // a rotation proof for a POST, even if the provider returned the same 422.
    public static function refusedPreflight(Task $task): bool
    {
        $failure = $task->evidence['credential_failure'] ?? [];
        return $task->status === 'failed' && $task->reason === 'provider_rejected'
            && $task->dispatched_at === null && self::emptyIdentity($task)
            && ($task->evidence['credential_failure_operation'] ?? null) === 'preflight'
            && ($failure['provider'] ?? null) === ($task->payload['plan']['provider'] ?? 'linode')
            && ($failure['outcome'] ?? null) === 'rejected'
            && CloudFailurePolicy::unclassified422($failure['kind'] ?? '', $failure['http_status'] ?? null);
    }

    public static function seal(Task $task, string $phase, array $failure): string
    {
        return hash('sha256', MachineIntentJson::encode([$task->id,$task->account_id,$task->account_revision,$task->plan_hash,
            $task->marker,$task->dispatched_at,$phase,$failure]));
    }

    public static function proven(Task $task): bool
    {
        $e = $task->evidence ?? []; $phase = $e['credential_failure_operation'] ?? '';
        $failure = $e['credential_failure'] ?? [];
        return $task->status === 'failed' && self::emptyIdentity($task) && self::denied($failure)
            && ($failure['provider'] ?? null) === ($task->payload['plan']['provider'] ?? 'linode')
            && $phase === ($task->dispatched_at ? 'create' : 'preflight')
            && hash_equals(self::seal($task,$phase,$failure), $e['manual_no_create'] ?? '');
    }
}
