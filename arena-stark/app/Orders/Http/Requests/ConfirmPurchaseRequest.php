<?php

namespace App\Orders\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ConfirmPurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check();
    }

    public function rules(): array
    {
        return [
            'card_number' => ['nullable', 'string', 'regex:/^[\d ]{12,23}$/'],
        ];
    }

    public function messages(): array
    {
        return ['card_number.regex' => 'Número de cartão inválido.'];
    }

    public function cardNumber(): string
    {
        return (string) ($this->input('card_number') ?: '4242 4242 4242 4242');
    }
}
