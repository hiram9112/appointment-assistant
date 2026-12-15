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
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestampTz('interrupted_at')->nullable();
        });
        Schema::table('whatsapp_inbound_events', function (Blueprint $table) {
            $table->foreignId('conversation_id')->nullable()->constrained();
            $table->index('conversation_id');
        });
        Schema::table('whatsapp_message_deliveries', function (Blueprint $table) {
            $table->unsignedBigInteger('delivery_evidence_order')->nullable();
            $table->timestampTz('terminal_handled_at')->nullable();
            $table->boolean('terminal_blocks_successors')->default(false);
        });
        Schema::create('whatsapp_channel_suspensions', function (Blueprint $table) {
            $table->string('phone_number_id')->primary();
            $table->foreignId('delivery_id')->constrained('whatsapp_message_deliveries');
            $table->string('provider_error_code', 64);
            $table->timestampTz('suspended_at');
        });

        DB::statement('CREATE INDEX whatsapp_unhandled_terminal_deliveries ON whatsapp_message_deliveries (id) WHERE terminal_at IS NOT NULL AND terminal_handled_at IS NULL');
        DB::statement(<<<'SQL'
            UPDATE whatsapp_inbound_events AS event SET conversation_id = message.conversation_id
            FROM conversation_messages AS message WHERE event.inbound_message_id = message.id
            SQL);
        // Historical timestamps cannot prove causality. Existing evidence may authorize only future inbound messages.
        DB::table('whatsapp_message_deliveries')->whereNotNull('delivered_at')->update([
            'delivery_evidence_order' => DB::raw("nextval(pg_get_serial_sequence('conversation_messages', 'id'))"),
        ]);
        DB::table('whatsapp_message_deliveries')->whereNotNull('terminal_at')
            ->where(fn ($query) => $query->whereNull('accepted_at')->orWhere('terminal_reason', 'uncertainty_expired'))
            ->update(['terminal_blocks_successors' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_channel_suspensions');
        DB::statement('DROP INDEX whatsapp_unhandled_terminal_deliveries');
        Schema::table('whatsapp_message_deliveries', function (Blueprint $table) {
            $table->dropColumn(['delivery_evidence_order', 'terminal_handled_at', 'terminal_blocks_successors']);
        });
        Schema::table('whatsapp_inbound_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('conversation_id');
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('interrupted_at');
        });
    }
};
