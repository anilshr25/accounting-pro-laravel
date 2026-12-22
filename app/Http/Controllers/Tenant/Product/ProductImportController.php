<?php

namespace App\Http\Controllers\Tenant\Product;

use App\Http\Controllers\Controller;
use App\Imports\ProductImport;
use App\Models\Tenant\Product\ProductCategory;
use App\Models\Tenant\Product\ProductType;
use App\Models\Tenant\Product\ProductUnit;
use App\Models\Tenant\SubGroup\SubGroup;
use App\Services\Tenant\Product\ProductService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

class ProductImportController extends Controller
{
    public function __construct(private ProductService $productService) {}

    public function import(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv|max:10240',
        ]);

        try {
            $import = new ProductImport;
            Excel::import($import, $request->file('file'));

            $rows = collect($import->rows ?? [])
                ->map(fn ($row) => $this->normalizeRow(collect($row)))
                ->filter(fn ($row) => collect($row)->filter(fn ($value) => $value !== null && $value !== '')->isNotEmpty())
                ->values();

            if ($rows->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'The file contains no data.',
                ], 422);
            }

            $errors = [];
            $prepared = [];

            foreach ($rows as $index => $row) {
                $validator = Validator::make($row, [
                    'product_name' => 'required|string|max:255',
                    'type' => 'nullable|string|max:255',
                    'category' => 'nullable|string|max:255',
                    'unit' => 'nullable|string|max:255',
                    'sub_group' => 'nullable|string|max:255',
                    'sub_group_id' => 'nullable|integer',
                    'sell_price' => 'nullable|numeric',
                    'cost_price' => 'nullable|numeric',
                    'is_vat_included' => 'nullable|boolean',
                    'vat_percentage' => 'nullable|numeric|min:0|max:100',
                    'quantity' => 'nullable|numeric|min:0',
                ]);

                $rowErrors = $validator->errors()->all();

                if ($rowErrors === []) {
                    $lookups = [
                        'type' => [ProductType::class, 'type_id'],
                        'category' => [ProductCategory::class, 'category_id'],
                        'unit' => [ProductUnit::class, 'unit_id'],
                    ];

                    $resolved = ['sub_group_id' => null];

                    foreach ($lookups as $field => [$model, $key]) {
                        $name = $row[$field] ?? null;

                        if ($name === null) {
                            $resolved[$key] = null;

                            continue;
                        }

                        $record = $model::query()
                            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                            ->first();

                        if (! $record) {
                            $rowErrors[] = ucfirst(str_replace('_', ' ', $field))." not found: {$name}";

                            continue;
                        }

                        $resolved[$key] = $record->id;
                    }

                    if (($row['sub_group'] ?? null) !== null) {
                        $record = SubGroup::query()
                            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($row['sub_group'])])
                            ->first();

                        if (! $record) {
                            $rowErrors[] = "Sub group not found: {$row['sub_group']}";
                        } else {
                            $resolved['sub_group_id'] = $record->id;
                        }
                    } elseif (($row['sub_group_id'] ?? null) !== null) {
                        $record = SubGroup::query()->find($row['sub_group_id']);

                        if (! $record) {
                            $rowErrors[] = "Sub group not found for id: {$row['sub_group_id']}";
                        } else {
                            $resolved['sub_group_id'] = $record->id;
                        }
                    }

                    if ($rowErrors === []) {
                        $prepared[] = [
                            'product_name' => $row['product_name'],
                            'product_type_id' => $resolved['type_id'],
                            'product_category_id' => $resolved['category_id'],
                            'product_unit_id' => $resolved['unit_id'],
                            'sub_group_id' => $resolved['sub_group_id'],
                            'sell_price' => $row['sell_price'] ?? null,
                            'cost_price' => $row['cost_price'] ?? null,
                            'is_vat_included' => $row['is_vat_included'] ?? false,
                            'vat_percentage' => $row['vat_percentage'] ?? null,
                            'quantity' => $row['quantity'] ?? 0,
                        ];
                    }
                }

                if ($rowErrors !== []) {
                    $errors[] = [
                        'row' => $index + 2,
                        'product_name' => $row['product_name'] ?? null,
                        'errors' => $rowErrors,
                    ];
                }
            }

            if ($errors !== []) {
                return response()->json([
                    'success' => false,
                    'message' => 'File validation failed. No products were imported.',
                    'errors' => $errors,
                ], 422);
            }

            DB::transaction(function () use ($prepared) {
                foreach ($prepared as $data) {
                    if (! $this->productService->store($data)) {
                        throw new \Exception('Failed to save product: '.$data['product_name']);
                    }
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'Products imported successfully.',
                'imported' => count($prepared),
            ], 200);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to import products.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    private function normalizeRow($row): array
    {
        $value = fn (array $keys) => $this->firstValue($row, $keys);

        $productName = $this->nullableString($value(['product_name', 'name']));

        return [
            'product_name' => $productName,
            'type' => $this->nullableString($value(['type', 'product_type'])),
            'category' => $this->nullableString($value(['category', 'product_category'])),
            'unit' => $this->nullableString($value(['unit', 'product_unit'])),
            'sub_group' => $this->nullableString($value(['sub_group', 'subgroup', 'sub_group_name'])),
            'sub_group_id' => $this->normalizeNumber($value(['sub_group_id'])),
            'sell_price' => $this->normalizeNumber($value(['sell_price'])),
            'cost_price' => $this->normalizeNumber($value(['cost_price'])),
            'is_vat_included' => $this->normalizeBoolean($value(['is_vat_included', 'vat_included'])),
            'vat_percentage' => $this->normalizeNumber($value(['vat_percentage', 'vat'])),
            'quantity' => $this->normalizeNumber($value(['quantity', 'opening_stock'])),
        ];
    }

    private function firstValue($row, array $keys)
    {
        foreach ($keys as $key) {
            if ($row->has($key)) {
                return $row->get($key);
            }
        }

        return null;
    }

    private function nullableString($value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function normalizeNumber($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $value = str_replace([',', '%'], '', trim($value));
        }

        return is_numeric($value) ? $value + 0 : $value;
    }

    private function normalizeBoolean($value)
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value) || is_int($value)) {
            return (bool) $value;
        }

        return match (strtolower(trim((string) $value))) {
            '1', 'true', 'yes', 'y' => true,
            '0', 'false', 'no', 'n' => false,
            default => $value,
        };
    }
}
