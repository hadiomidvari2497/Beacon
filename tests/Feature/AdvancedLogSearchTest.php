<?php

namespace Tests\Feature;

use App\Ingest\Store\DatabaseLogStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdvancedLogSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('devices', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid');
            $table->string('name');
        });

        Schema::create('log_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('device_id')->nullable();
            $table->timestamp('received_at');
            $table->string('hostname')->nullable();
            $table->string('source_ip')->nullable();
            $table->unsignedTinyInteger('severity')->nullable();
            $table->string('activity')->nullable();
            $table->string('actor')->nullable();
            $table->string('peer_ip')->nullable();
            $table->text('message');
            $table->json('vendor_data')->nullable();
        });

        DB::table('log_events')->insert([
            [
                'received_at' => '2026-12-16 10:00:00',
                'source_ip' => '192.168.7.1',
                'severity' => 6,
                'activity' => 'fw_log',
                'message' => 'FortiGate accepted HTTPS session',
                'vendor_data' => json_encode(['srcip' => '10.1.2.3', 'dstip' => '203.0.113.8', 'srcport' => 51514, 'dstport' => 443, 'action' => 'accept', 'policyid' => 12]),
            ],
            [
                'received_at' => '2026-12-16 10:01:00',
                'source_ip' => '192.168.7.1',
                'severity' => 4,
                'activity' => 'fw_drop',
                'message' => 'FortiGate denied HTTP session',
                'vendor_data' => json_encode(['srcip' => '10.1.2.4', 'dstip' => '203.0.113.9', 'srcport' => 51515, 'dstport' => 80, 'action' => 'deny', 'policyid' => 15]),
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('log_events');
        Schema::dropIfExists('devices');

        parent::tearDown();
    }

    public function test_search_filters_fortigate_json_fields_in_the_database(): void
    {
        $page = app(DatabaseLogStore::class)->search([
            'src_ip' => '10.1.2.3',
            'dst_ip' => '203.0.113.8',
            'dst_port' => 443,
            'action' => 'accept',
            'policy_id' => 12,
        ], 50);

        $this->assertCount(1, $page->items());
        $this->assertSame(1, $page->items()[0]->id);
    }

    public function test_search_keeps_cursor_pagination_for_large_result_sets(): void
    {
        $page = app(DatabaseLogStore::class)->search([], 1);

        $this->assertCount(1, $page->items());
        $this->assertNotNull($page->nextCursor());
    }
}
