<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\MachineCloudAccount;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineInstanceLogins;
use Illuminate\Http\Request;

class MachineAccountInventoryController extends Controller
{
    private function admin(Request $request): int
    {
        $user = $request->user();
        abort_unless($user?->is_admin && !$user->banned, 403);
        return $user->id;
    }

    public function index(Request $request, MachineInstanceLogins $logins)
    {
        $this->admin($request);
        $in = $request->validate(['account_id' => 'required|integer|min:1', 'page' => 'sometimes|integer|min:1|max:10000']);
        return $this->success($logins->inventory(MachineCloudAccount::findOrFail($in['account_id']), (int) ($in['page'] ?? 1)));
    }

    public function retention(Request $request, MachineInstanceLogins $logins)
    {
        $this->admin($request);
        $in = $request->validate(['account_id' => 'required|integer|min:1', 'expected_revision' => 'required|integer|min:1', 'enabled' => 'required|boolean']);
        try {
            $logins->preference(MachineCloudAccount::findOrFail($in['account_id']), (int) $in['expected_revision'], (bool) $in['enabled']);
        } catch (CloudException $e) { return response()->json(['message' => $e->getMessage()], 409); }
        return $this->success(true);
    }

    public function reveal(Request $request, MachineInstanceLogins $logins)
    {
        $admin = $this->admin($request);
        abort_if($request->query->count() || !$request->isJson(), 400);
        $in = $request->validate(['account_id' => 'required|integer|min:1', 'resource_id' => 'required|integer|min:1', 'password' => 'required|string|max:1024']);
        $value = $logins->reveal($admin, (int) $in['account_id'], (int) $in['resource_id'], $in['password'], $request->ip());
        return $this->success(['password' => $value])->header('Cache-Control', 'no-store, private');
    }
}
