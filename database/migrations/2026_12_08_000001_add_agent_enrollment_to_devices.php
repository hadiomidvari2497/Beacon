<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            // 'approved' for every device that exists today; self-enrolled agents start as 'pending'.
            $table->string('enrollment_status', 20)->default('approved')->after('availability_method');
            $table->string('machine_id', 64)->nullable()->unique()->after('enrollment_status');
            $table->timestamp('enrolled_at')->nullable()->after('machine_id');
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            $table->dropUnique(['machine_id']);
            $table->dropColumn(['enrollment_status', 'machine_id', 'enrolled_at']);
        });
    }
};
