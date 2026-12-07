<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('device_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('source_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('received_at')->index();
            $table->timestamp('occurred_at')->nullable();
            $table->string('source_ip', 45);
            $table->string('hostname')->nullable();
            $table->unsignedTinyInteger('facility')->nullable();
            $table->unsignedTinyInteger('severity')->nullable();
            $table->string('app_name', 64)->nullable();
            $table->string('protocol', 10);
            $table->string('format', 20);
            $table->longText('message');
            $table->longText('raw');

            $table->index(['device_id', 'received_at']);
            $table->index(['source_id', 'received_at']);
            $table->index(['severity', 'received_at']);
            $table->index(['source_ip', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log_events');
    }
};
