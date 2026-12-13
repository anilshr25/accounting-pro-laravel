<?php

namespace App\Http\Controllers\Tenant\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Inventory\StockAdjustmentRequest;
use App\Services\Tenant\Inventory\StockService;
use Illuminate\Support\Facades\DB;

class StockAdjustmentController extends Controller
{
    public function store(StockAdjustmentRequest $request)
    {
        $data = $request->validated();
        $action = $data['action'];

        $items = $data['items'] ?? [];

        if (empty($items)) {
            $items = [[
                'product_id' => $data['product_id'],
                'product_type_id' => $data['product_type_id'] ?? null,
                'from_product_type_id' => $data['from_product_type_id'] ?? null,
                'to_product_type_id' => $data['to_product_type_id'] ?? null,
                'quantity' => $data['quantity'],
                'remarks' => $data['remarks'] ?? null,
            ]];
        }

        $results = DB::transaction(function () use ($action, $items, $data) {
            $results = [];

            foreach ($items as $item) {
                $row = array_merge([
                    'date' => $data['date'] ?? null,
                    'remarks' => $data['remarks'] ?? null,
                ], $item);

                $rowAction = $row['action'] ?? $action;
                $legacyType = $row['product_type_id'] ?? null;
                $from = $row['from_product_type_id'] ?? null;
                $to = $row['to_product_type_id'] ?? null;

                $isTransfer = $rowAction === 'transfer' || ($rowAction === 'out' && $to);

                if ($isTransfer) {
                    $row['from_product_type_id'] = $from ?? $legacyType;
                    $row['to_product_type_id'] = $to;

                    $results[] = StockService::transfer($row);

                    continue;
                }

                $row['direction'] = $rowAction;
                $row['product_type_id'] = $rowAction === 'out' ? ($from ?? $legacyType) : ($to ?? $legacyType);

                $results[] = StockService::adjust($row);
            }

            return $results;
        });

        $payload = empty($data['items']) ? ($results[0] ?? null) : $results;

        return response(['status' => 'OK', 'data' => $payload], 200);
    }
}
