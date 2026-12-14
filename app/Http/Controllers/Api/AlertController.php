<?php

namespace App\Http\Controllers\Api;

use App\Models\Alert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AlertController
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['fired', 'firing', 'resolved'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $page = Alert::query()
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->orderByDesc('fired_at')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 50));

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'open' => Alert::query()->where('status', 'firing')->count(),
            ],
        ]);
    }
}
