<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('whatsapp_message_deliveries', function (Blueprint $table) {
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampTz('uncertain_until')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('terminal_at')->nullable();
            $table->string('terminal_reason', 64)->nullable();
            $table->index('provider_message_id');
            $table->index(['state', 'next_attempt_at']);
            $table->index(['state', 'claimed_until']);
            $table->index(['state', 'uncertain_until']);
        });

        DB::table('whatsapp_message_deliveries')->where('state', 'uncertain')->update([
            'uncertain_until' => DB::raw("updated_at AT TIME ZONE 'UTC' + interval '180 seconds'"),
        ]);
        DB::table('whatsapp_message_deliveries')->where('state', 'failed')->update([
            'terminal_at' => DB::raw("updated_at AT TIME ZONE 'UTC'"),
            'terminal_reason' => 'provider_rejected',
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('whatsapp_message_deliveries', function (Blueprint $table) {
            $table->dropIndex(['provider_message_id']);
            $table->dropIndex(['state', 'next_attempt_at']);
            $table->dropIndex(['state', 'claimed_until']);
            $table->dropIndex(['state', 'uncertain_until']);
            $table->dropColumn(['next_attempt_at', 'uncertain_until', 'delivered_at', 'terminal_at', 'terminal_reason']);
        });
    }
};
