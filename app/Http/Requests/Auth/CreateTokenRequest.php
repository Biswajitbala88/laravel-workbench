<?php

namespace App\Http\Requests\Auth;

use App\Support\TokenAbility;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateTokenRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['required', 'string', 'distinct', Rule::in(TokenAbility::grantable())],
            // Scoped tokens always expire; 1 year at most.
            'expires_in_days' => ['sometimes', 'integer', 'between:1,365'],
        ];
    }
}
