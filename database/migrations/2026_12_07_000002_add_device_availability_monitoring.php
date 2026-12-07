<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            $table->string('availability_method', 20)->default('agent')->after('platform');
            $table->timestamp('last_probe_at')->nullable()->index()->after('last_seen_at');
            $table->timestamp('last_probe_success_at')->nullable()->after('last_probe_at');
        });

        DB::table('devices')
            ->whereNull('agent_version')
            ->whereIn('id', DB::table('sources')
                ->select('device_id')
                ->where('type', 'syslog')
                ->where('status', 'active'))
            ->update(['availability_method' => 'icmp']);
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            $table->dropColumn(['availability_method', 'last_probe_at', 'last_probe_success_at']);
        });
    }
};
