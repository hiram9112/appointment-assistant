<?php

namespace App\Application\WhatsApp;

use App\Models\WhatsAppMessageDelivery;
use Illuminate\Support\Facades\DB;

final class WhatsAppChannelSuspension
{
    /** A credential or phone/account configuration that needs operator action. */
    private const ConfigurationErrors = ['190', '131031', '133010'];

    public static function lockForWork(string $phoneNumberId): void
    {
        DB::select("select pg_advisory_xact_lock_shared(hashtext('whatsapp_channel_suspension'), hashtext(?))", [$phoneNumberId]);
    }

    public function suspendForFailure(WhatsAppMessageDelivery $delivery, ?string $code): void
    {
        if ($delivery->source !== WhatsAppMessageDelivery::ReactiveSource || ! in_array($code, self::ConfigurationErrors, true)) {
            return;
        }

        $phoneNumberId = $delivery->inboundEvent->phone_number_id;
        $this->lockForChange($phoneNumberId);
        DB::table('whatsapp_channel_suspensions')->insertOrIgnore([
            'phone_number_id' => $phoneNumberId,
            'delivery_id' => $delivery->id,
            'provider_error_code' => $code,
            'suspended_at' => now(),
        ]);
    }

    public function resume(string $phoneNumberId): bool
    {
        return DB::transaction(function () use ($phoneNumberId): bool {
            $this->lockForChange($phoneNumberId);

            return DB::table('whatsapp_channel_suspensions')->where('phone_number_id', $phoneNumberId)->delete() > 0;
        });
    }

    private function lockForChange(string $phoneNumberId): void
    {
        DB::select("select pg_advisory_xact_lock(hashtext('whatsapp_channel_suspension'), hashtext(?))", [$phoneNumberId]);
    }
}
