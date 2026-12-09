<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

final class WhatsAppInboundRequest extends FormRequest
{
    public const IgnoredMessageTypes = ['reaction', 'system', 'irrelevant'];

    public function validationData(): array
    {
        return $this->isJson() ? $this->json()->all() : [];
    }

    /** @return array<string, list<string|In>> */
    public function rules(): array
    {
        $identifier = ['bail', 'required', 'string', 'max:255', 'not_regex:/\x00/'];

        return [
            'phone_number_id' => $identifier,
            'sender_id' => $identifier,
            'sender_phone' => ['bail', 'sometimes', 'required', 'string', 'regex:/\A[0-9]{1,15}\z/'],
            'message_id' => $identifier,
            'message_type' => ['bail', 'required', 'string', Rule::in([
                'text', 'audio', 'image', 'video', 'document', 'location', 'sticker', 'contacts',
                'button', 'interactive', 'order', 'unsupported', 'unknown', ...self::IgnoredMessageTypes,
            ])],
            'content' => ['exclude_unless:message_type,text', 'bail', 'required', 'string', 'max:4096', 'not_regex:/\x00/'],
        ];
    }
}
