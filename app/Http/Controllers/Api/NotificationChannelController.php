<?php

namespace App\Http\Controllers\Api;

use App\Alerting\AlertEngine;
use App\Alerting\Notifier;
use App\Models\NotificationChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

class NotificationChannelController
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => NotificationChannel::query()->orderBy('id')->get()->map->toApi()->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, null);
        $channel = NotificationChannel::create($data);

        return response()->json(['data' => $channel->toApi()], 201);
    }

    public function update(Request $request, NotificationChannel $channel): JsonResponse
    {
        $data = $this->validated($request, $channel);
        $channel->update($data);

        return response()->json(['data' => $channel->fresh()->toApi()]);
    }

    public function destroy(NotificationChannel $channel): JsonResponse
    {
        $channel->delete();

        return response()->json(null, 204);
    }

    public function test(NotificationChannel $channel, Notifier $notifier): JsonResponse
    {
        try {
            $notifier->send(
                $channel,
                '✅ Beacon: پیام آزمایشی',
                'اگر این پیام را می‌بینید، کانال «'.$channel->name.'» درست تنظیم شده است.',
                'info',
                ['test' => true],
            );
        } catch (Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => mb_strimwidth(AlertEngine::redact($e->getMessage(), $channel->config ?? []), 0, 400, '…', 'UTF-8'),
            ], 422);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * @return array{name: string, type: string, enabled: bool, config: array<string, mixed>}
     */
    private function validated(Request $request, ?NotificationChannel $existing): array
    {
        $type = $existing?->type ?? $request->input('type');

        $base = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'type' => [$existing ? 'prohibited' : 'required', Rule::in(NotificationChannel::TYPES)],
            'enabled' => ['sometimes', 'boolean'],
        ]);

        $old = $existing?->config ?? [];

        $config = match ($type) {
            'telegram' => $request->validate([
                'config.bot_token' => [isset($old['bot_token']) ? 'nullable' : 'required', 'string', 'max:200'],
                'config.chat_id' => ['required', 'string', 'max:100'],
                'config.api_base' => ['nullable', 'url:http,https', 'max:255'],
                'config.proxy' => ['nullable', 'string', 'max:255'],
            ])['config'],
            'email' => $request->validate([
                'config.to' => ['required', 'array', 'min:1', 'max:10'],
                'config.to.*' => ['required', 'email', 'max:190'],
            ])['config'],
            'webhook' => $request->validate([
                'config.url' => ['required', 'url:http,https', 'max:500'],
                'config.secret' => ['nullable', 'string', 'max:200'],
            ])['config'],
            default => [],
        };

        // Secrets are write-only: a blank or masked value keeps the stored one.
        foreach (['bot_token', 'secret'] as $secret) {
            $given = $config[$secret] ?? null;
            if ($given === null || $given === '' || str_starts_with((string) $given, '••••')) {
                if (isset($old[$secret])) {
                    $config[$secret] = $old[$secret];
                } else {
                    unset($config[$secret]);
                }
            }
        }

        return [
            'name' => $base['name'],
            'type' => (string) $type,
            'enabled' => $base['enabled'] ?? ($existing?->enabled ?? true),
            'config' => array_filter($config, static fn ($value) => $value !== null && $value !== ''),
        ];
    }
}
