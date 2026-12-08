<?php

namespace App\Services\Tenant\Invoice\Item;

use App\Http\Resources\Tenant\Invoice\Item\InvoiceItemResource;
use App\Models\Tenant\Invoice\Item\InvoiceItem;
use App\Services\Traits\SyncsDocumentStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvoiceItemService
{
    use SyncsDocumentStock;

    protected $invoice_item;

    public function __construct(InvoiceItem $invoice_item)
    {
        $this->invoice_item = $invoice_item;
    }

    public function paginate($request, $limit = 25)
    {
        $invoice_item = $this->invoice_item
            ->with('product')
            ->when($request->filled('invoice_id'), function ($query) use ($request) {
                $query->where('invoice_id', $request->invoice_id);
            })
            ->paginate($request->limit ?? $limit);

        return InvoiceItemResource::collection($invoice_item);
    }

    public function store($data)
    {
        try {
            return DB::transaction(function () use ($data) {
                $data = $this->fillProductDescription($data);
                $item = $this->invoice_item->create($data);
                $this->syncStockForItem($item, 'invoice');

                return $item;
            });
        } catch (ValidationException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        $invoice_item = $this->invoice_item->with('product')->find($id);
        if (! $invoice_item) {
            return null;
        }

        return $resource ? new InvoiceItemResource($invoice_item) : $invoice_item;
    }

    public function update($id, $data)
    {
        try {
            return DB::transaction(function () use ($id, $data) {
                $invoice_item = $this->find($id);
                if (! $invoice_item) {
                    return false;
                }
                $data = $this->fillProductDescription($data, $invoice_item);
                $updated = $invoice_item->update($data);
                if ($updated) {
                    $this->syncStockForItem($invoice_item, 'invoice');
                }

                return $updated;
            });
        } catch (ValidationException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        try {
            return DB::transaction(function () use ($id) {
                $invoice_item = $this->find($id);
                if (! $invoice_item) {
                    return false;
                }
                $deleted = $invoice_item->delete();
                if ($deleted) {
                    $this->syncStockForItem($invoice_item, 'invoice');
                }

                return $deleted;
            });
        } catch (ValidationException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            return false;
        }
    }
}
