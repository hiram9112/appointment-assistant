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
        Schema::table('professionals', function (Blueprint $table) {
            $table->string('notification_phone', 16)->nullable();
        });

        Schema::table('whatsapp_message_deliveries', function (Blueprint $table) {
            $table->string('source', 16)->default('reactive');
            $table->foreignId('appointment_audit_id')->nullable()->constrained();
            $table->foreignId('professional_id')->nullable()->constrained();
            $table->string('phone_number_id')->nullable();
            $table->string('recipient_phone', 16)->nullable();
            $table->string('template_name')->nullable();
            $table->string('template_language', 16)->nullable();
            $table->jsonb('template_parameters')->nullable();
            $table->unique(['appointment_audit_id', 'professional_id'], 'whatsapp_delivery_audit_professional_unique');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE whatsapp_message_deliveries
                ALTER COLUMN inbound_event_id DROP NOT NULL,
                ALTER COLUMN content DROP NOT NULL,
                DROP CONSTRAINT whatsapp_delivery_source_valid,
                ADD CONSTRAINT whatsapp_delivery_source_valid CHECK (
                    (source = 'reactive'
                        AND inbound_event_id IS NOT NULL AND content IS NOT NULL
                        AND (ai_turn_id IS NULL) = (assistant_message_id IS NULL)
                        AND appointment_audit_id IS NULL AND professional_id IS NULL
                        AND phone_number_id IS NULL AND recipient_phone IS NULL
                        AND template_name IS NULL AND template_language IS NULL AND template_parameters IS NULL)
                    OR (source = 'professional'
                        AND inbound_event_id IS NULL AND content IS NULL AND ai_turn_id IS NULL AND assistant_message_id IS NULL
                        AND appointment_audit_id IS NOT NULL AND professional_id IS NOT NULL
                        AND template_name IS NOT NULL AND template_name ~ '^[a-z0-9_]+$'
                        AND template_language IS NOT NULL AND template_language ~ '^[a-z]{2,3}(_[A-Z]{2})?$'
                        AND template_parameters IS NOT NULL AND jsonb_typeof(template_parameters) = 'array'
                        AND template_parameters <> '[]'::jsonb
                        AND NOT jsonb_path_exists(template_parameters, '$[*] ? (@.type() != "string")'))
                ),
                ADD CONSTRAINT whatsapp_delivery_professional_routing_valid CHECK (
                    source <> 'professional'
                    OR (
                        (phone_number_id IS NULL OR phone_number_id ~ '^[0-9]{1,255}$')
                        AND (recipient_phone IS NULL OR recipient_phone ~ '^[+][1-9][0-9]{1,14}$')
                        AND (
                            (phone_number_id IS NOT NULL AND recipient_phone IS NOT NULL)
                            OR (state = 'failed' AND terminal_at IS NOT NULL AND terminal_reason IS NOT NULL
                                AND attempt_count = 0 AND attempt_id IS NULL AND next_attempt_at IS NULL
                                AND claimed_until IS NULL AND uncertain_until IS NULL
                                AND provider_message_id IS NULL AND accepted_at IS NULL AND delivered_at IS NULL)
                        )
                    )
                )
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION reject_whatsapp_delivery_source_snapshot_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE check_violation USING MESSAGE = 'WhatsApp delivery source and Professional payload are immutable';
            END;
            $$;

            CREATE TRIGGER whatsapp_delivery_source_snapshot_immutable
                BEFORE UPDATE OF source, appointment_audit_id, professional_id, phone_number_id, recipient_phone,
                    template_name, template_language, template_parameters ON whatsapp_message_deliveries
                FOR EACH ROW WHEN (
                    ROW(OLD.source, OLD.appointment_audit_id, OLD.professional_id, OLD.phone_number_id, OLD.recipient_phone,
                        OLD.template_name, OLD.template_language, OLD.template_parameters)
                    IS DISTINCT FROM
                    ROW(NEW.source, NEW.appointment_audit_id, NEW.professional_id, NEW.phone_number_id, NEW.recipient_phone,
                        NEW.template_name, NEW.template_language, NEW.template_parameters)
                )
                EXECUTE FUNCTION reject_whatsapp_delivery_source_snapshot_change();
            SQL);

        DB::statement('DROP INDEX whatsapp_unhandled_terminal_deliveries');
        DB::statement(<<<'SQL'
            CREATE INDEX whatsapp_unhandled_terminal_deliveries ON whatsapp_message_deliveries (id)
                WHERE source = 'reactive' AND terminal_at IS NOT NULL AND terminal_handled_at IS NULL
            SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // The previous schema cannot represent Professional deliveries.
        DB::table('whatsapp_message_deliveries')->where('source', 'professional')->delete();

        DB::statement('DROP TRIGGER whatsapp_delivery_source_snapshot_immutable ON whatsapp_message_deliveries');
        DB::statement('DROP FUNCTION reject_whatsapp_delivery_source_snapshot_change()');
        DB::statement('DROP INDEX whatsapp_unhandled_terminal_deliveries');
        DB::statement(<<<'SQL'
            CREATE INDEX whatsapp_unhandled_terminal_deliveries ON whatsapp_message_deliveries (id)
                WHERE terminal_at IS NOT NULL AND terminal_handled_at IS NULL
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE whatsapp_message_deliveries
                DROP CONSTRAINT whatsapp_delivery_professional_routing_valid,
                DROP CONSTRAINT whatsapp_delivery_source_valid,
                ALTER COLUMN inbound_event_id SET NOT NULL,
                ALTER COLUMN content SET NOT NULL,
                ADD CONSTRAINT whatsapp_delivery_source_valid CHECK ((ai_turn_id IS NULL) = (assistant_message_id IS NULL))
            SQL);

        Schema::table('whatsapp_message_deliveries', function (Blueprint $table) {
            $table->dropForeign(['appointment_audit_id']);
            $table->dropForeign(['professional_id']);
            $table->dropUnique('whatsapp_delivery_audit_professional_unique');
            $table->dropColumn([
                'source', 'appointment_audit_id', 'professional_id', 'phone_number_id', 'recipient_phone',
                'template_name', 'template_language', 'template_parameters',
            ]);
        });

        Schema::table('professionals', function (Blueprint $table) {
            $table->dropColumn('notification_phone');
        });
    }
};
