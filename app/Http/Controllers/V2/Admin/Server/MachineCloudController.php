<?php
namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineCloudService;
use App\Services\ServerMachine\Cloud\MachineCloudCleanup;
use App\Services\ServerMachine\Cloud\MachineFailoverPool;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;

class MachineCloudController extends Controller
{
    private function run(Request $request, MachineCloudService $service, callable $work, bool $requireReady = true)
    {
        abort_unless($request->user()?->is_admin, 403);
        try {
            if ($requireReady && !$service->available()) throw new CloudException('migration_required');
            return $this->success($work());
        } catch (LockTimeoutException) { return response()->json(['message' => 'busy'], 409); }
        catch (CloudException $error) { return response()->json(['message' => $error->getMessage()], 422); }
    }
    public function fetch(Request $request, MachineCloudService $service) { return $this->run($request, $service, fn () => $service->overview(), false); }
    public function pool(Request $request, MachineCloudService $service)
    {
        return $this->run($request, $service, function () use ($request) {
            $v = $request->validate(['expected_revision'=>'required|integer|min:1',
                'parallelism'=>'required|integer|between:1,'.MachineFailoverPool::MAX]);
            MachineFailoverPool::configure((int)$v['parallelism'], (int)$v['expected_revision'], (int)$request->user()->id);
            return true;
        });
    }

    public function cleanupPolicy(Request $request, MachineCloudService $service, MachineCloudCleanup $cleanup)
    {
        $v = $request->validate(['expected_revision' => 'required|integer|min:1', 'enabled' => 'required|boolean',
            'wait_hours' => 'required|integer|between:1,720', 'confirmed' => 'required|accepted']);
        return $this->run($request, $service, function () use ($v, $cleanup, $request) {
            $cleanup->settings((bool) $v['enabled'], (int) $v['wait_hours'], (int) $v['expected_revision'], (int) $request->user()->id);
            return true;
        });
    }
    public function cleanupMark(Request $request, MachineCloudService $service, MachineCloudCleanup $cleanup)
    {
        $v = $request->validate(['id' => 'required|integer|min:1', 'expected_revision' => 'required|integer|min:1',
            'retire' => 'required|boolean', 'confirmed' => 'required|accepted']);
        return $this->run($request, $service, function () use ($v, $cleanup, $request) {
            $cleanup->mark((int) $v['id'], (int) $v['expected_revision'], (bool) $v['retire'], (int) $request->user()->id);
            return true;
        });
    }
    public function account(Request $request, MachineCloudService $service)
    {
        $input = $request->validate(['id' => 'sometimes|integer|min:1', 'expected_revision' => 'required_with:id|integer|min:1',
            'provider' => 'sometimes|in:linode,digitalocean,vultr', 'group_id' => 'sometimes|nullable|integer|min:1',
            'name' => 'required|string|max:80', 'api_token' => 'nullable|string|max:4096',
            'provision_limits' => 'sometimes|array:max_instances,max_parallel,daily_limit',
            'provision_limits.max_instances' => 'required_with:provision_limits|integer|min:0|max:10000',
            'provision_limits.max_parallel' => 'required_with:provision_limits|integer|min:1|max:5',
            'provision_limits.daily_limit' => 'required_with:provision_limits|integer|min:0|max:1000']);
        return $this->run($request, $service, fn () => $service->saveAccount($input));
    }
    public function dropAccount(Request $request, MachineCloudService $service)
    {
        $input = $request->validate(['id' => 'required|integer|min:1', 'expected_revision' => 'required|integer|min:1', 'confirmed' => 'required|accepted']);
        return $this->run($request, $service, function () use ($service, $input) { $service->deleteAccount($input['id'], $input['expected_revision']); return true; });
    }
    public function refresh(Request $request, MachineCloudService $service)
    {
        $input = $request->validate(['id' => 'required|integer|min:1', 'page' => 'required|integer|min:1|max:100']);
        return $this->run($request, $service, function () use ($service, $input) { $service->refreshAccount($input['id'], $input['page']); return true; });
    }
    public function binding(Request $request, MachineCloudService $service)
    {
        $input = $request->validate(['id' => 'required|integer|min:1', 'expected_revision' => 'required|integer|min:1',
            'machine_id' => 'present|nullable|integer|min:1', 'installation_id' => 'required_with:machine_id|nullable|regex:/^[a-f0-9]{32}$/D', 'confirmed' => 'required|accepted']);
        return $this->run($request, $service, function () use ($service, $input) {
            $service->binding($input['id'], $input['expected_revision'], $input['machine_id'], $input['installation_id'] ?? null); return true;
        });
    }
    public function powerRetired(Request $request)
    {
        abort_unless($request->user()?->is_admin, 403);
        return response()->json(['message' => 'machine_power_retired'], 410);
    }
    public function verify(Request $request, MachineCloudService $service)
    {
        $input = $request->validate(['id' => 'required|integer|min:1', 'expected_revision' => 'required|integer|min:1', 'confirmed' => 'required|accepted']);
        return $this->run($request, $service, function () use ($service, $input) { $service->verifyRecovery($input['id'], $input['expected_revision']); return true; });
    }
}
