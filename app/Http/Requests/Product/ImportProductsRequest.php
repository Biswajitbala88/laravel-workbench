<?php

namespace App\Http\Requests\Product;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;

class ImportProductsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Product::class);
    }

    public function rules(): array
    {
        return [
            // mimes checks the file CONTENT (not the client's file name / extension);
            // max is in kilobytes. CSV is detected as text/csv or text/plain.
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ];
    }
}
