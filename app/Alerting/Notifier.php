<?php

namespace App\Alerting;

use App\Models\NotificationChannel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;

/**
 * Delivers a message through one channel. Throws on failure so callers can record why.
 */
final class Notifier
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function send(NotificationChannel $channel, string $title, string $body, string $severity = 'warning', array $context = []): void
    {
        $config = $channel->config ?? [];

        match ($channel->type) {
            'telegram' => $this->telegram($config, $title, $body),
            'email' => $this->email($config, $title, $body),
            'webhook' => $this->webhook($config, $title, $body, $severity, $context),
            default => throw new InvalidArgumentException('Unknown channel type: '.$channel->type),
        };
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function telegram(array $config, string $title, string $body): void
    {
        $token = (string) ($config['bot_token'] ?? '');
        $chat = (string) ($config['chat_id'] ?? '');
        if ($token === '' || $chat === '') {
            throw new InvalidArgumentException('Telegram channel needs bot_token and chat_id.');
        }

        // Works with any Telegram-compatible Bot API (api_base), for example Bale.
        $base = rtrim((string) ($config['api_base'] ?? 'https://api.telegram.org'), '/');
        $request = Http::timeout(10)->acceptJson();
        if (! empty($config['proxy'])) {
            $request = $request->withOptions(['proxy' => (string) $config['proxy']]);
        }

        $request->post($base.'/bot'.$token.'/sendMessage', [
            'chat_id' => $chat,
            'text' => mb_strimwidth($title."\n\n".$body, 0, 3900, '…', 'UTF-8'),
            'disable_web_page_preview' => true,
        ])->throw();
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function email(array $config, string $title, string $body): void
    {
        $to = array_values(array_filter((array) ($config['to'] ?? [])));
        if ($to === []) {
            throw new InvalidArgumentException('Email channel needs at least one recipient.');
        }

        Mail::raw($body, function ($message) use ($to, $title): void {
            $message->to($to)->subject($title);
        });
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $context
     */
    private function webhook(array $config, string $title, string $body, string $severity, array $context): void
    {
        $url = (string) ($config['url'] ?? '');
        if (! preg_match('#^https?://#i', $url)) {
            throw new InvalidArgumentException('Webhook channel needs an http(s) url.');
        }

        $request = Http::timeout(10)->acceptJson();
        if (! empty($config['secret'])) {
            $request = $request->withHeaders(['X-Beacon-Secret' => (string) $config['secret']]);
        }

        $request->post($url, [
            'source' => 'beacon',
            'title' => $title,
            'body' => $body,
            'severity' => $severity,
            'context' => $context,
            'sent_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
        ])->throw();
    }
}
