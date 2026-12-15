<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_message_deliveries', function (Blueprint $table): void {
            $table->timestampTz('scheduled_at')->nullable();
        });

        DB::statement('DROP TRIGGER whatsapp_delivery_source_snapshot_immutable ON whatsapp_message_deliveries');
        DB::statement(<<<'SQL'
            ALTER TABLE whatsapp_message_deliveries
                ALTER COLUMN source TYPE VARCHAR(32),
                ADD CONSTRAINT whatsapp_delivery_schedule_valid CHECK (
                    (source = 'customer_reminder') = (scheduled_at IS NOT NULL)
                ),
                ADD CONSTRAINT whatsapp_delivery_reminder_routing_valid CHECK (
                    source <> 'customer_reminder'
                    OR (
                        recipient_phone IS NOT NULL AND recipient_phone ~ '^[+][1-9][0-9]{1,14}$'
                        AND (
                            phone_number_id ~ '^[0-9]{1,255}$' AND phone_number_id IS NOT NULL
                            OR (phone_number_id IS NULL AND state = 'failed' AND terminal_at IS NOT NULL
                                AND terminal_reason IS NOT NULL AND attempt_count = 0 AND attempt_id IS NULL
                                AND next_attempt_at IS NULL AND claimed_until IS NULL AND uncertain_until IS NULL
                                AND provider_message_id IS NULL AND accepted_at IS NULL AND delivered_at IS NULL)
                        )
                    )
                )
            SQL);
        $this->replaceSourceConstraint(reminders: true);
        $this->createSnapshotTrigger(reminders: true);

        DB::statement(<<<'SQL'
            CREATE UNIQUE INDEX whatsapp_delivery_reminder_audit_unique
                ON whatsapp_message_deliveries (appointment_audit_id)
                WHERE source = 'customer_reminder'
            SQL);
        DB::statement(<<<'SQL'
            CREATE INDEX whatsapp_delivery_reminder_due ON whatsapp_message_deliveries (scheduled_at, id)
                WHERE source = 'customer_reminder' AND terminal_at IS NULL AND state IN ('pending', 'failed')
            SQL);
        DB::statement(<<<'SQL'
            CREATE INDEX whatsapp_delivery_reminder_invalidation ON whatsapp_message_deliveries (appointment_audit_id)
                WHERE source = 'customer_reminder' AND terminal_at IS NULL AND state NOT IN ('accepted', 'delivered')
            SQL);
    }

    public function down(): void
    {
        // The previous schema cannot represent Customer reminder deliveries.
        DB::table('whatsapp_message_deliveries')->where('source', 'customer_reminder')->delete();

        DB::statement('DROP TRIGGER whatsapp_delivery_source_snapshot_immutable ON whatsapp_message_deliveries');
        DB::statement('DROP INDEX whatsapp_delivery_reminder_audit_unique, whatsapp_delivery_reminder_due, whatsapp_delivery_reminder_invalidation');
        $this->replaceSourceConstraint(reminders: false);
        DB::statement(<<<'SQL'
            ALTER TABLE whatsapp_message_deliveries
                DROP CONSTRAINT whatsapp_delivery_reminder_routing_valid,
                DROP CONSTRAINT whatsapp_delivery_schedule_valid,
                ALTER COLUMN source TYPE VARCHAR(16)
            SQL);
        Schema::table('whatsapp_message_deliveries', function (Blueprint $table): void {
            $table->dropColumn('scheduled_at');
        });
        $this->createSnapshotTrigger(reminders: false);
    }

    private function replaceSourceConstraint(bool $reminders): void
    {
        $reminderShape = $reminders ? <<<'SQL'
            OR (source = 'customer_reminder'
                AND inbound_event_id IS NULL AND content IS NULL AND ai_turn_id IS NULL AND assistant_message_id IS NULL
                AND appointment_audit_id IS NOT NULL AND professional_id IS NULL
                AND template_name IS NOT NULL AND template_name = 'customer_appointment_reminder'
                AND template_language IS NOT NULL AND template_language ~ '^[a-z]{2,3}(_[A-Z]{2})?$'
                AND CASE WHEN jsonb_typeof(template_parameters) = 'array'
                    THEN jsonb_array_length(template_parameters) = 5
                        AND NOT jsonb_path_exists(template_parameters, '$[*] ? (@.type() != "string")')
                    ELSE false END)
            SQL : '';

        DB::statement(<<<SQL
            ALTER TABLE whatsapp_message_deliveries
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
                    {$reminderShape}
                )
            SQL);
    }

    private function createSnapshotTrigger(bool $reminders): void
    {
        $scheduleColumn = $reminders ? ', scheduled_at' : '';
        $oldSchedule = $reminders ? ', OLD.scheduled_at' : '';
        $newSchedule = $reminders ? ', NEW.scheduled_at' : '';

        DB::unprepared(<<<SQL
            CREATE TRIGGER whatsapp_delivery_source_snapshot_immutable
                BEFORE UPDATE OF source, appointment_audit_id, professional_id, phone_number_id, recipient_phone,
                    template_name, template_language, template_parameters{$scheduleColumn} ON whatsapp_message_deliveries
                FOR EACH ROW WHEN (
                    ROW(OLD.source, OLD.appointment_audit_id, OLD.professional_id, OLD.phone_number_id, OLD.recipient_phone,
                        OLD.template_name, OLD.template_language, OLD.template_parameters{$oldSchedule})
                    IS DISTINCT FROM
                    ROW(NEW.source, NEW.appointment_audit_id, NEW.professional_id, NEW.phone_number_id, NEW.recipient_phone,
                        NEW.template_name, NEW.template_language, NEW.template_parameters{$newSchedule})
                )
                EXECUTE FUNCTION reject_whatsapp_delivery_source_snapshot_change();
            SQL);
    }
};
