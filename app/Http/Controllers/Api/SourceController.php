<?php

namespace App\Http\Controllers\Api;

use App\Models\Device;
use App\Models\Source;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SourceController
{
    private const TYPES = ['syslog', 'windows_event', 'linux_journald', 'file', 'api', 'webhook'];

    public function index(Device $device): JsonResponse
    {
        return response()->json(['data' => $device->sources()->latest()->paginate(25)]);
    }

    public function store(Request $request, Device $device): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', 'string', 'in:'.implode(',', self::TYPES)],
            'status' => ['sometimes', 'in:active,paused'],
            'config' => ['sometimes', 'nullable', 'array'],
        ]);

        $source = $device->sources()->create($data);

        return response()->json(['data' => $source], 201);
    }

    public function update(Request $request, Device $device, Source $source): JsonResponse
    {
        abort_unless($source->device_id === $device->id, 404);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'type' => ['sometimes', 'required', 'string', 'in:'.implode(',', self::TYPES)],
            'status' => ['sometimes', 'required', 'in:active,paused'],
            'config' => ['sometimes', 'nullable', 'array'],
        ]);

        $source->update($data);

        return response()->json(['data' => $source->fresh()]);
    }

    public function destroy(Device $device, Source $source): JsonResponse
    {
        abort_unless($source->device_id === $device->id, 404);

        $source->delete();

        return response()->json(status: 204);
    }
}
