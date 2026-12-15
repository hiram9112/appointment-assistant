<?php

namespace Tests\Feature;

use App\Models\Business;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BusinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_complete_business_profile_can_be_persisted_and_retrieved(): void
    {
        $attributes = [
            'name' => 'Example Business',
            'description' => 'A customer-facing description.',
            'timezone' => 'Europe/Paris',
            'address_line' => '12 Example Street',
            'postal_code' => '75001',
            'city' => 'Paris',
            'country_code' => 'FR',
            'phone' => '+33 1 23 45 67 89',
            'email' => 'hello@example.test',
        ];

        $business = Business::factory()->create($attributes);
        $retrieved = Business::findOrFail($business->id);

        $this->assertSame($attributes, $retrieved->only(array_keys($attributes)));
        $this->assertNotNull($retrieved->created_at);
        $this->assertNotNull($retrieved->updated_at);
    }

    public function test_optional_profile_and_contact_fields_can_be_null(): void
    {
        $optionalFields = array_fill_keys([
            'description', 'address_line', 'postal_code', 'city', 'country_code', 'phone', 'email',
        ], null);

        $business = Business::factory()->create($optionalFields);
        $retrieved = Business::findOrFail($business->id);

        $this->assertSame($optionalFields, $retrieved->only(array_keys($optionalFields)));
    }

    public function test_timezone_is_required(): void
    {
        $this->expectException(QueryException::class);

        Business::factory()->create(['timezone' => null]);
    }

    public function test_customer_facing_configuration_is_persisted_and_cast(): void
    {
        $configuration = [
            'payment_methods' => ['card', 'cash'],
            'appointments_recommended' => true,
            'arrival_lead_minutes' => 5,
            'cancellation_notice_minutes' => 1440,
            'rescheduling_notice_minutes' => 720,
        ];

        $business = Business::factory()->create($configuration);
        $retrieved = Business::findOrFail($business->id);

        $this->assertSame($configuration, $retrieved->only(array_keys($configuration)));
    }

    public function test_customer_facing_configuration_can_be_unavailable(): void
    {
        $fields = [
            'payment_methods', 'appointments_recommended', 'arrival_lead_minutes',
            'cancellation_notice_minutes', 'rescheduling_notice_minutes',
        ];

        $business = Business::factory()->create();
        $retrieved = Business::findOrFail($business->id);

        $this->assertSame(array_fill_keys($fields, null), $retrieved->only($fields));
    }

    public function test_false_recommendation_empty_payment_methods_and_zero_minutes_are_preserved(): void
    {
        $configuration = [
            'payment_methods' => [],
            'appointments_recommended' => false,
            'arrival_lead_minutes' => 0,
            'cancellation_notice_minutes' => 0,
            'rescheduling_notice_minutes' => 0,
        ];

        $business = Business::factory()->create($configuration);
        $retrieved = Business::findOrFail($business->id);

        $this->assertSame($configuration, $retrieved->only(array_keys($configuration)));
    }

    public function test_customer_reminders_default_to_disabled_without_a_lead_time(): void
    {
        $id = DB::table('businesses')->insertGetId(['name' => 'Default Business', 'timezone' => 'UTC']);

        $business = Business::findOrFail($id);
        $this->assertFalse($business->customer_reminders_enabled);
        $this->assertNull($business->customer_reminder_minutes);
    }

    public function test_reminder_policy_can_be_enabled_updated_and_disabled(): void
    {
        $business = Business::factory()->create(['customer_reminder_minutes' => 1]);
        $this->assertFalse($business->refresh()->customer_reminders_enabled);
        $this->assertSame(1, $business->customer_reminder_minutes);

        $business->update(['customer_reminders_enabled' => true, 'customer_reminder_minutes' => 1440]);
        $this->assertTrue($business->refresh()->customer_reminders_enabled);
        $this->assertSame(1440, $business->customer_reminder_minutes);

        $business->update(['customer_reminder_minutes' => 30]);
        $this->assertTrue($business->refresh()->customer_reminders_enabled);
        $this->assertSame(30, $business->customer_reminder_minutes);

        $business->update(['customer_reminders_enabled' => false, 'customer_reminder_minutes' => null]);
        $this->assertFalse($business->refresh()->customer_reminders_enabled);
        $this->assertNull($business->customer_reminder_minutes);
    }

    #[DataProvider('invalidReminderPolicies')]
    public function test_business_validates_reminder_configuration_on_save(array $policy, string $field): void
    {
        $business = Business::factory()->create(['customer_reminders_enabled' => true, 'customer_reminder_minutes' => 60]);

        try {
            $business->update($policy);
            $this->fail('Invalid reminder configuration must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }

        $this->assertTrue($business->refresh()->customer_reminders_enabled);
        $this->assertSame(60, $business->customer_reminder_minutes);
    }

    public static function invalidReminderPolicies(): array
    {
        return [
            'enabled without lead time' => [['customer_reminder_minutes' => null], 'customer_reminder_minutes'],
            'enabled with zero' => [['customer_reminder_minutes' => 0], 'customer_reminder_minutes'],
            'disabled with negative lead time' => [['customer_reminders_enabled' => false, 'customer_reminder_minutes' => -5], 'customer_reminder_minutes'],
            'disabled with blank lead time' => [['customer_reminders_enabled' => false, 'customer_reminder_minutes' => ''], 'customer_reminder_minutes'],
            'fractional lead time' => [['customer_reminder_minutes' => 1.5], 'customer_reminder_minutes'],
            'lead time outside integer range' => [['customer_reminder_minutes' => 2147483648], 'customer_reminder_minutes'],
            'null switch' => [['customer_reminders_enabled' => null], 'customer_reminders_enabled'],
            'invalid switch' => [['customer_reminders_enabled' => 'sometimes'], 'customer_reminders_enabled'],
        ];
    }

    #[DataProvider('invalidPersistedReminderPolicies')]
    public function test_database_rejects_invalid_reminder_policies_even_without_model_validation(bool $enabled, ?int $minutes): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23514');

        DB::table('businesses')->insert([
            'name' => 'Invalid Business',
            'timezone' => 'UTC',
            'customer_reminders_enabled' => $enabled,
            'customer_reminder_minutes' => $minutes,
        ]);
    }

    public static function invalidPersistedReminderPolicies(): array
    {
        return [
            'enabled without lead time' => [true, null],
            'enabled with zero' => [true, 0],
            'disabled with negative lead time' => [false, -5],
        ];
    }

    public function test_reference_business_customer_facing_configuration_is_seeded(): void
    {
        $this->seed();

        $business = Business::where('name', 'Lúmina Estética Avanzada')->firstOrFail();

        $this->assertSame(['card', 'cash'], $business->payment_methods);
        $this->assertTrue($business->appointments_recommended);
        $this->assertSame(5, $business->arrival_lead_minutes);
        $this->assertSame(1440, $business->cancellation_notice_minutes);
        $this->assertSame(1440, $business->rescheduling_notice_minutes);
        $this->assertTrue($business->customer_reminders_enabled);
        $this->assertSame(1440, $business->customer_reminder_minutes);
    }

    public function test_default_seeder_creates_reference_business_core_profile(): void
    {
        $this->seed();

        $this->assertDatabaseCount('businesses', 1);
        $this->assertDatabaseHas('businesses', [
            'name' => 'Lúmina Estética Avanzada',
            'description' => "Lúmina Estética Avanzada is an independent beauty center offering facial treatments, body treatments, laser hair removal and wellness services.\n\nThe center operates from a single location with multiple Professionals and uses appointments as its primary service model.\n\nWhatsApp is its main conversational Customer channel.\n\nThe Business does not provide medical or clinical treatments.",
            'timezone' => 'Europe/Madrid',
            'address_line' => 'Calle Lúmina 18',
            'postal_code' => '50005',
            'city' => 'Zaragoza',
            'country_code' => 'ES',
            'phone' => '+34 600 000 000',
            'email' => 'hola@lumina-demo.test',
        ]);
    }

    public function test_repeated_seeding_does_not_duplicate_the_reference_business(): void
    {
        $this->seed();
        $this->seed();

        $this->assertDatabaseCount('businesses', 1);
        $this->assertDatabaseHas('businesses', ['name' => 'Lúmina Estética Avanzada']);
    }
}
