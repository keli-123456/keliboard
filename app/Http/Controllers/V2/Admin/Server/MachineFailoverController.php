<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverExistingSource;
use App\Services\ServerMachine\Cloud\MachineFailoverPolicyService;
use App\Services\ServerMachine\Cloud\MachineFailoverObserver;
use App\Services\ServerMachine\Cloud\MachineReplacementService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;

class MachineFailoverController extends Controller
{
    private function run(Request $request, callable $work)
    {
        abort_unless($request->user()?->is_admin && !$request->user()->banned, 403);
        try { return $this->success($work()); }
        catch (LockTimeoutException) { return response()->json(['message' => 'busy'], 409); }
        catch (CloudException $error) { return response()->json(['message' => $error->getMessage()], 422); }
    }

    public function fetch(Request $request, MachineFailoverPolicyService $service)
    {
        return $this->run($request, fn () => $service->overview());
    }

    public function catalog(Request $request, \App\Services\ServerMachine\Cloud\MachineCloudCatalog $service)
    {
        return $this->run($request, function () use ($request, $service) {
            if (array_diff(array_keys($request->all()), ['credential_group_id', 'provider', 'refresh'])) throw new CloudException('invalid_policy');
            $v = $request->validate(['credential_group_id' => 'required|integer|min:1', 'provider' => 'required|in:linode,digitalocean,vultr', 'refresh' => 'nullable|boolean']);
            return $service->read((int) $v['credential_group_id'], $v['provider'], (bool) ($v['refresh'] ?? false));
        });
    }

    public function replacements(Request $request, MachineReplacementService $service)
    {
        return $this->run($request, fn () => $service->overview());
    }

    public function existingSource(Request $request, MachineFailoverExistingSource $sources)
    {
        return $this->run($request, function () use ($request, $sources) {
            $v = $request->validate(['machine_id' => 'required|integer|min:1', 'policy_id' => 'sometimes|required|integer|min:1',
                'service_id' => 'sometimes|required|integer|min:1']);
            return $sources->inspect((int) $v['machine_id'], isset($v['policy_id']) ? (int) $v['policy_id'] : null,
                service: isset($v['service_id']) ? (int) $v['service_id'] : null);
        });
    }

    public function save(Request $request, MachineFailoverPolicyService $service)
    {
        return $this->run($request, fn () => $service->save($request->all(), (int) $request->user()->id));
    }

    public function drop(Request $request, MachineFailoverPolicyService $service)
    {
        return $this->run($request, function () use ($request, $service) {
            $input = $request->validate(['id' => 'required|integer|min:1', 'expected_revision' => 'required|integer|min:1', 'confirmed' => 'required|accepted']);
            $service->drop($input['id'], $input['expected_revision'], (int) $request->user()->id);
            return true;
        });
    }

    public function rehearse(Request $request, MachineFailoverPolicyService $service)
    {
        return $this->run($request, function () use ($request, $service) {
            $input = $request->validate(['id' => 'required|integer|min:1', 'expected_revision' => 'required|integer|min:1',
                'scenario' => 'required|in:current,initial_setup,agent_stale,ipv4_unreachable']);
            return $service->rehearse($input['id'], $input['expected_revision'], $input['scenario']);
        });
    }

    public function history(Request $request, MachineFailoverObserver $observer)
    {
        return $this->run($request, function () use ($request, $observer) {
            $input = $request->validate(['id' => 'required|integer|min:1', 'expected_revision' => 'required|integer|min:1']);
            return $observer->history($input['id'], $input['expected_revision']);
        });
    }
}
