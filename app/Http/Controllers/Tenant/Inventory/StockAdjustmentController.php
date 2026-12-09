<?php

namespace App\Http\Controllers\Tenant\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Inventory\StockAdjustmentRequest;
use App\Services\Tenant\Inventory\StockService;

class StockAdjustmentController extends Controller
{
    public function store(StockAdjustmentRequest $request)
    {
        $data = $request->validated();
        $action = $data['action'];
        $legacyType = $data['product_type_id'] ?? null;
        $from = $data['from_product_type_id'] ?? null;
        $to = $data['to_product_type_id'] ?? null;

        $isTransfer = $action === 'transfer' || ($action === 'out' && $to);

        if ($isTransfer) {
            $data['from_product_type_id'] = $from ?? $legacyType;
            $data['to_product_type_id'] = $to;

            $movements = StockService::transfer($data);

            return response(['status' => 'OK', 'data' => $movements], 200);
        }

        $data['direction'] = $action;
        $data['product_type_id'] = $action === 'out' ? ($from ?? $legacyType) : ($to ?? $legacyType);

        $movement = StockService::adjust($data);

        return response(['status' => 'OK', 'data' => $movement], 200);
    }
}
