<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('appointment_calendar_syncs', function (Blueprint $table) {
            $table->timestampTz('provider_retry_until')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('appointment_calendar_syncs', function (Blueprint $table) {
            $table->dropColumn('provider_retry_until');
        });
    }
};
