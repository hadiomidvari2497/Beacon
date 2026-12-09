<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_events', function (Blueprint $table): void {
            $table->string('activity', 32)->nullable();
            $table->string('peer_ip', 45)->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->string('actor', 190)->nullable();

            $table->index(['activity', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::table('log_events', function (Blueprint $table): void {
            $table->dropIndex(['activity', 'received_at']);
            $table->dropColumn(['activity', 'peer_ip', 'port', 'actor']);
        });
    }
};
