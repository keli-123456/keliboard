<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Services\ServerMachine\Cloud\CloudException;
use App\Services\ServerMachine\Cloud\MachineFailoverOperator;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;

final class MachineFailoverOperatorController extends Controller
{
    public function preview(Request $request, MachineFailoverOperator $operator)
    {
        return $this->run($request, ['service_id' => 'required|integer|min:1', 'service_revision' => 'required|integer|min:1',
            'planned_member_id' => 'required_with:retry_default|integer|min:1',
            'retry_default' => 'sometimes|required|boolean'],
            fn ($input, $admin) => $operator->preview((int) $input['service_id'], (int) $input['service_revision'], $admin,
                isset($input['planned_member_id']) ? (int) $input['planned_member_id'] : null,
                (bool) ($input['retry_default'] ?? false)));
    }

    public function start(Request $request, MachineFailoverOperator $operator)
    {
        return $this->run($request, ['service_id' => 'required|integer|min:1', 'confirmation' => 'required|string|max:4096', 'confirmed' => 'required|accepted'],
            fn ($input, $admin) => $operator->start((int) $input['service_id'], $input['confirmation'], $admin));
    }

    public function automatic(Request $request, \App\Services\ServerMachine\Cloud\MachineFailoverServiceAuto $auto)
    {
        return $this->run($request, ['service_id' => 'required|integer|min:1', 'service_revision' => 'required|integer|min:1',
            'generation' => 'required|integer|min:0', 'enabled' => 'required|boolean',
            'first_confirmation' => ['sometimes','required','string','regex:/^\d{10}\.[a-f0-9]{64}$/D']],
            fn ($input, $admin) => $auto->configure((int) $input['service_id'], (int) $input['service_revision'],
                (int) $input['generation'], (bool) $input['enabled'], $admin, $input['first_confirmation'] ?? null));
    }

    public function interval(Request $request, \App\Services\ServerMachine\Cloud\MachineFailoverServiceAuto $auto)
    {
        return $this->run($request, ['service_id' => 'required|integer|min:1', 'service_revision' => 'required|integer|min:1',
            'generation' => 'required|integer|min:0', 'expected_interval' => 'required|integer|min:1', 'seconds' => 'required|integer|between:60,86400'],
            fn ($input, $admin) => $auto->interval((int) $input['service_id'], (int) $input['service_revision'],
                (int) $input['generation'], (int) $input['expected_interval'], (int) $input['seconds'], $admin));
    }

    public function receipt(Request $request, MachineFailoverOperator $operator)
    {
        return $this->run($request, ['service_id' => 'required|integer|min:1', 'request_id' => 'required|regex:/^[a-f0-9]{32}$/D'],
            fn ($input, $admin) => $operator->receipt((int) $input['service_id'], $input['request_id'], $admin));
    }

    public function reviewEnrollment(Request $request, MachineFailoverOperator $operator)
    {
        return $this->run($request, array_fill_keys(['service_id','service_revision','set_id','set_revision'],'required|integer|min:1'),
            fn ($input, $admin) => $operator->reviewEnrollment((int)$input['service_id'], (int)$input['service_revision'],
                (int)$input['set_id'], (int)$input['set_revision'], $admin));
    }

    public function enroll(Request $request, MachineFailoverOperator $operator)
    {
        return $this->run($request, ['service_id' => 'required|integer|min:1', 'confirmation' => 'required|string|max:4096', 'confirmed' => 'required|accepted'],
            fn ($input, $admin) => $operator->enroll((int) $input['service_id'], $input['confirmation'], $admin));
    }

    private function run(Request $request, array $rules, callable $work)
    {
        abort_unless($request->user()?->is_admin && !$request->user()->banned, 403);
        try {
            if (array_diff(array_keys($request->all()), array_keys($rules))) throw new CloudException('invalid_operator_request');
            $result = $work($request->validate($rules), (int) $request->user()->id);
            if (($result['status'] ?? null) === 'not_dispatched' && isset($result['request_id'])) {
                return response()->json(['message' => 'operator_start_busy', 'dispatched' => false,
                    'request_id' => $result['request_id']], 409)->header('Cache-Control', 'no-store');
            }
            return $this->success($result)->header('Cache-Control', 'no-store');
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'busy'], 409);
        } catch (CloudException $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }
    }
}
