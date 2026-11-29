<?php
namespace App\Services\ServerMachine\Cloud;

use App\Models\MachineCloudAccount;

interface CloudClient
{
    public function inventory(MachineCloudAccount $account, int $page): array;
    public function instance(MachineCloudAccount $account, string $id): array;
}
