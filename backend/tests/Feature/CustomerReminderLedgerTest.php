<?php

namespace Tests\Feature;

use App\Application\WhatsApp\AcceptWhatsAppInboundMessage;
use App\Models\AppointmentAudit;
use App\Models\Business;
use App\Models\WhatsAppMessageDelivery;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CustomerReminderLedgerTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const Scheduled = '2030-01-01 10:00:00+00';

    public function test_migration_preserves_existing_sources_and_reminder_can_share_a_professional_audit(): void
    {
        app(AcceptWhatsAppInboundMessage::class)->handle(Business::factory()->create(), [
            'phone_number_id' => '100', 'sender_id' => 'US.SENDER', 'message_id' => 'image-1', 'message_type' => 'image',
        ]);
        $reactive = WhatsAppMessageDelivery::query()->reactive()->sole();
        $audit = AppointmentAudit::factory()->create();
        $professional = WhatsAppMessageDelivery::query()->create(array_replace(
            $this->professionalAttributes($audit), ['template_language' => 'es'],
        ))->refresh();
        $migration = require database_path('migrations/2026_12_10_144156_add_customer_reminders_to_whatsapp_deliveries.php');

        $migration->down();
        $migration->up();
        $reminder = WhatsAppMessageDelivery::query()->create($this->reminderAttributes($audit))->refresh();

        $this->assertSame($reactive->getAttributes(), $reactive->fresh()->getAttributes());
        $this->assertSame($professional->getAttributes(), $professional->fresh()->getAttributes());
        $this->assertTrue($reminder->appointmentAudit->is($audit));
        $this->assertTrue($reminder->appointmentAudit->appointment->customer->is($audit->appointment->customer));
        $this->assertSame('2030-01-01T10:00:00+00:00', $reminder->scheduled_at->toIso8601String());
        $this->assertSame('100', $reminder->senderPhoneNumberId());
        $this->assertSame([null, null, null, null, null], [
            $reminder->inbound_event_id, $reminder->ai_turn_id, $reminder->assistant_message_id, $reminder->content, $reminder->professional_id,
        ]);
    }

    #[TestWith(['scheduled_at', null])]
    #[TestWith(['inbound_event_id', 1])]
    #[TestWith(['ai_turn_id', 1])]
    #[TestWith(['assistant_message_id', 1])]
    #[TestWith(['content', 'reactive reply'])]
    #[TestWith(['appointment_audit_id', null])]
    #[TestWith(['professional_id', 1])]
    #[TestWith(['template_name', 'different_template'])]
    #[TestWith(['template_name', null])]
    #[TestWith(['template_language', null])]
    #[TestWith(['template_parameters', null])]
    #[TestWith(['template_parameters', ['service' => 'Consulta']])]
    #[TestWith(['template_parameters', ['Ana', 'Consulta', 'Laura', '02/01/2030']])]
    #[TestWith(['template_parameters', ['Ana', 'Consulta', 'Laura', '02/01/2030', 123]])]
    #[TestWith(['phone_number_id', null])]
    #[TestWith(['phone_number_id', 'abc'])]
    #[TestWith(['recipient_phone', '34612345678'])]
    #[TestWith(['recipient_phone', null])]
    public function test_postgresql_rejects_invalid_reminder_shapes(string $column, mixed $value): void
    {
        $attributes = $this->reminderAttributes(AppointmentAudit::factory()->create());

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23514');
        DB::transaction(fn () => WhatsAppMessageDelivery::query()->create(array_replace($attributes, [$column => $value])));
    }

    public function test_postgresql_rejects_a_second_reminder_for_the_same_audit(): void
    {
        $attributes = $this->reminderAttributes(AppointmentAudit::factory()->create());
        WhatsAppMessageDelivery::query()->create($attributes);

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23505');
        DB::transaction(fn () => WhatsAppMessageDelivery::query()->create($attributes));
    }

    public function test_postgresql_rejects_a_schedule_on_professional_deliveries(): void
    {
        $attributes = $this->professionalAttributes(AppointmentAudit::factory()->create());

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23514');
        DB::transaction(fn () => WhatsAppMessageDelivery::query()->create($attributes + ['scheduled_at' => self::Scheduled]));
    }

    public function test_postgresql_rejects_a_schedule_on_reactive_deliveries(): void
    {
        app(AcceptWhatsAppInboundMessage::class)->handle(Business::factory()->create(), [
            'phone_number_id' => '100', 'sender_id' => 'US.SENDER', 'message_id' => 'image-1', 'message_type' => 'image',
        ]);
        $reactive = WhatsAppMessageDelivery::query()->reactive()->sole();
        $attributes = $reactive->getAttributes();
        $attributes['scheduled_at'] = self::Scheduled;

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23514');
        DB::transaction(fn () => DB::table('whatsapp_message_deliveries')->insert($attributes));
    }

    #[TestWith(['scheduled_at', '2030-01-01 11:00:00+00'])]
    #[TestWith(['appointment_audit_id', null])]
    #[TestWith(['phone_number_id', '200'])]
    #[TestWith(['recipient_phone', '+12025550180'])]
    #[TestWith(['template_language', 'es'])]
    #[TestWith(['template_parameters', '["Elena","Consulta","Laura","02/01/2030","12:00–13:00"]'])]
    public function test_postgresql_protects_the_reminder_schedule_and_payload_snapshot(string $column, mixed $value): void
    {
        $reminder = WhatsAppMessageDelivery::query()->create($this->reminderAttributes(AppointmentAudit::factory()->create()));

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23514');
        DB::transaction(fn () => DB::table('whatsapp_message_deliveries')->where('id', $reminder->id)->update([$column => $value]));
    }

    private function reminderAttributes(AppointmentAudit $audit): array
    {
        return [
            'source' => 'customer_reminder',
            'appointment_audit_id' => $audit->id,
            'scheduled_at' => self::Scheduled,
            'phone_number_id' => '100',
            'recipient_phone' => '+34612345678',
            'template_name' => 'customer_appointment_reminder',
            'template_language' => 'es_ES',
            'template_parameters' => ['Ana', 'Consulta', 'Laura', '02/01/2030', '12:00–13:00'],
        ];
    }

    private function professionalAttributes(AppointmentAudit $audit): array
    {
        return [
            'source' => 'professional',
            'appointment_audit_id' => $audit->id,
            'professional_id' => $audit->appointment->professional_id,
            'phone_number_id' => '100',
            'recipient_phone' => '+12025550180',
            'template_name' => 'professional_appointment_created',
            'template_language' => 'es_ES',
            'template_parameters' => ['Ana', 'Consulta', '02/01/2030', '12:00–13:00'],
        ];
    }
}
