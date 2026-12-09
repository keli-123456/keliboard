<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Services\ServerMachine\Cloud\CloudEgressSettings;
use App\Services\ServerMachine\Cloud\CloudEgressTransport;
use App\Services\ServerMachine\Cloud\CloudException;
use Illuminate\Http\Request;

final class MachineCloudEgressController extends Controller
{
    public function __construct(private CloudEgressSettings $settings) {}

    private function run(Request $request, callable $work)
    {
        abort_unless($request->user()?->is_admin, 403);
        try {
            return $this->success($work())->header('Cache-Control', 'no-store');
        } catch (CloudException $e) {
            return response()->json(['message'=>$e->getMessage()], $e->getMessage() === 'config_changed' ? 409 : 422);
        }
    }

    private function draft(Request $request): array
    {
        return $this->settings->draft($request->validate([
            'revision'=>'required|integer|min:1', 'enabled'=>'required|boolean', 'fallback'=>'required|boolean',
            'scheme'=>'required|in:socks5,http,https', 'port'=>'required|integer|between:1,65535',
            'host'=>'nullable|string|max:253', 'username'=>'nullable|string|max:255|not_regex:/[\x00-\x1f\x7f:]/',
            'password'=>'nullable|string|max:255|not_regex:/[\x00-\x1f\x7f]/', 'clear_password'=>'sometimes|boolean',
        ]));
    }

    public function show(Request $r)
    {
        return $this->run($r, fn () => $this->settings->present($this->settings->read()));
    }

    public function save(Request $r)
    {
        return $this->run($r, fn () => $this->settings->save($this->draft($r), (int)$r->user()->id));
    }

    public function probe(Request $r, CloudEgressTransport $transport)
    {
        return $this->run($r, fn () => $transport->probe($this->draft($r)));
    }
}
