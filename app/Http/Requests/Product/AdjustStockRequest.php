<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;

class AdjustStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('product'));
    }

    public function rules(): array
    {
        return [
            // +10 = delivery received, -3 = damaged units written off.
            'delta' => ['required', 'integer', 'not_in:0', 'between:-100000,100000'],
        ];
    }
}
