<?php

namespace App\Models;

use App\Application\Appointment\AppointmentCalendarSyncState;
use App\Application\Appointment\CalendarRepresentationState;
use Database\Factories\AppointmentCalendarSyncFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Operation timing is stored as Unix timestamps in seconds.
 *
 * @property array{operation_id: string, type: 'insert_event'|'update_event'|'delete_event', calendar_id: string,
 *     event_id: string, audit_id: int, expected_etag?: ?string, started_at: int, deadline_at: int}|null $in_flight_operation
 */
class AppointmentCalendarSync extends Model
{
    /** @use HasFactory<AppointmentCalendarSyncFactory> */
    use HasFactory;

    protected $attributes = ['representation_state' => 'absent', 'state' => 'pending', 'attempt_count' => 0];

    protected $fillable = [
        'appointment_id', 'desired_audit_id', 'last_synced_audit_id', 'calendar_id', 'event_id', 'etag',
        'representation_state', 'state', 'claim_token', 'claimed_until', 'claimed_audit_id',
        'attempt_count', 'next_attempt_at', 'in_flight_operation', 'last_synced_at', 'last_error',
    ];

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected function casts(): array
    {
        return [
            'representation_state' => CalendarRepresentationState::class,
            'state' => AppointmentCalendarSyncState::class,
            'attempt_count' => 'integer',
            'claimed_until' => 'immutable_datetime',
            'next_attempt_at' => 'immutable_datetime',
            'provider_retry_until' => 'immutable_datetime',
            'in_flight_operation' => 'array',
            'last_synced_at' => 'immutable_datetime',
        ];
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function desiredAudit(): BelongsTo
    {
        return $this->belongsTo(AppointmentAudit::class);
    }

    public function lastSyncedAudit(): BelongsTo
    {
        return $this->belongsTo(AppointmentAudit::class);
    }

    public function claimedAudit(): BelongsTo
    {
        return $this->belongsTo(AppointmentAudit::class);
    }
}
