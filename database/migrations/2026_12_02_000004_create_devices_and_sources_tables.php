<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('devices', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
            $table->string('hostname')->nullable()->index();
            $table->string('platform', 50);
            $table->string('ip_address', 45)->nullable();
            $table->string('agent_version', 50)->nullable();
            $table->char('agent_token_hash', 64);
            $table->json('metadata')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamp('disabled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type', 50);
            $table->string('status', 20)->default('active');
            $table->json('config')->nullable();
            $table->timestamp('last_event_at')->nullable();
            $table->timestamps();
            $table->unique(['device_id', 'name']);
            $table->index(['device_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sources');
        Schema::dropIfExists('devices');
    }
};
