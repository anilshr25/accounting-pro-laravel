<?php

namespace App\Services\Tenant\Invoice\Return\Item;

use App\Http\Resources\Tenant\Invoice\Return\Item\InvoiceReturnItemResource;
use App\Models\Tenant\Invoice\Return\Item\InvoiceReturnItem;
use App\Services\Traits\SyncsDocumentStock;
use Illuminate\Support\Facades\DB;

class InvoiceReturnItemService
{
    use SyncsDocumentStock;

    protected $invoice_return_item;

    public function __construct(InvoiceReturnItem $invoice_return_item)
    {
        $this->invoice_return_item = $invoice_return_item;
    }

    public function paginate($request, $limit = 25)
    {
        $invoice_return_item = $this->invoice_return_item
            ->with('product')
            ->when($request->filled('invoice_return_id'), function ($query) use ($request) {
                $query->where('invoice_return_id', $request->invoice_return_id);
            })
            ->paginate($request->limit ?? $limit);

        return InvoiceReturnItemResource::collection($invoice_return_item);
    }

    public function store($data)
    {
        try {
            return DB::transaction(function () use ($data) {
                $data = $this->fillProductDescription($data);
                $item = $this->invoice_return_item->create($data);
                $this->syncStockForItem($item, 'invoice_return');

                return $item;
            });
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        $invoice_return_item = $this->invoice_return_item->with('product')->find($id);
        if (! $invoice_return_item) {
            return null;
        }

        return $resource ? new InvoiceReturnItemResource($invoice_return_item) : $invoice_return_item;
    }

    public function update($id, $data)
    {
        try {
            return DB::transaction(function () use ($id, $data) {
                $invoice_return_item = $this->find($id);
                if (! $invoice_return_item) {
                    return false;
                }
                $data = $this->fillProductDescription($data, $invoice_return_item);
                $updated = $invoice_return_item->update($data);
                if ($updated) {
                    $this->syncStockForItem($invoice_return_item, 'invoice_return');
                }

                return $updated;
            });
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        try {
            return DB::transaction(function () use ($id) {
                $invoice_return_item = $this->find($id);
                if (! $invoice_return_item) {
                    return false;
                }
                $deleted = $invoice_return_item->delete();
                if ($deleted) {
                    $this->syncStockForItem($invoice_return_item, 'invoice_return');
                }

                return $deleted;
            });
        } catch (\Exception $ex) {
            return false;
        }
    }
}
