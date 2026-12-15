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
        Schema::create('whatsapp_inbound_events', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary();
            $table->foreignId('business_id')->constrained();
            $table->foreignId('inbound_message_id')->nullable()->constrained('conversation_messages');
            $table->string('idempotency_key', 64)->unique();
            $table->string('phone_number_id');
            $table->string('sender_id');
            $table->string('message_id');
            $table->string('message_type');
            $table->timestamps();

            $table->index(['business_id', 'sender_id', 'id']);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE whatsapp_inbound_events ADD CONSTRAINT whatsapp_inbound_source_valid CHECK (
                (message_type = 'text' AND inbound_message_id IS NOT NULL AND inbound_message_id = id)
                OR (message_type <> 'text' AND inbound_message_id IS NULL)
            )
            SQL);

        Schema::create('whatsapp_message_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inbound_event_id')->unique()->constrained('whatsapp_inbound_events');
            $table->foreignId('ai_turn_id')->nullable()->unique()->constrained();
            $table->foreignId('assistant_message_id')->nullable()->unique()->constrained('conversation_messages');
            $table->text('content');
            $table->string('state')->default('pending');
            $table->timestamps();

            $table->index(['state', 'id']);
        });

        DB::statement("ALTER TABLE whatsapp_message_deliveries ADD CONSTRAINT whatsapp_delivery_state_valid CHECK (state IN ('pending', 'sending', 'accepted', 'delivered', 'failed', 'uncertain'))");
        DB::statement('ALTER TABLE whatsapp_message_deliveries ADD CONSTRAINT whatsapp_delivery_source_valid CHECK ((ai_turn_id IS NULL) = (assistant_message_id IS NULL))');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION reject_whatsapp_delivery_content_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE check_violation USING MESSAGE = 'WhatsApp delivery content is immutable';
            END;
            $$;

            CREATE TRIGGER whatsapp_delivery_content_immutable
                BEFORE UPDATE OF content ON whatsapp_message_deliveries
                FOR EACH ROW WHEN (OLD.content IS DISTINCT FROM NEW.content)
                EXECUTE FUNCTION reject_whatsapp_delivery_content_change();
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_message_deliveries');
        DB::statement('DROP FUNCTION IF EXISTS reject_whatsapp_delivery_content_change()');
        Schema::dropIfExists('whatsapp_inbound_events');
    }
};
