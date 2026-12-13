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
            'items' => array_values(array_filter($input, 'is_array')),
        ]);
    }

    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(['in', 'out', 'transfer'])],
            'date' => 'nullable|date',
            'remarks' => 'nullable|string|max:1000',

            'product_id' => 'required_without:items|nullable|integer|exists:products,id',
            'product_type_id' => 'nullable|integer|exists:product_types,id',
            'from_product_type_id' => 'nullable|integer|exists:product_types,id',
            'to_product_type_id' => 'nullable|integer|exists:product_types,id',
            'quantity' => 'required_without:items|nullable|numeric|min:0.001',

            'items' => 'required_without:product_id|array|min:1',
            'items.*.action' => ['nullable', Rule::in(['in', 'out', 'transfer'])],
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.product_type_id' => 'nullable|integer|exists:product_types,id',
            'items.*.from_product_type_id' => 'nullable|integer|exists:product_types,id',
            'items.*.to_product_type_id' => 'nullable|integer|exists:product_types,id',
            'items.*.quantity' => 'required|numeric|min:0.001',
            'items.*.date' => 'nullable|date',
            'items.*.remarks' => 'nullable|string|max:1000',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $action = $this->input('action');

            if ($this->has('items')) {
                foreach ((array) $this->input('items', []) as $index => $item) {
                    if (is_array($item)) {
                        $this->validateRow($validator, $action, $item, "items.{$index}.");
                    }
                }

                return;
            }

            $this->validateRow($validator, $action, [
                'product_type_id' => $this->input('product_type_id'),
                'from_product_type_id' => $this->input('from_product_type_id'),
                'to_product_type_id' => $this->input('to_product_type_id'),
            ], '');
        });
    }

    protected function validateRow(Validator $validator, $action, array $row, string $prefix): void
    {
        $action = $row['action'] ?? $action;
        $from = $row['from_product_type_id'] ?? $row['product_type_id'] ?? null;
        $toRaw = $row['to_product_type_id'] ?? null;
        $to = $toRaw ?? $row['product_type_id'] ?? null;

        if ($action === 'out' && ! $from) {
            $validator->errors()->add($prefix.'from_product_type_id', 'The source type is required for stock out.');
        }

        if ($action === 'in' && ! $to) {
            $validator->errors()->add($prefix.'to_product_type_id', 'The destination type is required for stock in.');
        }

        if ($action === 'transfer' || ($action === 'out' && $toRaw)) {
            if (! $from) {
                $validator->errors()->add($prefix.'from_product_type_id', 'The source type is required for a transfer.');
            }

            if (! $toRaw) {
                $validator->errors()->add($prefix.'to_product_type_id', 'The destination type is required for a transfer.');
            }

            if ($from && $toRaw && (int) $from === (int) $toRaw) {
                $validator->errors()->add($prefix.'to_product_type_id', 'Source and destination types must be different.');
            }
        }
    }
}
