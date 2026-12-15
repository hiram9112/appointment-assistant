<?php

namespace Database\Factories;

use App\Models\AppointmentAudit;
use App\Models\AppointmentCalendarSync;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AppointmentCalendarSync>
 */
class AppointmentCalendarSyncFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'desired_audit_id' => AppointmentAudit::factory(),
            'appointment_id' => fn (array $attributes) => AppointmentAudit::findOrFail($attributes['desired_audit_id'])->appointment_id,
        ];
    }
}
