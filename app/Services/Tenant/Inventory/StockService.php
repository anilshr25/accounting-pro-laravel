<?php

namespace App\Services\Tenant\Inventory;

use App\Models\Tenant\Inventory\StockMovement;
use App\Models\Tenant\Product\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockService
{
    public static function syncPurchaseOrder($purchaseOrder): void
    {
        $purchaseOrder->load('items');

        self::syncDocument('purchase_order', $purchaseOrder->id, $purchaseOrder->status === 'received', $purchaseOrder->items, [
            'direction' => 'in',
            'date' => $purchaseOrder->received_date ?? $purchaseOrder->order_date,
            'remarks' => 'Purchase Order '.$purchaseOrder->purchase_invoice_number,
        ]);
    }

    public static function deletePurchaseOrder($purchaseOrder): void
    {
        self::deleteDocument('purchase_order', $purchaseOrder->id);
    }

    public static function syncInvoice($invoice): void
    {
        $invoice->load('items');

        self::syncDocument('invoice', $invoice->id, true, $invoice->items, [
            'direction' => 'out',
            'date' => $invoice->invoice_date,
            'remarks' => 'Invoice '.$invoice->invoice_miti,
            'enforce_stock' => true,
        ]);
    }

    public static function deleteInvoice($invoice): void
    {
        self::deleteDocument('invoice', $invoice->id);
    }

    public static function syncPurchaseReturn($purchaseReturn): void
    {
        $purchaseReturn->load('items');

        self::syncDocument('purchase_return', $purchaseReturn->id, true, $purchaseReturn->items, [
            'direction' => 'out',
            'date' => $purchaseReturn->return_date,
            'remarks' => 'Purchase Return '.$purchaseReturn->purchase_return_number,
        ]);
    }

    public static function deletePurchaseReturn($purchaseReturn): void
    {
        self::deleteDocument('purchase_return', $purchaseReturn->id);
    }

    public static function syncInvoiceReturn($invoiceReturn): void
    {
        $invoiceReturn->load('items');

        self::syncDocument('invoice_return', $invoiceReturn->id, true, $invoiceReturn->items, [
            'direction' => 'in',
            'date' => $invoiceReturn->return_date,
            'remarks' => 'Sales Return '.$invoiceReturn->sales_return_number,
        ]);
    }

    public static function deleteInvoiceReturn($invoiceReturn): void
    {
        self::deleteDocument('invoice_return', $invoiceReturn->id);
    }

    public static function setOpeningStock(Product $product, $quantity): void
    {
        DB::transaction(function () use ($product, $quantity) {
            $productId = $product->id;

            $opening = StockMovement::query()
                ->where('product_id', $productId)
                ->where('reference_type', 'product')
                ->where('reference_id', $productId)
                ->first();

            $openingQuantity = (float) ($opening?->quantity ?? 0);
            $current = (float) (Product::query()->whereKey($productId)->value('quantity') ?? 0);
            $desired = max(0, (float) $quantity);
            $newOpening = $desired - ($current - $openingQuantity);

            if ($newOpening <= 0) {
                $opening?->delete();
            } else {
                StockMovement::updateOrCreate(
                    [
                        'product_id' => $productId,
                        'reference_type' => 'product',
                        'reference_id' => $productId,
                    ],
                    [
                        'direction' => 'in',
                        'quantity' => $newOpening,
                        'date' => null,
                        'remarks' => 'Opening stock',
                    ]
                );
            }

            self::recalculate([$productId]);
        });
    }

    public static function syncDocument(string $referenceType, $referenceId, bool $active, $items, array $meta = []): void
    {
        DB::transaction(function () use ($referenceType, $referenceId, $active, $items, $meta) {
            $lines = collect($items);
            $productIds = self::movementProductIds($referenceType, $referenceId)
                ->merge($lines->pluck('product_id'))
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($active && ! empty($meta['enforce_stock'])) {
                self::ensureSufficientStock($referenceType, $referenceId, $lines);
            }

            self::deleteDocumentMovements($referenceType, $referenceId);

            if ($active) {
                foreach ($lines as $item) {
                    if (empty($item->product_id) || (float) $item->quantity <= 0) {
                        continue;
                    }

                    StockMovement::create([
                        'product_id' => $item->product_id,
                        'direction' => $meta['direction'] ?? 'in',
                        'quantity' => $item->quantity,
                        'reference_type' => $referenceType,
                        'reference_id' => $referenceId,
                        'reference_line_id' => $item->id ?? null,
                        'date' => $meta['date'] ?? null,
                        'remarks' => $meta['remarks'] ?? null,
                    ]);
                }
            }

            self::recalculate($productIds);
        });
    }

    protected static function ensureSufficientStock(string $referenceType, $referenceId, $lines): void
    {
        $requested = $lines
            ->filter(fn ($item) => ! empty($item->product_id) && (float) $item->quantity > 0)
            ->groupBy('product_id')
            ->map(fn ($items) => $items->sum(fn ($item) => (float) $item->quantity));

        foreach ($requested as $productId => $quantity) {
            $query = fn () => StockMovement::query()
                ->where('product_id', $productId)
                ->where(function ($q) use ($referenceType, $referenceId) {
                    $q->where('reference_type', '!=', $referenceType)
                        ->orWhere('reference_id', '!=', $referenceId);
                });

            $received = (float) $query()->where('direction', 'in')->sum('quantity');
            $issued = (float) $query()->where('direction', 'out')->sum('quantity');
            $available = $received - $issued;

            if (round($quantity - $available, 3) > 0) {
                $name = Product::query()->whereKey($productId)->value('product_name') ?? "ID {$productId}";

                throw ValidationException::withMessages([
                    'items' => [
                        "Insufficient stock for {$name}. Available: {$available}, requested: {$quantity}.",
                    ],
                ]);
            }
        }
    }

    public static function deleteDocument(string $referenceType, $referenceId): void
    {
        $productIds = self::movementProductIds($referenceType, $referenceId)->all();

        DB::transaction(function () use ($referenceType, $referenceId, $productIds) {
            self::deleteDocumentMovements($referenceType, $referenceId);
            self::recalculate($productIds);
        });
    }

    public static function recalculate(array $productIds): void
    {
        foreach (array_unique(array_filter($productIds)) as $productId) {
            $received = StockMovement::query()
                ->where('product_id', $productId)
                ->where('direction', 'in')
                ->sum('quantity');

            $issued = StockMovement::query()
                ->where('product_id', $productId)
                ->where('direction', 'out')
                ->sum('quantity');

            Product::query()->whereKey($productId)->update(['quantity' => $received - $issued]);
        }
    }

    protected static function deleteDocumentMovements(string $referenceType, $referenceId): void
    {
        StockMovement::query()
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->delete();
    }

    protected static function movementProductIds(string $referenceType, $referenceId)
    {
        return StockMovement::query()
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->pluck('product_id');
    }
}
