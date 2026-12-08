<?php

namespace App\Http\Controllers\Api;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Lets an installed endpoint agent register itself using only the server address.
 * The device is created "pending": it receives a token but nothing it sends is stored
 * until an operator approves it in the panel.
 */
class AgentEnrollmentController
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless(config('beacon.enrollment.enabled'), 403, 'Agent self-enrollment is disabled on this server.');

        $data = $request->validate([
            'machine_id' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,64}$/'],
            'hostname' => ['required', 'string', 'max:255'],
            'platform' => ['sometimes', 'string', 'max:50'],
            'os_version' => ['sometimes', 'nullable', 'string', 'max:150'],
            'agent_version' => ['sometimes', 'nullable', 'string', 'max:50'],
        ]);

        if (Device::where('machine_id', $data['machine_id'])->exists()) {
            return response()->json([
                'message' => 'This machine is already registered. Remove the device in Beacon or rotate its token, then reinstall the agent.',
            ], 409);
        }

        $pending = Device::where('enrollment_status', 'pending')->count();
        abort_if($pending >= (int) config('beacon.enrollment.max_pending'), 429, 'Too many devices are waiting for approval.');

        $secret = Str::random(64);
        $device = Device::create([
            'uuid' => (string) Str::uuid(),
            'name' => $data['hostname'],
            'hostname' => $data['hostname'],
            'platform' => $data['platform'] ?? 'Windows',
            'ip_address' => $request->ip(),
            'availability_method' => 'agent',
            'agent_version' => $data['agent_version'] ?? null,
            'agent_token_hash' => hash('sha256', $secret),
            'enrollment_status' => 'pending',
            'machine_id' => $data['machine_id'],
            'enrolled_at' => now(),
            'metadata' => ['os_version' => $data['os_version'] ?? null],
        ]);

        return response()->json([
            'device_id' => $device->id,
            'device_uuid' => $device->uuid,
            'agent_token' => $secret,
            'enrollment_status' => 'pending',
        ], 201);
    }
}
