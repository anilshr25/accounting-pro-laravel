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

    protected function prepareForValidation(): void
    {
        $input = $this->all();

        if (array_key_exists('items', $input) || ! array_is_list($input) || empty($input)) {
            return;
        }

        $first = is_array($input[0] ?? null) ? $input[0] : [];

        $this->merge([
            'action' => $first['action'] ?? null,
            'date' => $first['date'] ?? null,
            'remarks' => $first['remarks'] ?? null,
            'stock_invoice_number' => $first['stock_invoice_number'] ?? null,
            'from_product_type_id' => $first['from_product_type_id'] ?? null,
            'to_product_type_id' => $first['to_product_type_id'] ?? null,
            'items' => array_values(array_filter($input, 'is_array')),
        ]);
    }

    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(['in', 'out', 'transfer'])],
            'date' => 'nullable|date',
            'remarks' => 'nullable|string|max:1000',
            'stock_invoice_number' => 'nullable|string|max:255',

            'product_id' => 'required_without:items|nullable|integer|exists:products,id',
            'product_type_id' => 'nullable|integer|exists:product_types,id',
            'from_product_type_id' => 'nullable|integer|exists:product_types,id',
            'to_product_type_id' => 'nullable|integer|exists:product_types,id',
            'quantity' => 'required_without:items|nullable|numeric|min:0.001',

            'items' => 'required_without:product_id|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.001',
            'items.*.date' => 'nullable|date',
            'items.*.remarks' => 'nullable|string|max:1000',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $action = $this->input('action');

            $this->validateRow($validator, $action, [
                'product_type_id' => $this->input('product_type_id'),
                'from_product_type_id' => $this->input('from_product_type_id'),
                'to_product_type_id' => $this->input('to_product_type_id'),
            ]);
        });
    }

    protected function validateRow(Validator $validator, $action, array $source): void
    {
        $from = $source['from_product_type_id'] ?? $source['product_type_id'] ?? null;
        $toRaw = $source['to_product_type_id'] ?? null;
        $to = $toRaw ?? $source['product_type_id'] ?? null;

        if ($action === 'out' && ! $from) {
            $validator->errors()->add('from_product_type_id', 'The source type is required for stock out.');
        }

        if ($action === 'in' && ! $to) {
            $validator->errors()->add('to_product_type_id', 'The destination type is required for stock in.');
        }

        if ($action === 'transfer' || ($action === 'out' && $toRaw)) {
            if (! $from) {
                $validator->errors()->add('from_product_type_id', 'The source type is required for a transfer.');
            }

            if (! $toRaw) {
                $validator->errors()->add('to_product_type_id', 'The destination type is required for a transfer.');
            }

            if ($from && $toRaw && (int) $from === (int) $toRaw) {
                $validator->errors()->add('to_product_type_id', 'Source and destination types must be different.');
            }
        }
    }
}
