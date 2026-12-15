<?php

namespace App\Application\WhatsApp;

use App\Models\WhatsAppMessageDelivery;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class N8nWhatsAppTransport implements WhatsAppTransport
{
    private readonly string $url;

    private readonly string $token;

    public function __construct()
    {
        $url = config('whatsapp.outbound_url');
        $token = config('whatsapp.outbound_token');
        $this->url = is_string($url) ? $url : '';
        $this->token = is_string($token) ? $token : '';
    }

    public function isConfigured(): bool
    {
        return filter_var($this->url, FILTER_VALIDATE_URL) !== false
            && parse_url($this->url, PHP_URL_SCHEME) === 'https'
            && parse_url($this->url, PHP_URL_USER) === null
            && $this->token !== ''
            && preg_match('/[\x00-\x20\x7f]/', $this->token) === 0;
    }

    /** @return array{state: WhatsAppDeliveryState, provider_message_id?: string, provider_error_code?: string} */
    public function send(WhatsAppMessageDelivery $delivery): array
    {
        $uncertain = ['state' => WhatsAppDeliveryState::Uncertain];
        $payload = [
            'delivery_id' => (string) $delivery->id,
            'attempt_id' => $delivery->attempt_id,
            'phone_number_id' => $delivery->senderPhoneNumberId(),
        ];
        if (in_array($delivery->source, [WhatsAppMessageDelivery::ProfessionalSource, WhatsAppMessageDelivery::CustomerReminderSource], true)) {
            $payload += [
                'message_type' => 'template',
                'recipient_phone' => substr($delivery->recipient_phone, 1),
                'template_name' => $delivery->template_name,
                'template_language' => $delivery->template_language,
                'template_parameters' => $delivery->template_parameters,
            ];
        } elseif ($delivery->source === WhatsAppMessageDelivery::ReactiveSource) {
            $inbound = $delivery->inboundEvent;
            $payload += [
                'recipient_id' => $inbound->sender_id,
                'message_type' => 'text',
                'content' => $delivery->content,
            ];
            if ($inbound->sender_phone !== null) {
                $payload['recipient_phone'] = $inbound->sender_phone;
            }
        } else {
            return $uncertain;
        }

        try {
            $response = Http::acceptJson()->withToken($this->token)
                ->connectTimeout(10)->timeout(30)->withoutRedirecting()
                ->post($this->url, $payload);
        } catch (ConnectionException) {
            return $uncertain;
        }

        if (! $response->successful()) {
            return $uncertain;
        }

        $body = $response->json();
        if (! is_array($body)) {
            return $uncertain;
        }

        $status = $body['status'] ?? null;
        $providerMessageId = $body['provider_message_id'] ?? null;
        $providerErrorCode = $body['provider_error_code'] ?? null;

        if ($providerMessageId !== null && $providerErrorCode !== null) {
            return $uncertain;
        }

        if ($status === 'accepted' && is_string($providerMessageId) && trim($providerMessageId) !== ''
            && mb_strlen($providerMessageId) <= 255 && ! str_contains($providerMessageId, "\0")) {
            return ['state' => WhatsAppDeliveryState::Accepted, 'provider_message_id' => $providerMessageId];
        }

        if ($status === 'rejected' && is_string($providerErrorCode) && preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $providerErrorCode) === 1) {
            return ['state' => WhatsAppDeliveryState::Failed, 'provider_error_code' => $providerErrorCode];
        }

        return $uncertain;
    }
}
