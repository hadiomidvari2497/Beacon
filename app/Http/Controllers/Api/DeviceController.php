<?php

namespace App\Http\Controllers\Api;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DeviceController
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Device::withCount('sources')->latest()->paginate(25),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'hostname' => ['nullable', 'string', 'max:255'],
            'platform' => ['required', 'string', 'max:50'],
            'ip_address' => ['nullable', 'ip', 'required_if:availability_method,icmp'],
            'availability_method' => ['sometimes', 'in:agent,icmp'],
            'metadata' => ['nullable', 'array'],
        ]);

        $secret = Str::random(64);
        $device = Device::create([
            ...$data,
            'uuid' => (string) Str::uuid(),
            'agent_token_hash' => hash('sha256', $secret),
        ]);

        return response()->json([
            'data' => $device->loadCount('sources'),
            'agent_token' => $secret,
            'token_notice' => 'Store this token securely. It will not be shown again.',
        ], 201);
    }

    public function show(Device $device): JsonResponse
    {
        return response()->json(['data' => $device->load('sources')]);
    }

    public function update(Request $request, Device $device): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'hostname' => ['sometimes', 'nullable', 'string', 'max:255'],
            'platform' => ['sometimes', 'required', 'string', 'max:50'],
            'ip_address' => ['sometimes', 'nullable', 'ip'],
            'availability_method' => ['sometimes', 'required', 'in:agent,icmp'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'disabled' => ['sometimes', 'boolean'],
            'approved' => ['sometimes', 'boolean', 'accepted'],
        ]);

        $availabilityMethod = $data['availability_method'] ?? $device->availability_method;
        $ipAddress = array_key_exists('ip_address', $data) ? $data['ip_address'] : $device->ip_address;
        if ($availabilityMethod === 'icmp' && blank($ipAddress)) {
            throw ValidationException::withMessages([
                'ip_address' => 'An IP address is required for ICMP monitoring.',
            ]);
        }

        if (array_key_exists('disabled', $data)) {
            $device->disabled_at = $data['disabled'] ? ($device->disabled_at ?? now()) : null;
            unset($data['disabled']);
        }

        if (array_key_exists('approved', $data)) {
            $device->enrollment_status = 'approved';
            unset($data['approved']);
        }

        $device->fill($data)->save();

        return response()->json(['data' => $device->fresh()->loadCount('sources')]);
    }

    public function destroy(Device $device): JsonResponse
    {
        $device->delete();

        return response()->json(status: 204);
    }

    public function rotateToken(Device $device): JsonResponse
    {
        abort_if($device->disabled_at !== null, 409, 'Disabled devices cannot receive a new token.');

        $secret = Str::random(64);
        $device->forceFill(['agent_token_hash' => hash('sha256', $secret)])->save();

        return response()->json([
            'agent_token' => $secret,
            'token_notice' => 'The previous token is now invalid. Store this token securely; it will not be shown again.',
        ]);
    }

    public function heartbeat(Request $request): JsonResponse
    {
        /** @var Device $device */
        $device = $request->attributes->get('beaconDevice');
        $data = $request->validate([
            'agent_version' => ['sometimes', 'nullable', 'string', 'max:50'],
            'health' => ['sometimes', 'nullable', 'array'],
        ]);

        $health = $data['health'] ?? null;
        // Health is a small status snapshot; anything large is not from our agent and is ignored.
        if ($health !== null && strlen((string) json_encode($health)) > 16000) {
            $health = null;
        }

        $device->forceFill([
            'last_seen_at' => now(),
            'ip_address' => $device->ipFromAgent($request->ip()),
            'agent_version' => $data['agent_version'] ?? $device->agent_version,
            ...($health !== null ? ['agent_health' => $health, 'agent_health_at' => now()] : []),
        ])->save();

        return response()->json([
            'status' => 'ok',
            'device_uuid' => $device->uuid,
            'enrollment_status' => $device->enrollment_status,
            'last_seen_at' => $device->last_seen_at,
        ]);
    }
}
