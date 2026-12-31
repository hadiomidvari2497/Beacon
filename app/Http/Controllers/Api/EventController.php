<?php

namespace App\Http\Controllers\Api;

use App\Ingest\Store\LogStore;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

class EventController
{
    public function index(Request $request, LogStore $store): JsonResponse
    {
        $data = $request->validate([
            'device' => ['nullable', 'uuid', 'exists:devices,uuid'],
            'severity_max' => ['nullable', 'integer', 'between:0,7'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:200'],
            'hostname' => ['nullable', 'string', 'max:255'],
            'source_ip' => ['nullable', 'ip'],
            'activity' => ['nullable', 'string', 'max:32'],
            'actor' => ['nullable', 'string', 'max:190'],
            'peer_ip' => ['nullable', 'ip'],
            'src_ip' => ['nullable', 'ip'],
            'dst_ip' => ['nullable', 'ip'],
            'src_port' => ['nullable', 'integer', 'between:0,65535'],
            'dst_port' => ['nullable', 'integer', 'between:0,65535'],
            'action' => ['nullable', 'string', 'max:32'],
            'policy_id' => ['nullable', 'integer', 'min:0'],
            'feed' => ['nullable', 'in:network,all'],
            'service' => ['nullable', 'in:ssh,telnet,rdp,web,winbox,vpn,dns,sip,firewall'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);

        $expression = $this->parseExpression($data['q'] ?? '');
        if ($expression !== []) {
            $expression = Validator::make($expression, [
                'q' => ['nullable', 'string', 'max:200'],
                'src_ip' => ['nullable', 'ip'],
                'dst_ip' => ['nullable', 'ip'],
                'src_port' => ['nullable', 'integer', 'between:0,65535'],
                'dst_port' => ['nullable', 'integer', 'between:0,65535'],
                'action' => ['nullable', 'string', 'max:32'],
                'policy_id' => ['nullable', 'integer', 'min:0'],
                'activity' => ['nullable', 'string', 'max:32'],
                'severity_max' => ['nullable', 'integer', 'between:0,7'],
            ])->validate();
            $data['q'] = $expression['q'] ?? null;
            unset($expression['q']);
            foreach ($expression as $key => $value) {
                if (! isset($data[$key]) || $data[$key] === '') {
                    $data[$key] = $value;
                }
            }
        }

        $filters = [
            'device_id' => isset($data['device'])
                ? Device::query()->where('uuid', $data['device'])->value('id')
                : null,
            'severity_max' => isset($data['severity_max']) ? (int) $data['severity_max'] : null,
            'from' => isset($data['from']) ? Carbon::parse($data['from'])->utc() : null,
            'to' => isset($data['to']) ? Carbon::parse($data['to'])->utc() : null,
            'q' => $data['q'] ?? null,
            'hostname' => $data['hostname'] ?? null,
            'source_ip' => $data['source_ip'] ?? null,
            'activity' => $data['activity'] ?? null,
            'actor' => $data['actor'] ?? null,
            'peer_ip' => $data['peer_ip'] ?? null,
            'src_ip' => $data['src_ip'] ?? null,
            'dst_ip' => $data['dst_ip'] ?? null,
            'src_port' => isset($data['src_port']) ? (int) $data['src_port'] : null,
            'dst_port' => isset($data['dst_port']) ? (int) $data['dst_port'] : null,
            'action' => $data['action'] ?? null,
            'policy_id' => isset($data['policy_id']) ? (int) $data['policy_id'] : null,
            'feed' => $data['feed'] ?? null,
            'service' => $data['service'] ?? null,
        ];

        $page = $store->search($filters, (int) ($data['per_page'] ?? 50));

        return response()->json([
            'data' => collect($page->items())->map(fn (object $event) => $event->toApi())->all(),
            'meta' => [
                'per_page' => $page->perPage(),
                'next_cursor' => $page->nextCursor()?->encode(),
                'prev_cursor' => $page->previousCursor()?->encode(),
            ],
        ]);
    }

    /**
     * Supports AND expressions such as srcip:10.0.0.5 AND dstport:443 AND action:deny.
     *
     * @return array<string, string>
     */
    private function parseExpression(string $expression): array
    {
        if (trim($expression) === '') {
            return [];
        }

        $keys = [
            'srcip' => 'src_ip', 'src_ip' => 'src_ip',
            'dstip' => 'dst_ip', 'dst_ip' => 'dst_ip',
            'srcport' => 'src_port', 'src_port' => 'src_port',
            'dstport' => 'dst_port', 'dst_port' => 'dst_port',
            'policyid' => 'policy_id', 'policy_id' => 'policy_id',
            'action' => 'action', 'activity' => 'activity',
            'severity' => 'severity_max',
        ];
        $filters = [];
        $text = [];
        $hasFieldFilter = false;

        foreach (preg_split('/\s+AND\s+/i', trim($expression)) ?: [] as $term) {
            if (preg_match('/^([a-z_]+):(.+)$/i', trim($term), $match) === 1 && isset($keys[strtolower($match[1])])) {
                $filters[$keys[strtolower($match[1])]] = trim($match[2], " \"'");
                $hasFieldFilter = true;
            } else {
                $text[] = trim($term);
            }
        }

        if (! $hasFieldFilter) {
            return ['q' => $expression];
        }

        if ($text !== []) {
            $filters['q'] = implode(' ', $text);
        }

        return $filters;
    }

    public function show(string $event, LogStore $store): JsonResponse
    {
        $logEvent = $store->find($event);

        abort_if($logEvent === null, 404, 'Log event not found.');

        return response()->json(['data' => $logEvent->toApi(withRaw: true)]);
    }
}
