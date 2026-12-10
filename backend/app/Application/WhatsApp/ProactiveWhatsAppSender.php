<?php

namespace App\Application\WhatsApp;

final class ProactiveWhatsAppSender
{
    /** @return array{phone_number_id: ?string, reason: ?string} */
    public static function forBusiness(int $businessId): array
    {
        $senderMap = config('whatsapp.business_phone_number_map');
        $selections = config('whatsapp.professional_notifications.senders');
        if ($selections === null) {
            return ['phone_number_id' => null, 'reason' => 'invalid_sender'];
        }
        if (array_key_exists($businessId, $selections)) {
            $selected = $selections[$businessId];
            if (! is_string($selected) || ($senderMap[$selected] ?? null) !== $businessId) {
                return ['phone_number_id' => null, 'reason' => 'invalid_sender'];
            }
        } else {
            $registered = array_keys($senderMap, $businessId, strict: true);
            if (count($registered) !== 1) {
                return ['phone_number_id' => null, 'reason' => $registered === [] ? 'missing_sender' : 'ambiguous_sender'];
            }
            $selected = (string) $registered[0];
        }

        return preg_match('/\A[0-9]{1,255}\z/', $selected) === 1
            ? ['phone_number_id' => $selected, 'reason' => null]
            : ['phone_number_id' => null, 'reason' => 'invalid_sender'];
    }
}
