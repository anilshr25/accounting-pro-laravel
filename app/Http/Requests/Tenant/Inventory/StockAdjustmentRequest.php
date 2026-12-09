<?php

namespace App\Http\Requests\Tenant\Inventory;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StockAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(['in', 'out', 'transfer'])],
            'product_id' => 'required|integer|exists:products,id',
            'product_type_id' => 'nullable|integer|exists:product_types,id',
            'from_product_type_id' => 'nullable|integer|exists:product_types,id',
            'to_product_type_id' => 'nullable|integer|exists:product_types,id',
            'quantity' => 'required|numeric|min:0.001',
            'date' => 'nullable|date',
            'remarks' => 'nullable|string|max:1000',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $action = $this->input('action');
            $from = $this->input('from_product_type_id') ?? $this->input('product_type_id');
            $to = $this->input('to_product_type_id') ?? $this->input('product_type_id');

            if ($action === 'out' && ! $from) {
                $validator->errors()->add('from_product_type_id', 'The source type is required for stock out.');
            }

            if ($action === 'in' && ! $to) {
                $validator->errors()->add('to_product_type_id', 'The destination type is required for stock in.');
            }

            if ($action === 'transfer' || ($action === 'out' && $this->filled('to_product_type_id'))) {
                if (! $from) {
                    $validator->errors()->add('from_product_type_id', 'The source type is required for a transfer.');
                }

                if (! $this->input('to_product_type_id')) {
                    $validator->errors()->add('to_product_type_id', 'The destination type is required for a transfer.');
                }

                if ($from && $this->input('to_product_type_id') && (int) $from === (int) $this->input('to_product_type_id')) {
                    $validator->errors()->add('to_product_type_id', 'Source and destination types must be different.');
                }
            }
        });
    }
}
