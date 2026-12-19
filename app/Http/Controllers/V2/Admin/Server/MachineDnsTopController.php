<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\ServerMachine;
use App\Models\User;
use App\Services\ServerMachine\MachineDnsTicket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;

final class MachineDnsTopController extends Controller
{
    public function ticket(Request $request, MachineDnsTicket $tickets)
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();
        $origin = $request->getSchemeAndHttpHost();
        abort_unless($request->isSecure() && $request->header('Origin') === $origin
            && $user instanceof User && $token instanceof PersonalAccessToken
            && $tickets->allowed($token, (int) $user->id), 403);
        $input = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'installation_id' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/D'],
        ]);
        $machine = ServerMachine::findOrFail($input['id']);
        abort_unless($machine->is_active, 409);
        $key = 'machine-dns-top:admin:' . $user->id;
        abort_if(RateLimiter::tooManyAttempts($key, 30), 429);
        RateLimiter::hit($key, 60);
        $data = $tickets->issue($machine, $input['installation_id'], $token, $origin);
        return response()->json(['status' => 'success', 'data' => $data])
            ->header('Cache-Control', 'private, no-store');
    }
}
