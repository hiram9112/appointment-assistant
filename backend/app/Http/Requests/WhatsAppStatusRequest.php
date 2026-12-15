<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class WhatsAppStatusRequest extends FormRequest
{
    public function validationData(): array
    {
        return $this->isJson()
            ? array_filter($this->json()->all(), static fn (mixed $value): bool => $value !== null)
            : [];
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $identifier = ['bail', 'required', 'string', 'max:255', 'not_regex:/\x00/'];

        return [
            'phone_number_id' => $identifier,
            'provider_message_id' => $identifier,
            'attempt_id' => ['filled', 'string', 'uuid:4'],
            'status' => ['required', 'string', 'in:sent,delivered,read,failed'],
            'provider_error_code' => ['prohibited_unless:status,failed', 'filled', 'string', 'regex:/\A[a-zA-Z0-9_-]{1,64}\z/'],
        ];
    }
}
