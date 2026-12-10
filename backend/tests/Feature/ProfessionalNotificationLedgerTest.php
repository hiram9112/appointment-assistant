<?php

namespace Tests\Feature;

use App\Application\WhatsApp\AcceptWhatsAppInboundMessage;
use App\Models\AppointmentAudit;
use App\Models\Business;
use App\Models\Professional;
use App\Models\WhatsAppMessageDelivery;
use Database\Seeders\BusinessSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ProfessionalNotificationLedgerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_reference_reseeding_preserves_configured_phones_without_assigning_new_ones(): void
    {
        $this->seed(BusinessSeeder::class);
        $professionals = Professional::query()->orderBy('id')->get();
        $this->assertSame([null, null, null, null], $professionals->pluck('notification_phone')->all());
        $phone = '+12025550180';
        $professionals[0]->update(['notification_phone' => $phone]);
        $professionals[1]->update(['notification_phone' => $phone]);

        $this->seed(BusinessSeeder::class);

        $this->assertSame([$phone, $phone, null, null], Professional::query()->orderBy('id')->pluck('notification_phone')->all());
        $this->assertArrayNotHasKey('notification_phone', $professionals[0]->fresh()->toArray());
    }

    #[TestWith(['12025550180'])]
    #[TestWith(['+012025550180'])]
    #[TestWith(['+1 202 555 0180'])]
    #[TestWith(['+1234567890123456'])]
    public function test_professional_model_rejects_non_e164_configuration(string $invalid): void
    {
        $professional = Professional::factory()->create();

        try {
            $professional->update(['notification_phone' => $invalid]);
            $this->fail('Invalid notification phone was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('notification_phone', $exception->errors());
        }

        $this->assertNull($professional->fresh()->notification_phone);
    }

    public function test_migration_preserves_existing_reactive_delivery_and_its_constraints(): void
    {
        app(AcceptWhatsAppInboundMessage::class)->handle(Business::factory()->create(), [
            'phone_number_id' => '100', 'sender_id' => 'US.SENDER', 'message_id' => 'image-1', 'message_type' => 'image',
        ]);
        $delivery = WhatsAppMessageDelivery::sole();
        $migration = require database_path('migrations/2026_12_09_163654_add_professional_notifications_to_whatsapp_deliveries.php');
        $reminderMigration = require database_path('migrations/2026_12_10_144156_add_customer_reminders_to_whatsapp_deliveries.php');

        $reminderMigration->down();
        $migration->down();
        $migration->up();
        $reminderMigration->up();

        $this->assertSame($delivery->getAttributes(), $delivery->fresh()->getAttributes());
        $this->assertSame('reactive', $delivery->fresh()->source);
        $this->assertNotNull($delivery->fresh()->inboundEvent);
        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23505');
        DB::transaction(fn () => $delivery->replicate()->save());
    }

    #[TestWith(['source', 'invalid', '23514'])]
    #[TestWith(['source', 'reactive', '23514'])]
    #[TestWith(['inbound_event_id', 1, '23514'])]
    #[TestWith(['ai_turn_id', 1, '23514'])]
    #[TestWith(['assistant_message_id', 1, '23514'])]
    #[TestWith(['content', 'reactive reply', '23514'])]
    #[TestWith(['appointment_audit_id', null, '23514'])]
    #[TestWith(['professional_id', null, '23514'])]
    #[TestWith(['template_name', '', '23514'])]
    #[TestWith(['template_language', null, '23514'])]
    #[TestWith(['template_parameters', null, '23514'])]
    #[TestWith(['template_parameters', ['service' => 'Consulta'], '23514'])]
    #[TestWith(['template_parameters', ['Consulta', 123], '23514'])]
    #[TestWith(['phone_number_id', null, '23514'])]
    #[TestWith(['phone_number_id', 'abc', '23514'])]
    #[TestWith(['recipient_phone', '12025550180', '23514'])]
    #[TestWith(['recipient_phone', null, '23514'])]
    #[TestWith(['appointment_audit_id', 0, '23503'])]
    #[TestWith(['professional_id', 0, '23503'])]
    public function test_postgresql_rejects_invalid_delivery_shapes_and_foreign_keys(string $column, mixed $value, string $sqlState): void
    {
        $attributes = $this->professionalAttributes();

        $this->expectException(QueryException::class);
        $this->expectExceptionCode($sqlState);
        DB::transaction(fn () => WhatsAppMessageDelivery::query()->create(array_replace($attributes, [$column => $value])));
    }

    public function test_postgresql_rejects_duplicate_obligations_for_the_same_audit_and_professional(): void
    {
        $attributes = $this->professionalAttributes();
        WhatsAppMessageDelivery::query()->create($attributes);

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23505');
        DB::transaction(fn () => WhatsAppMessageDelivery::query()->create($attributes));
    }

    #[TestWith(['source', 'reactive'])]
    #[TestWith(['appointment_audit_id', null])]
    #[TestWith(['professional_id', null])]
    #[TestWith(['phone_number_id', '200'])]
    #[TestWith(['recipient_phone', '+12025550181'])]
    #[TestWith(['template_name', 'different_template'])]
    #[TestWith(['template_language', 'es_ES'])]
    #[TestWith(['template_parameters', '["Different Customer","Consulta","01/01/2030","10:00–11:00"]'])]
    public function test_postgresql_protects_the_delivery_source_and_snapshot(string $column, mixed $value): void
    {
        $delivery = WhatsAppMessageDelivery::query()->create($this->professionalAttributes());

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('WhatsApp delivery source and Professional payload are immutable');
        DB::transaction(fn () => DB::table('whatsapp_message_deliveries')->where('id', $delivery->id)->update([$column => $value]));
    }

    private function professionalAttributes(): array
    {
        $audit = AppointmentAudit::factory()->create();

        return [
            'source' => 'professional',
            'appointment_audit_id' => $audit->id,
            'professional_id' => $audit->appointment->professional_id,
            'phone_number_id' => '100',
            'recipient_phone' => '+12025550180',
            'template_name' => 'professional_appointment_created',
            'template_language' => 'es',
            'template_parameters' => ['Ana María García López', 'Consulta', '01/01/2030', '10:00–11:00'],
        ];
    }
}
