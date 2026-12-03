<?php

namespace App\Services\Tenant\Invoice;

use App\Models\Tenant\Invoice\Invoice;
use App\Models\Tenant\Invoice\Item\InvoiceItem;
use App\Http\Resources\Tenant\Invoice\InvoiceResource;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
// use App\Helpers\IdHelper;

class InvoiceService
{
    protected $invoice;
    protected $invoiceItem;

    public function __construct(Invoice $invoice, InvoiceItem $invoiceItem)
    {
        $this->invoice = $invoice;
        $this->invoiceItem = $invoiceItem;
    }
    public function paginate($request, $limit = 25)
    {
        $fiscalYear = $request->input('fiscal_year');

        [$startYear] = explode('/', $fiscalYear);

        $mitiFrom = $startYear . '-04-01';
        $mitiUpto = ($startYear + 1) . '-03-31';
        $invoice = $this->invoice
            ->with('items')
            ->whereBetween('invoice_miti', [$mitiFrom, $mitiUpto])
            ->when($request->filled('customer_id'), function ($query) use ($request) {
                $query->where('customer_id', $request->customer_id);
            })
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {

                    $q->orWhere('payment_type', 'like', "%{$search}%")
                        ->orWhere('status', 'like', "%{$search}%")
                        ->orWhere('shift', 'like', "%{$search}%");

                    if (is_numeric($search)) {
                        $q->orWhere('total', $search)
                            ->orWhere('sub_total', $search);
                    }

                    $q->orWhereHas('customer', function ($customer) use ($search) {
                        $customer->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    });

                    $q->orWhereHas('items', function ($item) use ($search) {
                        $item->where('description', 'like', "%{$search}%");

                        if (is_numeric($search)) {
                            $item->orWhere('quantity', $search)
                                ->orWhere('rate', $search)
                                ->orWhere('amount', $search);
                        }
                    });
                });
            })
            ->when($request->filled('date_from'), function ($query) use ($request) {
                $query->whereDate('invoice_date', '>=', $request->date_from);
            })
            ->when($request->filled('date_upto'), function ($query) use ($request) {
                $query->whereDate('invoice_date', '<=', $request->date_upto);
            })
            ->when($request->filled('miti_from'), function ($query) use ($request) {
                $query->where('invoice_miti', '>=', $request->miti_from);
            })
            ->when($request->filled('miti_upto'), function ($query) use ($request) {
                $query->where('invoice_miti', '<=', $request->miti_upto);
            })
            ->when($request->filled('payment_type'), function ($query) use ($request) {
                $query->where('payment_type', $request->payment_type);
            })
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->where('status', $request->status);
            })
            ->when($request->filled('shift'), function ($query) use ($request) {
                $query->where('shift', $request->shift);
            })
            ->when($request->filled('sale_return'), function ($query) use ($request) {
                $query->where('sale_return', $request->sale_return);
            })
            ->orderBy('invoice_date', 'DESC')
            ->paginate($request->limit ?? $limit);
        return InvoiceResource::collection($invoice);
    }

    public function store($data)
    {
        try {
            $invoice = $this->invoice->create($data);

            if (isset($data['items']) && is_array($data['items'])) {
                $invoice->items()->createMany($data['items']);
            }

            $invoice->load('items');

            return $invoice;
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        // $id = IdHelper::decode($id);
        $invoice = $this->invoice->with(['items'])->find($id);
        if (!$invoice) {
            return null;
        }
        return $resource ? new InvoiceResource($invoice) : $invoice;
    }

    public function update($id, $data)
    {
        try {
            return DB::transaction(function () use ($id, $data) {
                // $id = IdHelper::decode($id);
                $invoice = $this->find($id);
                if (!$invoice) {
                    return false;
                }
                $items = $data['items'] ?? [];
                unset($data['items']);
                $updated = $invoice->update($data);
                if ($updated) {
                    if (is_array($items)) {
                        $this->syncItems($invoice->id, $items);
                    }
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
            // $id = IdHelper::decode($id);
            $invoice = $this->find($id);
            if (!$invoice) {
                return false;
            }
            return $invoice->delete();
        } catch (\Exception $ex) {
            return false;
        }
    }

    protected function syncItems($invoiceId, array $items)
    {
        // $invoiceId = IdHelper::decode($invoiceId);
        $this->invoiceItem->newQuery()
            ->where('invoice_id', $invoiceId)
            ->delete();

        if (empty($items)) {
            return;
        }

        foreach ($items as $item) {
            $item['invoice_id'] = $invoiceId;
            $this->invoiceItem->create($item);
        }
    }

    public function dateWiseSummary($request, $limit = 25)
    {
        $type = strtolower((string) $request->input('type', $request->input('filter', 'yearly')));

        if (! in_array($type, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
            $type = 'yearly';
        }

        [$typeDateFrom, $typeDateUpto] = $this->dateRangeForType($type);

        $fiscalYear = $request->input('fiscal_year');
        $hasDateRange = $request->filled('date_from') || $request->filled('date_upto');
        $hasMitiRange = $request->filled('miti_from') || $request->filled('miti_upto');

        $dateFrom = null;
        $dateUpto = null;
        $mitiFrom = null;
        $mitiUpto = null;

        $datesQuery = $this->invoice
            ->selectRaw('DATE(invoice_date) as invoice_date_only');

        if ($hasDateRange || $hasMitiRange) {
            if ($request->filled('date_from')) {
                $dateFrom = Carbon::parse($request->date_from)->toDateString();
                $datesQuery->whereDate('invoice_date', '>=', $dateFrom);
            }

            if ($request->filled('date_upto')) {
                $dateUpto = Carbon::parse($request->date_upto)->toDateString();
                $datesQuery->whereDate('invoice_date', '<=', $dateUpto);
            }

            if ($request->filled('miti_from')) {
                $mitiFrom = (string) $request->miti_from;
                $datesQuery->where('invoice_miti', '>=', $mitiFrom);
            }

            if ($request->filled('miti_upto')) {
                $mitiUpto = (string) $request->miti_upto;
                $datesQuery->where('invoice_miti', '<=', $mitiUpto);
            }
        } elseif ($fiscalYear || $type === 'yearly') {
            $fiscalYear = $fiscalYear ?: $this->currentFiscalYear();
            [$mitiFrom, $mitiUpto] = $this->fiscalYearRange((string) $fiscalYear);
            $datesQuery->whereBetween('invoice_miti', [$mitiFrom, $mitiUpto]);
        } else {
            $dateFrom = $typeDateFrom;
            $dateUpto = $typeDateUpto;
            $datesQuery
                ->whereDate('invoice_date', '>=', $dateFrom)
                ->whereDate('invoice_date', '<=', $dateUpto);
        }

        $datesQuery
            ->groupBy('invoice_date_only')
            ->orderByDesc('invoice_date_only');

        $perPage = (int) $request->input('limit', $limit);

        if ($perPage <= 0) {
            $perPage = max((clone $datesQuery)->toBase()->getCountForPagination(), 1);
        }

        $datesPaginator = $datesQuery->paginate($perPage);

        $dates = collect($datesPaginator->items())
            ->pluck('invoice_date_only')
            ->toArray();

        $invoices = $this->invoice
            ->with('items')
            ->whereIn(DB::raw('DATE(invoice_date)'), $dates)
            ->orderByDesc('invoice_date')
            ->get()
            ->map(function ($item) {
                $item->invoice_date_only = Carbon::parse($item->invoice_date)->format('Y-m-d');

                return $item;
            })
            ->groupBy('invoice_date_only');

        $data = $invoices->map(function ($group, $date) {
            return [
                'invoice_date' => $date,
                'formatted_invoice_date' => Carbon::parse($date)->format('d M Y'),
                'invoice_miti' => Carbon::parse($group->first()->invoice_miti)->format('Y-m-d'),
                'invoice_count' => $group->count(),
                'sub_total' => number_format($group->sum('sub_total'), 2, '.', ''),
                'total' => number_format($group->sum('total'), 2, '.', ''),
                'invoices' => InvoiceResource::collection($group)->resolve(),
            ];
        })->values();

        return [
            'filter_type' => $type,
            'fiscal_year' => $fiscalYear,
            'date_from' => $dateFrom,
            'date_upto' => $dateUpto,
            'miti_from' => $mitiFrom,
            'miti_upto' => $mitiUpto,
            'data' => $data,
            'links' => [
                'first' => $datesPaginator->url(1),
                'last' => $datesPaginator->url($datesPaginator->lastPage()),
                'prev' => $datesPaginator->previousPageUrl(),
                'next' => $datesPaginator->nextPageUrl(),
            ],
            'meta' => [
                'current_page' => $datesPaginator->currentPage(),
                'from' => $datesPaginator->firstItem(),
                'last_page' => $datesPaginator->lastPage(),
                'links' => $datesPaginator->linkCollection(),
                'path' => $datesPaginator->path(),
                'per_page' => $datesPaginator->perPage(),
                'to' => $datesPaginator->lastItem(),
                'total' => $datesPaginator->total(),
            ],
        ];
    }

    protected function dateRangeForType(string $type): array
    {
        $today = Carbon::today();

        return match ($type) {
            'weekly' => [$today->copy()->subDays(6)->toDateString(), $today->toDateString()],
            'monthly' => [$today->copy()->subMonthNoOverflow()->toDateString(), $today->toDateString()],
            'yearly' => [$today->copy()->subYear()->toDateString(), $today->toDateString()],
            default => [$today->toDateString(), $today->toDateString()],
        };
    }

    protected function fiscalYearRange(string $fiscalYear): array
    {
        $startYear = (int) preg_split('/[\/-]/', $fiscalYear)[0];

        return [$startYear . '-04-01', ($startYear + 1) . '-03-31'];
    }

    protected function currentFiscalYear(): string
    {
        $year = (int) now()->format('Y');
        $month = (int) now()->format('n');
        $miti = convertDate(now()->toDateString(), 'bs');

        if ($miti) {
            [$year, $month] = array_map('intval', explode('-', $miti));
        }

        $startYear = $month >= 4 ? $year : $year - 1;

        return $startYear . '/' . substr((string) ($startYear + 1), -2);
    }
}
