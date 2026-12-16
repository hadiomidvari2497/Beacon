<?php

namespace App\Http\Controllers\Api;

use App\Models\SavedSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SavedSearchController
{
    private const FILTER_KEYS = [
        'q', 'severity_max', 'device', 'activity', 'range', 'from', 'to',
        'src_ip', 'dst_ip', 'src_port', 'dst_port', 'action', 'policy_id',
    ];

    public function index(Request $request): JsonResponse
    {
        $items = SavedSearch::query()
            ->where('user_id', $request->user()->id)
            ->orderBy('name')
            ->get(['id', 'name', 'filters', 'created_at']);

        return response()->json(['data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge(['name' => trim((string) $request->input('name', ''))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:1', 'max:80', Rule::unique('saved_searches', 'name')->where(fn ($query) => $query->where('user_id', $request->user()->id))],
            'filters' => ['required', 'array'],
            'filters.q' => ['nullable', 'string', 'max:200'],
            'filters.severity_max' => ['nullable', 'integer', 'between:0,7'],
            'filters.device' => ['nullable', 'string', 'max:64'],
            'filters.activity' => ['nullable', 'string', 'max:32'],
            'filters.range' => ['nullable', Rule::in(['15m', '1h', '24h', '7d', 'all', 'custom'])],
            'filters.from' => ['nullable', 'date'],
            'filters.to' => ['nullable', 'date'],
            'filters.src_ip' => ['nullable', 'ip'],
            'filters.dst_ip' => ['nullable', 'ip'],
            'filters.src_port' => ['nullable', 'integer', 'between:0,65535'],
            'filters.dst_port' => ['nullable', 'integer', 'between:0,65535'],
            'filters.action' => ['nullable', 'string', 'max:32'],
            'filters.policy_id' => ['nullable', 'integer', 'min:0'],
        ]);

        $filters = array_intersect_key($data['filters'], array_flip(self::FILTER_KEYS));
        $filters = array_filter($filters, static fn ($value) => $value !== null && $value !== '');

        $saved = SavedSearch::query()->create([
            'user_id' => $request->user()->id,
            'name' => trim($data['name']),
            'filters' => $filters,
        ]);

        return response()->json(['data' => $saved->only(['id', 'name', 'filters', 'created_at'])], 201);
    }

    public function destroy(Request $request, int $savedSearch): JsonResponse
    {
        $item = SavedSearch::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($savedSearch);
        $item->delete();

        return response()->json(null, 204);
    }
}
