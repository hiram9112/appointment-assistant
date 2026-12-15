<?php

namespace App\Models;

use Database\Factories\BusinessFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class Business extends Model
{
    /** @use HasFactory<BusinessFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'description',
        'timezone',
        'address_line',
        'postal_code',
        'city',
        'country_code',
        'phone',
        'email',
        'payment_methods',
        'appointments_recommended',
        'arrival_lead_minutes',
        'cancellation_notice_minutes',
        'rescheduling_notice_minutes',
        'customer_reminders_enabled',
        'customer_reminder_minutes',
    ];

    protected $attributes = [
        'customer_reminders_enabled' => false,
    ];

    protected static function booted(): void
    {
        static::saving(function (Business $business): void {
            $defaults = ['customer_reminders_enabled' => false, 'customer_reminder_minutes' => null];
            $policy = array_intersect_key($business->getAttributes(), $defaults);
            if ($policy === array_intersect_key($business->getRawOriginal(), $defaults)) {
                return;
            }

            $policy += $defaults;
            $enabled = in_array($policy['customer_reminders_enabled'], [true, 1, '1'], true);
            Validator::make($policy, [
                'customer_reminders_enabled' => ['required', 'boolean'],
                'customer_reminder_minutes' => [
                    Rule::requiredIf($enabled || $policy['customer_reminder_minutes'] !== null),
                    'nullable', 'integer:strict', 'min:1', 'max:2147483647',
                ],
            ])->validate();
        });
    }

    protected function casts(): array
    {
        return [
            'payment_methods' => 'array',
            'appointments_recommended' => 'boolean',
            'arrival_lead_minutes' => 'integer',
            'cancellation_notice_minutes' => 'integer',
            'rescheduling_notice_minutes' => 'integer',
            'customer_reminders_enabled' => 'boolean',
            'customer_reminder_minutes' => 'integer',
        ];
    }

    public function operatingHours(): HasMany
    {
        return $this->hasMany(BusinessOperatingHour::class);
    }

    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    public function professionals(): HasMany
    {
        return $this->hasMany(Professional::class);
    }

    public function scheduleExceptions(): HasMany
    {
        return $this->hasMany(ScheduleException::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }
}
