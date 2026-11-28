<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;

class SetStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('product'));
    }

    public function rules(): array
    {
        return [
            'stock' => ['required', 'integer', 'min:0', 'max:4294967295'],
            // The version the client read. Required: without it this would be a blind overwrite.
            'version' => ['required', 'integer', 'min:0'],
        ];
    }
}
