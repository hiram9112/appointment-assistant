<?php

namespace App\Models;

use Database\Factories\ProfessionalFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class Professional extends Model
{
    /** @use HasFactory<ProfessionalFactory> */
    use HasFactory;

    protected $fillable = ['first_name', 'last_name', 'display_name', 'notification_phone', 'google_calendar_id'];

    protected $hidden = ['notification_phone', 'google_calendar_id'];

    public static function isValidNotificationPhone(mixed $phone): bool
    {
        return is_string($phone) && preg_match('/\A\+[1-9][0-9]{1,14}\z/', $phone) === 1;
    }

    protected function notificationPhone(): Attribute
    {
        return Attribute::make(set: static function (mixed $phone): ?string {
            if ($phone !== null && ! self::isValidNotificationPhone($phone)) {
                throw ValidationException::withMessages([
                    'notification_phone' => 'The notification phone must be in international E.164 format.',
                ]);
            }

            return $phone;
        });
    }

    protected function googleCalendarId(): Attribute
    {
        return Attribute::make(set: static function (mixed $calendarId): ?string {
            if ($calendarId !== null && (! is_string($calendarId)
                || $calendarId === '' || mb_strlen($calendarId) > 255
                || strcasecmp($calendarId, 'primary') === 0
                || preg_match('/[\x00-\x20\x7f]/u', $calendarId) !== 0)) {
                throw ValidationException::withMessages([
                    'google_calendar_id' => 'The Google Calendar ID must identify a secondary calendar.',
                ]);
            }

            return $calendarId;
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class);
    }

    public function availabilityIntervals(): HasMany
    {
        return $this->hasMany(ProfessionalAvailabilityInterval::class);
    }

    public function scheduleExceptions(): HasMany
    {
        return $this->hasMany(ScheduleException::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }
}
