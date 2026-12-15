<?php

namespace App\Services\Traits;

use App\Models\Tenant\Invoice\Invoice;
use App\Models\Tenant\Invoice\Return\InvoiceReturn;
use App\Models\Tenant\Product\Product;
use App\Models\Tenant\Purchase\Order\PurchaseOrder;
use App\Models\Tenant\Purchase\Return\PurchaseReturn;
use App\Services\Tenant\Inventory\StockService;

trait SyncsDocumentStock
{
    protected function fillProductDescription(array $data, $item = null): array
    {
        $productId = $data['product_id'] ?? $item?->product_id;

        if (! $productId || ! empty($data['description'])) {
            return $data;
        }

        $productChanged = ! $item
            || (isset($data['product_id']) && (int) $data['product_id'] !== (int) $item->product_id);

        if ($productChanged) {
            $data['description'] = Product::find($productId)?->product_name;
        }

        return $data;
    }

    protected function syncStockForItem($item, string $document): void
    {
        $header = match ($document) {
            'purchase_order' => PurchaseOrder::find($item->purchase_order_id),
            'invoice' => Invoice::find($item->invoice_id),
            'purchase_return' => PurchaseReturn::find($item->purchase_return_id),
            'invoice_return' => InvoiceReturn::find($item->invoice_return_id),
            default => null,
        };

        if (! $header) {
            return;
        }

        match ($document) {
            'purchase_order' => StockService::syncPurchaseOrder($header),
            'invoice' => StockService::syncInvoice($header),
            'purchase_return' => StockService::syncPurchaseReturn($header),
            'invoice_return' => StockService::syncInvoiceReturn($header),
            default => null,
        };
    }
}
