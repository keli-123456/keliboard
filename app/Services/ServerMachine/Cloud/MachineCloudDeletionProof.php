<?php

namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount as Account;
use App\Models\MachineProvisionTask as Task;

final class MachineCloudDeletionProof
{
    public function scope(Account $account, Task $task): string
    {
        if ($account->id !== $task->account_id || $account->revision !== $task->account_revision
            || !is_string($task->external_id) || !is_string($task->provider_created_at)
            || !MachineProvisionProviders::validInstanceId($account->provider, $task->external_id))
            throw new CloudException('credential_identity_changed');
        return MachineFailoverHandoverEvidence::hash([$account->provider, $account->id, $account->revision,
            app(MachineCloudCredentialHealth::class)->credentialKey($account), $task->external_id, $task->provider_created_at]);
    }

    /** A project-scoped 404 alone cannot distinguish deletion from lost access. */
    public function event(Account $account, Task $task, ?array $prior = null): array
    {
        $scope = $this->scope($account, $task);
        if ($prior !== null && (($prior['scope'] ?? null) !== $scope || !is_array($prior['event'] ?? null)))
            throw new CloudException('credential_identity_changed');
        $client = match ($account->provider) {
            'digitalocean' => app(DigitalOceanClient::class), 'vultr' => app(VultrClient::class),
            default => throw new CloudException('unsupported_provider'),
        };
        return ['scope' => $scope, 'event' => $client->destruction($account, $task->external_id,
            $task->provider_created_at, $prior['event'] ?? null)];
    }
}
