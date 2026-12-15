<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('log_events', function (Blueprint $table): void {
            $table->json('vendor_data')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('log_events', function (Blueprint $table): void {
            $table->dropColumn('vendor_data');
        });
    }
};
