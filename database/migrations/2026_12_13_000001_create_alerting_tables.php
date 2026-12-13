<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_channels', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('type', 20); // telegram | email | webhook
            $table->text('config'); // encrypted array (bot tokens and secrets live here)
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('alert_rules', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160);
            $table->string('type', 24); // event_threshold | device_offline
            $table->boolean('enabled')->default(true);
            $table->string('severity', 12)->default('warning'); // info | warning | critical
            $table->json('conditions')->nullable();
            $table->string('group_by', 16)->nullable();
            $table->unsignedInteger('threshold')->default(1);
            $table->unsignedInteger('window_minutes')->default(5);
            $table->unsignedInteger('cooldown_minutes')->default(30);
            $table->json('channel_ids')->nullable(); // null/empty = every enabled channel
            $table->timestamps();
        });

        Schema::create('alerts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('alert_rule_id')->nullable()->index();
            $table->string('rule_name', 160);
            $table->string('severity', 12);
            $table->string('status', 10); // fired | firing | resolved
            $table->string('group_key', 255)->nullable();
            $table->string('title', 255);
            $table->text('body');
            $table->unsignedInteger('count')->default(1);
            $table->unsignedBigInteger('device_id')->nullable();
            $table->json('context')->nullable();
            $table->dateTime('fired_at', 6);
            $table->dateTime('resolved_at', 6)->nullable();
            $table->boolean('notified')->default(false);
            $table->text('notify_error')->nullable();

            $table->index(['status', 'fired_at']);
            $table->index(['alert_rule_id', 'group_key', 'fired_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alerts');
        Schema::dropIfExists('alert_rules');
        Schema::dropIfExists('notification_channels');
    }
};
