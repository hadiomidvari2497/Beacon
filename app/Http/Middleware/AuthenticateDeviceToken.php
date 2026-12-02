<?php

namespace App\Http\Middleware;

use App\Models\Device;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateDeviceToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $device = Device::find($request->route('device'));
        $secret = $request->header('X-Beacon-Agent-Token');

        if (
            ! $device ||
            ! is_string($secret) ||
            $secret === '' ||
            $device->disabled_at !== null ||
            ! hash_equals($device->agent_token_hash, hash('sha256', $secret))
        ) {
            return response()->json(['message' => 'Unauthenticated device.'], 401);
        }

        $request->attributes->set('beaconDevice', $device);

        return $next($request);
    }
}
