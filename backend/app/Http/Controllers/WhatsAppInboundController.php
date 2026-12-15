<?php

namespace App\Http\Controllers;

use App\Application\WhatsApp\AcceptWhatsAppInboundMessage;
use App\Application\WhatsApp\WhatsAppInboundOutcome;
use App\Http\Requests\WhatsAppInboundRequest;
use App\Models\Business;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class WhatsAppInboundController extends Controller
{
    public function __invoke(WhatsAppInboundRequest $request, AcceptWhatsAppInboundMessage $accept): Response
    {
        $message = $request->validated();

        try {
            $businessId = config('whatsapp.business_phone_number_map')[$message['phone_number_id']] ?? null;
            $business = is_int($businessId) && $businessId > 0 ? Business::find($businessId) : null;
            if ($business === null) {
                throw ValidationException::withMessages(['phone_number_id' => 'The phone number identifier is not associated with a Business.']);
            }

            if (in_array($message['message_type'], WhatsAppInboundRequest::IgnoredMessageTypes, true)) {
                return response()->noContent();
            }

            $result = $accept->handle($business, $message);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::error('WhatsApp inbound message acceptance failed.', ['exception_class' => $exception::class]);

            return response()->json(['message' => 'WhatsApp inbound message acceptance failed.'], 503);
        }

        return match ($result) {
            WhatsAppInboundOutcome::Accepted => response()->json(['status' => 'accepted'], 202),
            WhatsAppInboundOutcome::Duplicate => response()->json(['status' => 'duplicate']),
            WhatsAppInboundOutcome::ConflictingMessage => response()->json(['message' => 'The message identifier is already in use with different content.'], 409),
        };
    }
}
