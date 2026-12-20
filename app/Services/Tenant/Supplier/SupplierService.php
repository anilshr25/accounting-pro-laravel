<?php

namespace App\Services\Tenant\Supplier;

use App\Http\Resources\Tenant\Supplier\SupplierResource;
use App\Models\Tenant\Ledger\Ledger;
use App\Models\Tenant\Supplier\Supplier;
use Illuminate\Http\Request;

class SupplierService
{
    protected $supplier;

    public function __construct(Supplier $supplier)
    {
        $this->supplier = $supplier;
    }

    protected function resolveFiscalYear($request)
    {
        $fiscalYear = $request->input('fiscal_year');

        if (! $fiscalYear) {
            $todayMiti = now()->format('Y-m-d');

            $year = (int) substr($todayMiti, 0, 4);
            $month = (int) substr($todayMiti, 5, 2);

            if ($month >= 4) {
                $fiscalYear = $year.'/'.substr($year + 1, -2);
            } else {
                $fiscalYear = ($year - 1).'/'.substr($year, -2);
            }
        }

        [$startYear] = explode('/', $fiscalYear);
        $startYear = (int) trim($startYear);

        return [
            'fiscal_year' => $fiscalYear,
            'start_year' => $startYear,
            'miti_from' => "{$startYear}-04-01",
            'miti_upto' => ($startYear + 1).'-03-31',
        ];
    }

    protected function applyFilters($query, $request)
    {
        $supplierIds = $this->resolveSupplierIds($request);

        return $query
            ->when($supplierIds !== [], function ($query) use ($supplierIds) {
                $query->whereIn('id', $supplierIds);
            })
            ->when($request->filled('search'), function ($query) use ($request) {
                $query->where(function ($sub) use ($request) {
                    $info = $request->search;
                    $sub->where('name', 'like', "%{$info}%")
                        ->orWhere('email', 'like', "%{$info}%")
                        ->orWhere('phone', 'like', "%{$info}%")
                        ->orWhere('address', 'like', "%{$info}%")
                        ->orWhere('pan', 'like', "%{$info}%");
                });
            })
            ->when($request->filled('address'), function ($query) use ($request) {
                $query->where('address', 'like', "%{$request->address}%");
            })
            ->when($request->filled('pan'), function ($query) use ($request) {
                $query->where('pan', 'like', "%{$request->pan}%");
            });
    }

    protected function resolveSupplierIds($request): array
    {
        $ids = $request->input('supplier_ids');

        if (is_string($ids)) {
            $ids = explode(',', $ids);
        }

        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_filter(array_map('intval', $ids), fn ($id) => $id > 0));
    }

    protected function attachFiscalBalances($suppliers, $mitiFrom, $mitiUpto)
    {
        $suppliers->getCollection()->transform(function ($supplier) use ($mitiFrom, $mitiUpto) {
            $this->fillFiscalBalances($supplier, $mitiFrom, $mitiUpto);

            return $supplier;
        });

        return $suppliers;
    }

    protected function fillFiscalBalances($supplier, $mitiFrom, $mitiUpto)
    {
        $openingLedger = Ledger::query()
            ->where('party_type', 'supplier')
            ->where('party_id', $supplier->id)
            ->whereNull('deleted_at')
            ->where('miti', '<', $mitiFrom)
            ->orderByDesc('miti')
            ->orderByDesc('id')
            ->first();

        $openingBalance = $openingLedger
            ? (float) $openingLedger->balance
            : (float) ($supplier->opening_balance ?? 0);

        $closingLedger = Ledger::query()
            ->where('party_type', 'supplier')
            ->where('party_id', $supplier->id)
            ->whereNull('deleted_at')
            ->whereBetween('miti', [$mitiFrom, $mitiUpto])
            ->orderByDesc('miti')
            ->orderByDesc('id')
            ->first();

        $closingBalance = $closingLedger
            ? (float) $closingLedger->balance
            : $openingBalance;

        $supplier->fiscal_opening_balance = number_format($openingBalance, 2, '.', '');
        $supplier->fiscal_closing_balance = number_format($closingBalance, 2, '.', '');

        return $supplier;
    }

    public function paginate($request, $limit = 25)
    {
        $fy = $this->resolveFiscalYear($request);
        $query = $this->applyFilters($this->supplier->query(), $request);
        $perPage = $request->integer('limit', $limit);

        if ($perPage === 0) {
            $total = (clone $query)->count();
            $suppliers = $query->paginate(max(1, $total), ['*'], 'page', 1);
        } else {
            $suppliers = $query->paginate(max(1, $perPage));
        }

        $this->attachFiscalBalances($suppliers, $fy['miti_from'], $fy['miti_upto']);

        return SupplierResource::collection($suppliers);
    }

    public function search($request, $limit = 10)
    {
        $supplier = $this->supplier
            ->when($request->filled('info'), function ($query) use ($request) {
                $query->where(function ($sub) use ($request) {
                    $info = $request->info;
                    $sub->where('name', 'like', "%{$info}%")
                        ->orWhere('email', 'like', "%{$info}%")
                        ->orWhere('phone', 'like', "%{$info}%");
                });
            })
            ->orderBy('id', 'DESC')
            ->limit($limit)
            ->get();

        return SupplierResource::collection($supplier);
    }

    public function exportCollection($request)
    {
        $fy = $this->resolveFiscalYear($request);
        $suppliers = $this->applyFilters($this->supplier->query(), $request)
            ->orderBy('name')
            ->get();

        $suppliers->transform(function ($supplier) use ($fy) {
            $this->fillFiscalBalances($supplier, $fy['miti_from'], $fy['miti_upto']);

            return $supplier;
        });

        return $suppliers;
    }

    public function store($data)
    {
        try {
            return $this->supplier->create($data);
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false, $fiscalYear = null)
    {
        $supplier = $this->supplier->find($id);

        if (! $supplier) {
            return null;
        }

        if ($resource) {
            $request = new Request(['fiscal_year' => $fiscalYear]);
            $fy = $this->resolveFiscalYear($request);
            $this->fillFiscalBalances($supplier, $fy['miti_from'], $fy['miti_upto']);
        }

        return $resource
            ? new SupplierResource($supplier)
            : $supplier;
    }

    public function update($id, $data)
    {
        try {
            $supplier = $this->find($id);
            if (! $supplier) {
                return false;
            }

            return $supplier->update($data);
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        try {
            $supplier = $this->find($id);
            if (! $supplier) {
                return false;
            }

            return $supplier->delete();
        } catch (\Exception $ex) {
            return false;
        }
    }
}
