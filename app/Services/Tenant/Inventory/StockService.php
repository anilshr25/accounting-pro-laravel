<?php

namespace App\Services\Tenant\Inventory;

use App\Http\Resources\Tenant\Inventory\StockMovementResource;
use App\Models\Tenant\Inventory\StockMovement;
use App\Models\Tenant\Product\Product;
use App\Models\Tenant\Product\ProductType;
use App\Models\Tenant\Product\ProductTypeStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockService
{
    public static function paginate($request, $limit = 25)
    {
        $movements = StockMovement::query()
            ->with([
                'product:id,product_name,code,product_unit_id',
                'product.productUnit:id,name',
                'productType:id,name',
            ])
            ->whereIn('reference_type', ['adjustment', 'transfer'])
            ->when($request->filled('direction'), fn ($query) => $query->where('direction', $request->direction))
            ->when($request->filled('product_id'), fn ($query) => $query->where('product_id', $request->product_id))
            ->when($request->filled('product_type_id'), fn ($query) => $query->where('product_type_id', $request->product_type_id))
            ->when($request->filled('reference_type'), fn ($query) => $query->where('reference_type', $request->reference_type))
            ->when($request->filled('stock_invoice_number'), fn ($query) => $query->where('stock_invoice_number', 'like', "%{$request->stock_invoice_number}%"))
            ->when($request->filled('remarks'), fn ($query) => $query->where('remarks', 'like', "%{$request->remarks}%"))
            ->when($request->filled('date_from'), fn ($query) => $query->whereDate('date', '>=', $request->date_from))
            ->when($request->filled('date_to'), fn ($query) => $query->whereDate('date', '<=', $request->date_to))
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = trim($request->search);

                $query->where(function ($query) use ($search) {
                    $query->where('stock_invoice_number', 'like', "%{$search}%")
                        ->orWhere('remarks', 'like', "%{$search}%")
                        ->orWhereHas('product', function ($query) use ($search) {
                            $query->where('product_name', 'like', "%{$search}%")
                                ->orWhere('code', 'like', "%{$search}%");
                        });
                });
            })
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($request->limit ?? $limit);

        return StockMovementResource::collection($movements);
    }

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

    public static function setOpeningStock(Product $product, $quantity, $typeId = null): void
    {
        DB::transaction(function () use ($product, $quantity, $typeId) {
            $productId = $product->id;
            $resolvedTypeId = self::resolveTypeId($typeId ?? $product->product_type_id);

            $openingMatch = [
                'product_id' => $productId,
                'reference_type' => 'product',
                'reference_id' => $productId,
            ];

            $opening = StockMovement::query()->where($openingMatch)->first();

            $openingQuantity = (float) ($opening?->quantity ?? 0);
            $openingInResolvedType = $opening && (int) $opening->product_type_id === (int) $resolvedTypeId;
            $current = self::currentQuantity($productId, $resolvedTypeId);
            $desired = max(0, (float) $quantity);
            $newOpening = $desired - ($current - ($openingInResolvedType ? $openingQuantity : 0));

            StockMovement::query()->where($openingMatch)->delete();

            if ($newOpening > 0) {
                StockMovement::create($openingMatch + [
                    'product_type_id' => $resolvedTypeId,
                    'direction' => 'in',
                    'quantity' => $newOpening,
                    'date' => null,
                    'remarks' => 'Opening stock',
                ]);
            }

            self::recalculate([$productId], $resolvedTypeId ? [$resolvedTypeId] : []);
        });
    }

    public static function adjust(array $data): StockMovement
    {
        return DB::transaction(function () use ($data) {
            $productId = (int) $data['product_id'];
            $typeId = self::resolveTypeId($data['product_type_id'] ?? null);
            $direction = $data['direction'] ?? $data['action'] ?? null;
            $quantity = (float) $data['quantity'];

            if (! in_array($direction, ['in', 'out'], true)) {
                throw ValidationException::withMessages(['action' => ['Action must be either in or out.']]);
            }

            if ($quantity <= 0) {
                throw ValidationException::withMessages(['quantity' => ['Quantity must be greater than 0.']]);
            }

            if ($direction === 'out') {
                $available = self::currentQuantity($productId, $typeId);
                if (round($quantity - $available, 3) > 0) {
                    $name = Product::query()->whereKey($productId)->value('product_name') ?? "ID {$productId}";
                    throw ValidationException::withMessages([
                        'quantity' => ["Insufficient stock for {$name}. Available: {$available}, requested: {$quantity}."],
                    ]);
                }
            }

            $movement = StockMovement::create([
                'product_id' => $productId,
                'product_type_id' => $typeId,
                'direction' => $direction,
                'quantity' => $quantity,
                'reference_type' => 'adjustment',
                'reference_id' => null,
                'reference_line_id' => null,
                'stock_invoice_number' => $data['stock_invoice_number'] ?? null,
                'date' => $data['date'] ?? now()->toDateString(),
                'remarks' => $data['remarks'] ?? 'Stock adjustment',
            ]);

            self::recalculate([$productId], $typeId ? [$typeId] : []);

            return $movement;
        });
    }

    public static function transfer(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $productId = (int) $data['product_id'];
            $fromTypeId = self::resolveTypeId($data['from_product_type_id'] ?? null);
            $toTypeId = self::resolveTypeId($data['to_product_type_id'] ?? null);
            $quantity = (float) $data['quantity'];

            if (! $fromTypeId || ! $toTypeId) {
                throw ValidationException::withMessages(['product_type_id' => ['Both source and destination types are required.']]);
            }
            if ($fromTypeId === $toTypeId) {
                throw ValidationException::withMessages(['to_product_type_id' => ['Source and destination types must be different.']]);
            }
            if ($quantity <= 0) {
                throw ValidationException::withMessages(['quantity' => ['Quantity must be greater than 0.']]);
            }

            $available = self::currentQuantity($productId, $fromTypeId);
            if (round($quantity - $available, 3) > 0) {
                $name = Product::query()->whereKey($productId)->value('product_name') ?? "ID {$productId}";
                throw ValidationException::withMessages([
                    'quantity' => ["Insufficient stock for {$name} in source type. Available: {$available}, requested: {$quantity}."],
                ]);
            }

            $date = $data['date'] ?? now()->toDateString();
            $remarks = $data['remarks'] ?? null;
            $stockInvoiceNumber = $data['stock_invoice_number'] ?? null;
            $fromName = ProductType::query()->whereKey($fromTypeId)->value('name');
            $toName = ProductType::query()->whereKey($toTypeId)->value('name');

            $out = StockMovement::create([
                'product_id' => $productId,
                'product_type_id' => $fromTypeId,
                'direction' => 'out',
                'quantity' => $quantity,
                'reference_type' => 'transfer',
                'reference_id' => null,
                'stock_invoice_number' => $stockInvoiceNumber,
                'date' => $date,
                'remarks' => $remarks ?: "Transfer to {$toName}",
            ]);

            $in = StockMovement::create([
                'product_id' => $productId,
                'product_type_id' => $toTypeId,
                'direction' => 'in',
                'quantity' => $quantity,
                'reference_type' => 'transfer',
                'reference_id' => null,
                'stock_invoice_number' => $stockInvoiceNumber,
                'date' => $date,
                'remarks' => $remarks ?: "Transfer from {$fromName}",
            ]);

            self::recalculate([$productId], [$fromTypeId, $toTypeId]);

            return ['out' => $out, 'in' => $in];
        });
    }

    public static function syncDocument(string $referenceType, $referenceId, bool $active, $items, array $meta = []): void
    {
        DB::transaction(function () use ($referenceType, $referenceId, $active, $items, $meta) {
            $lines = collect($items);
            $existingIds = self::movementProductIds($referenceType, $referenceId);
            $productIds = $existingIds
                ->merge($lines->pluck('product_id'))
                ->filter()
                ->unique()
                ->values()
                ->all();

            $affectedTypeIds = StockMovement::query()
                ->where('reference_type', $referenceType)
                ->where('reference_id', $referenceId)
                ->pluck('product_type_id')
                ->merge($lines->map(fn ($item) => $item->product_type_id ?? $item->product?->product_type_id ?? null))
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

                    $typeId = self::resolveTypeId($item->product_type_id ?? $item->product?->product_type_id ?? Product::query()->whereKey($item->product_id)->value('product_type_id'));

                    StockMovement::create([
                        'product_id' => $item->product_id,
                        'product_type_id' => $typeId,
                        'direction' => $meta['direction'] ?? 'in',
                        'quantity' => $item->quantity,
                        'reference_type' => $referenceType,
                        'reference_id' => $referenceId,
                        'reference_line_id' => $item->id ?? null,
                        'date' => $meta['date'] ?? null,
                        'remarks' => $meta['remarks'] ?? null,
                    ]);

                    if ($typeId) {
                        $affectedTypeIds[] = $typeId;
                    }
                }
            }

            self::recalculate($productIds, array_unique($affectedTypeIds));
        });
    }

    protected static function ensureSufficientStock(string $referenceType, $referenceId, $lines): void
    {
        $requested = $lines
            ->filter(fn ($item) => ! empty($item->product_id) && (float) $item->quantity > 0)
            ->groupBy(fn ($item) => $item->product_id.'|'.($item->product_type_id ?? $item->product?->product_type_id ?? Product::query()->whereKey($item->product_id)->value('product_type_id') ?? ''))
            ->map(fn ($items) => [
                'product_id' => $items->first()->product_id,
                'product_type_id' => self::resolveTypeId($items->first()->product_type_id ?? $items->first()->product?->product_type_id ?? Product::query()->whereKey($items->first()->product_id)->value('product_type_id')),
                'quantity' => $items->sum(fn ($item) => (float) $item->quantity),
            ]);

        foreach ($requested as $row) {
            $productId = $row['product_id'];
            $typeId = $row['product_type_id'];
            $quantity = $row['quantity'];

            $query = fn () => StockMovement::query()
                ->where('product_id', $productId)
                ->when($typeId, fn ($q) => $q->where('product_type_id', $typeId), fn ($q) => $q->whereNull('product_type_id'))
                ->where(function ($q) use ($referenceType, $referenceId) {
                    $q->where('reference_type', '!=', $referenceType)
                        ->orWhere('reference_id', '!=', $referenceId);
                });

            $received = (float) $query()->where('direction', 'in')->sum('quantity');
            $issued = (float) $query()->where('direction', 'out')->sum('quantity');
            $available = $received - $issued;

            if (round($quantity - $available, 3) > 0) {
                $name = Product::query()->whereKey($productId)->value('product_name') ?? "ID {$productId}";
                $typeName = $typeId ? (ProductType::query()->whereKey($typeId)->value('name') ?? 'selected type') : 'stock';

                throw ValidationException::withMessages([
                    'items' => [
                        "Insufficient stock for {$name} ({$typeName}). Available: {$available}, requested: {$quantity}.",
                    ],
                ]);
            }
        }
    }

    public static function deleteDocument(string $referenceType, $referenceId): void
    {
        $productIds = self::movementProductIds($referenceType, $referenceId)->all();
        $typeIds = StockMovement::query()->where('reference_type', $referenceType)->where('reference_id', $referenceId)->pluck('product_type_id')->filter()->all();

        DB::transaction(function () use ($referenceType, $referenceId, $productIds, $typeIds) {
            self::deleteDocumentMovements($referenceType, $referenceId);
            self::recalculate($productIds, $typeIds);
        });
    }

    public static function recalculate(array $productIds, array $typeIds = []): void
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

            $typeIdsToUpdate = collect($typeIds)
                ->merge(StockMovement::query()->where('product_id', $productId)->whereNotNull('product_type_id')->pluck('product_type_id'))
                ->merge(ProductTypeStock::query()->where('product_id', $productId)->pluck('product_type_id'))
                ->filter()
                ->unique()
                ->values();

            foreach ($typeIdsToUpdate as $typeId) {
                $typeReceived = (float) StockMovement::query()->where('product_id', $productId)->where('product_type_id', $typeId)->where('direction', 'in')->sum('quantity');
                $typeIssued = (float) StockMovement::query()->where('product_id', $productId)->where('product_type_id', $typeId)->where('direction', 'out')->sum('quantity');
                $qty = $typeReceived - $typeIssued;

                ProductTypeStock::query()->updateOrCreate(
                    ['product_id' => $productId, 'product_type_id' => $typeId],
                    ['quantity' => $qty]
                );
            }
        }
    }

    public static function currentQuantity(int $productId, $typeId = null): float
    {
        if ($typeId) {
            $received = (float) StockMovement::query()->where('product_id', $productId)->where('product_type_id', $typeId)->where('direction', 'in')->sum('quantity');
            $issued = (float) StockMovement::query()->where('product_id', $productId)->where('product_type_id', $typeId)->where('direction', 'out')->sum('quantity');

            return $received - $issued;
        }

        $received = (float) StockMovement::query()->where('product_id', $productId)->where('direction', 'in')->sum('quantity');
        $issued = (float) StockMovement::query()->where('product_id', $productId)->where('direction', 'out')->sum('quantity');

        return $received - $issued;
    }

    protected static function resolveTypeId($typeId)
    {
        if ($typeId) {
            return (int) $typeId;
        }

        $default = ProductType::query()->where('is_default', true)->value('id');

        return $default ? (int) $default : null;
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
