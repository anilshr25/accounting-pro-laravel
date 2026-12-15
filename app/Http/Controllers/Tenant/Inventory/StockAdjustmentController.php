<?php

namespace App\Http\Controllers\Tenant\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Inventory\StockAdjustmentRequest;
use App\Services\Tenant\Inventory\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StockAdjustmentController extends Controller
{
    public function index(Request $request)
    {
        return StockService::paginate($request, 25);
    }

    public function store(StockAdjustmentRequest $request)
    {
        $data = $request->validated();
        $action = $data['action'];

        $legacyType = $data['product_type_id'] ?? null;
        $from = $data['from_product_type_id'] ?? null;
        $to = $data['to_product_type_id'] ?? null;

        $isTransfer = $action === 'transfer' || ($action === 'out' && $to);

        $items = $data['items'] ?? [];

        if (empty($items)) {
            $items = [[
                'product_id' => $data['product_id'],
                'quantity' => $data['quantity'],
            ]];
        }

        $results = DB::transaction(function () use ($action, $items, $data, $legacyType, $from, $to, $isTransfer) {
            $results = [];

            foreach ($items as $item) {
                $row = array_merge([
                    'date' => $data['date'] ?? null,
                    'remarks' => $data['remarks'] ?? null,
                    'stock_invoice_number' => $data['stock_invoice_number'] ?? null,
                ], $item);

                if ($isTransfer) {
                    $row['from_product_type_id'] = $from ?? $legacyType;
                    $row['to_product_type_id'] = $to;

                    $results[] = StockService::transfer($row);

                    continue;
                }

                $row['direction'] = $action;
                $row['product_type_id'] = $action === 'out' ? ($from ?? $legacyType) : ($to ?? $legacyType);

                $results[] = StockService::adjust($row);
            }

            return $results;
        });

        $payload = empty($data['items']) ? ($results[0] ?? null) : $results;

        return response(['status' => 'OK', 'data' => $payload], 200);
    }
}
