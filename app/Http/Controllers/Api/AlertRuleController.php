<?php

namespace App\Http\Controllers\Api;

use App\Models\AlertRule;
use App\Models\NotificationChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AlertRuleController
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => AlertRule::query()->orderBy('id')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(['data' => AlertRule::create($this->validated($request))], 201);
    }

    public function update(Request $request, AlertRule $rule): JsonResponse
    {
        $rule->update($this->validated($request));

        return response()->json(['data' => $rule->fresh()]);
    }

    public function destroy(AlertRule $rule): JsonResponse
    {
        $rule->delete();

        return response()->json(null, 204);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'type' => ['required', Rule::in(AlertRule::TYPES)],
            'enabled' => ['sometimes', 'boolean'],
            'severity' => ['required', Rule::in(AlertRule::SEVERITIES)],
            'conditions' => ['nullable', 'array'],
            'conditions.activity' => ['nullable', 'string', 'max:32'],
            'conditions.severity_max' => ['nullable', 'integer', 'between:0,7'],
            'conditions.q' => ['nullable', 'string', 'max:200'],
            'conditions.device_id' => ['nullable', 'integer', 'exists:devices,id'],
            'conditions.hostname' => ['nullable', 'string', 'max:255'],
            'group_by' => ['nullable', Rule::in(AlertRule::GROUP_BY)],
            'threshold' => ['required', 'integer', 'between:1,100000'],
            'window_minutes' => ['required', 'integer', 'between:1,1440'],
            'cooldown_minutes' => ['required', 'integer', 'between:0,10080'],
            'channel_ids' => ['nullable', 'array'],
            'channel_ids.*' => ['integer', Rule::exists(NotificationChannel::class, 'id')],
        ]);

        $data['conditions'] = array_filter(
            array_intersect_key($data['conditions'] ?? [], array_flip(AlertRule::CONDITION_KEYS)),
            static fn ($value) => $value !== null && $value !== '',
        );
        $data['channel_ids'] = array_values(array_map('intval', $data['channel_ids'] ?? []));

        return $data;
    }
}
