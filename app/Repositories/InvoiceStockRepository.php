<?php

namespace App\Repositories;

use App\Models\Tenant\Invoice\Invoice;
use App\Models\Tenant\Product\Product;
use Illuminate\Validation\ValidationException;

final class InvoiceStockRepository
{
    public function lockInvoice(int $id, array $items = []): Invoice
    {
        $invoice = Invoice::query()->lockForUpdate()->findOrFail($id);
        // Match the create path before taking any invoice-item range locks.
        $this->lockProducts($items);
        $previous = $invoice->items()->lockForUpdate()->pluck('product_id')->all();
        $removed = array_diff($previous, array_column($items, 'product_id'));
        if ($removed) {
            $this->lockProducts([], $removed);
        }

        return $invoice;
    }

    public function lockProducts(array $items, array $previous = []): void
    {
        // Acquire all product locks in a consistent order before any snapshot reads.
        $requested = collect($items)->pluck('product_id')->filter(fn ($id) => $id !== null)->map(fn ($id) => (int) $id);
        $ids = $requested->merge($previous)->filter()->unique()->sort()->values();
        if ($ids->isEmpty() && $requested->isEmpty()) {
            return;
        }
        $found = Product::query()->whereKey($ids->all())->orderBy('id')->lockForUpdate()->pluck('id');
        if ($requested->diff($found)->isNotEmpty()) {
            throw ValidationException::withMessages(['items' => ['A selected product is unavailable.']]);
        }
    }
}
