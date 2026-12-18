<?php

namespace App\Application\Appointment;

use App\Models\Appointment;
use App\Models\AppointmentCalendarSync;
use DateTimeImmutable;
use DateTimeInterface;

final class AppointmentCalendarEvent
{
    /** @return array<string, mixed> */
    public function build(Appointment $appointment, AppointmentCalendarSync $sync): array
    {
        $appointment->loadMissing(['customer', 'service.business', 'professional']);
        $timezone = $appointment->service->business->timezone;
        $customer = $appointment->customer->first_name.' '.$appointment->customer->last_name;
        $service = $appointment->service->name;
        $professional = $appointment->professional->display_name
            ?? $appointment->professional->first_name.' '.$appointment->professional->last_name;
        $start = $appointment->starts_at->setTimezone($timezone)->format('d/m/Y H:i');
        $end = $appointment->ends_at->setTimezone($timezone)->format('d/m/Y H:i');

        [$color, $transparency] = match ($appointment->status) {
            'confirmed' => ['9', 'opaque'],
            'completed' => ['10', 'transparent'],
            'no_show' => ['11', 'transparent'],
        };

        return [
            'summary' => "$service — $customer",
            'description' => implode("\n", [
                "Customer: $customer",
                "Service: $service",
                "Professional: $professional",
                "Appointment start: $start",
                "Appointment end: $end",
                "Time zone: $timezone",
                "Status: {$appointment->status}",
                "Appointment ID: {$appointment->id}",
            ]),
            'start' => [
                'dateTime' => $appointment->starts_at->utc()->subMinutes($appointment->buffer_before_minutes)
                    ->setTimezone($timezone)->format(DATE_ATOM),
                'timeZone' => $timezone,
            ],
            'end' => [
                'dateTime' => $appointment->ends_at->utc()->addMinutes($appointment->buffer_after_minutes)
                    ->setTimezone($timezone)->format(DATE_ATOM),
                'timeZone' => $timezone,
            ],
            'status' => 'confirmed',
            'colorId' => $color,
            'transparency' => $transparency,
            'extendedProperties' => ['private' => $this->ownership($sync) + ['audit_id' => (string) $sync->desired_audit_id]],
            'reminders' => ['useDefault' => false, 'overrides' => []],
            'attendees' => [],
        ];
    }

    /** @param  array<string, mixed>  $event */
    public function owns(AppointmentCalendarSync $sync, array $event): bool
    {
        $properties = $event['extendedProperties']['private'] ?? null;

        return ($event['id'] ?? null) === $sync->event_id
            && ($event['organizer']['self'] ?? false) === true
            && $this->containsProperties($properties, $this->ownership($sync));
    }

    /**
     * @param  array<string, mixed>  $actual
     * @param  array<string, mixed>  $desired
     */
    public function matches(array $actual, array $desired): bool
    {
        foreach (['summary', 'description', 'colorId'] as $field) {
            if (($actual[$field] ?? null) !== $desired[$field]) {
                return false;
            }
        }

        return ($actual['status'] ?? 'confirmed') === $desired['status']
            && ($actual['transparency'] ?? 'opaque') === $desired['transparency']
            && $this->sameTime($actual['start'] ?? null, $desired['start'])
            && $this->sameTime($actual['end'] ?? null, $desired['end'])
            && $this->containsProperties($actual['extendedProperties']['private'] ?? null, $desired['extendedProperties']['private'])
            && ($actual['reminders']['useDefault'] ?? null) === false
            && ($actual['reminders']['overrides'] ?? []) === []
            && ($actual['attendees'] ?? []) === []
            && ($actual['attendeesOmitted'] ?? false) === false;
    }

    /** @return array<string, string> */
    private function ownership(AppointmentCalendarSync $sync): array
    {
        return [
            'owner' => 'appointment-assistant',
            'appointment_id' => (string) $sync->appointment_id,
            'calendar_id' => $sync->calendar_id,
            'event_id' => $sync->event_id,
        ];
    }

    /** @param  array<string, string>  $expected */
    private function containsProperties(mixed $actual, array $expected): bool
    {
        foreach ($expected as $key => $value) {
            if (! is_array($actual) || ($actual[$key] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /** @param  array{dateTime: string, timeZone: string}  $desired */
    private function sameTime(mixed $actual, array $desired): bool
    {
        $dateTime = $actual['dateTime'] ?? null;
        if (! is_string($dateTime) || str_contains($dateTime, "\0")
            || ($actual['timeZone'] ?? $desired['timeZone']) !== $desired['timeZone']) {
            return false;
        }

        $observed = DateTimeImmutable::createFromFormat(DateTimeInterface::RFC3339_EXTENDED, $dateTime)
            ?: DateTimeImmutable::createFromFormat(DATE_ATOM, $dateTime);

        return $observed !== false && DateTimeImmutable::getLastErrors() === false
            && $observed == new DateTimeImmutable($desired['dateTime']);
    }
}
