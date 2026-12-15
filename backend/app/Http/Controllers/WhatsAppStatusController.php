<?php

namespace App\Http\Controllers;

use App\Application\WhatsApp\RecordWhatsAppDeliveryStatus;
use App\Http\Requests\WhatsAppStatusRequest;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class WhatsAppStatusController extends Controller
{
    public function __invoke(WhatsAppStatusRequest $request, RecordWhatsAppDeliveryStatus $record): Response
    {
        $event = $request->validated();

        try {
            $rejection = $record->handle($event);
        } catch (Throwable $exception) {
            Log::error('WhatsApp delivery status could not be recorded.', ['exception_class' => $exception::class]);

            return response()->json(['message' => 'WhatsApp delivery status could not be recorded.'], 503);
        }

        if ($rejection === null) {
            return response()->noContent();
        }

        Log::warning('WhatsApp delivery status correlation failed.', [
            'reason' => $rejection,
            'attempt_id' => $event['attempt_id'] ?? null,
            'provider_message_id_hash' => hash('sha256', $event['provider_message_id']),
        ]);

        return response()->json(['status' => $rejection], $rejection === 'unknown_reference' ? 404 : 409);
    }
}
