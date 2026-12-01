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
        Schema::table('whatsapp_message_deliveries', function (Blueprint $table) {
            $table->unsignedInteger('attempt_count')->default(0);
            $table->uuid('attempt_id')->nullable()->unique();
            $table->timestampTz('claimed_until')->nullable();
            $table->string('provider_message_id')->nullable();
            $table->string('provider_error_code', 64)->nullable();
            $table->timestampTz('accepted_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('whatsapp_message_deliveries', function (Blueprint $table) {
            $table->dropColumn([
                'attempt_count', 'attempt_id', 'claimed_until', 'provider_message_id', 'provider_error_code', 'accepted_at',
            ]);
        });
    }
};
