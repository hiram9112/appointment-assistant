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

    protected $fillable = ['first_name', 'last_name', 'display_name', 'notification_phone'];

    protected $hidden = ['notification_phone'];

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
