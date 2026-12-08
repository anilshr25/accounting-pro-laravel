<?php

namespace App\Services\Tenant\Invoice;

use App\Http\Resources\Tenant\Invoice\InvoiceResource;
use App\Models\Tenant\Invoice\Invoice;
use App\Models\Tenant\Invoice\Item\InvoiceItem;
use App\Models\Tenant\Product\Product;
use App\Services\Tenant\Inventory\StockService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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

        $mitiFrom = $startYear.'-04-01';
        $mitiUpto = ($startYear + 1).'-03-31';
        $invoice = $this->invoice
            ->with('items.product')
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
            return DB::transaction(function () use ($data) {
                $items = $data['items'] ?? [];
                unset($data['items']);

                $invoice = $this->invoice->create($data);

                if (is_array($items)) {
                    $this->syncItems($invoice->id, $items);
                }

                $invoice->load('items');
                StockService::syncInvoice($invoice);

                return $invoice;
            });
        } catch (ValidationException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        // $id = IdHelper::decode($id);
        $invoice = $this->invoice->with(['items.product'])->find($id);
        if (! $invoice) {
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
                if (! $invoice) {
                    return false;
                }
                $items = $data['items'] ?? null;
                unset($data['items']);
                $updated = $invoice->update($data);
                if ($updated) {
                    if (is_array($items)) {
                        $this->syncItems($invoice->id, $items);
                    }
                    StockService::syncInvoice($invoice);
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
            // $id = IdHelper::decode($id);
            $invoice = $this->find($id);
            if (! $invoice) {
                return false;
            }
            StockService::deleteInvoice($invoice);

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

            if (! empty($item['product_id']) && empty($item['description'])) {
                $item['description'] = Product::find($item['product_id'])?->product_name;
            }

            $this->invoiceItem->create($item);
        }
    }

    public function dateWiseSummary($request, $limit = 25)
    {
        $type = strtolower((string) $request->input(
            'type',
            $request->input('filter', 'weekly')
        ));

        if (! in_array($type, ['weekly', 'monthly', 'yearly', 'custom'], true)) {
            $type = 'weekly';
        }

        $fiscalYear = $request->input('fiscal_year');

        $dateFrom = $request->filled('date_from')
            ? Carbon::parse($request->date_from)->toDateString()
            : null;

        $dateUpto = $request->filled('date_upto')
            ? Carbon::parse($request->date_upto)->toDateString()
            : null;

        $mitiFrom = $request->input('miti_from');
        $mitiUpto = $request->input('miti_upto');

        $typeMitiFrom = null;
        $typeMitiUpto = null;

        if ($type === 'weekly') {

            $today = Carbon::now('Asia/Kathmandu');

            $from = $today->copy()->startOfWeek(Carbon::SUNDAY);
            $upto = $today->copy()->endOfWeek(Carbon::SATURDAY);

            $typeMitiFrom = convertDate($from->toDateString(), 'bs');
            $typeMitiUpto = convertDate($upto->toDateString(), 'bs');

            $dateFrom = null;
            $dateUpto = null;
        } elseif ($type === 'monthly') {

            $todayMiti = convertDate(
                Carbon::now('Asia/Kathmandu')->toDateString(),
                'bs'
            );

            [$currentYear, $currentMonth] = array_map(
                'intval',
                explode('-', $todayMiti)
            );

            $year = (int) $request->input('year', $currentYear);
            $month = (int) $request->input('month', $currentMonth);

            if ($month < 1 || $month > 12) {
                return [
                    'message' => 'Invalid Nepali month. Month must be between 1 and 12.',
                ];
            }

            $typeMitiFrom = sprintf('%04d-%02d-01', $year, $month);

            $nextMonth = $month + 1;
            $nextYear = $year;

            if ($nextMonth > 12) {
                $nextMonth = 1;
                $nextYear++;
            }

            $typeMitiUpto = sprintf(
                '%04d-%02d-01',
                $nextYear,
                $nextMonth
            );
        } elseif ($type === 'yearly') {

            $fiscalYear = $fiscalYear ?: $this->currentFiscalYear();

            [$typeMitiFrom, $typeMitiUpto] = $this->fiscalYearRange(
                (string) $fiscalYear
            );
        }

        $applyFilters = function ($query) use (
            $type,
            $typeMitiFrom,
            $typeMitiUpto,
            $mitiFrom,
            $mitiUpto,
            $dateFrom,
            $dateUpto
        ) {

            if ($typeMitiFrom) {
                $query->where('invoice_miti', '>=', $typeMitiFrom);
            }

            if ($typeMitiUpto) {
                if ($type === 'monthly') {
                    $query->where('invoice_miti', '<', $typeMitiUpto);
                } else {
                    $query->where('invoice_miti', '<=', $typeMitiUpto);
                }
            }

            if ($mitiFrom) {
                $query->where('invoice_miti', '>=', $mitiFrom);
            }

            if ($mitiUpto) {
                $query->where('invoice_miti', '<=', $mitiUpto);
            }

            if ($dateFrom) {
                $query->whereDate('invoice_date', '>=', $dateFrom);
            }

            if ($dateUpto) {
                $query->whereDate('invoice_date', '<=', $dateUpto);
            }

            return $query;
        };

        $summaryQuery = $this->invoice->newQuery();

        $applyFilters($summaryQuery);

        $periodSummary = $summaryQuery
            ->selectRaw('
            COUNT(*) as invoice_count,
            COALESCE(SUM(sub_total), 0) as sub_total,
            COALESCE(SUM(total), 0) as total
        ')
            ->first();

        $summary = [
            'invoice_count' => (int) $periodSummary->invoice_count,

            'sub_total' => number_format(
                (float) $periodSummary->sub_total,
                2,
                '.',
                ''
            ),

            'total_amount' => number_format(
                (float) $periodSummary->total,
                2,
                '.',
                ''
            ),
        ];

        $datesQuery = $this->invoice->newQuery()
            ->selectRaw('DATE(invoice_date) as invoice_date_only');

        $applyFilters($datesQuery);

        $datesQuery
            ->whereNotNull('invoice_date')
            ->groupBy('invoice_date_only')
            ->orderByDesc('invoice_date_only');

        $perPage = (int) $request->input('limit', $limit);

        if ($perPage <= 0) {
            $perPage = max(
                (clone $datesQuery)->toBase()->getCountForPagination(),
                1
            );
        }

        $datesPaginator = $datesQuery->paginate($perPage);

        $dates = collect($datesPaginator->items())
            ->pluck('invoice_date_only')
            ->toArray();

        $invoiceQuery = $this->invoice->newQuery()
            ->with('items');

        $applyFilters($invoiceQuery);

        $invoices = $invoiceQuery
            ->whereIn(DB::raw('DATE(invoice_date)'), $dates)
            ->orderByDesc('invoice_date')
            ->get()
            ->map(function ($item) {

                $item->invoice_date_only = Carbon::parse(
                    $item->invoice_date
                )->format('Y-m-d');

                return $item;
            })
            ->groupBy('invoice_date_only');

        $data = $invoices->map(function ($group, $date) {

            $firstInvoice = $group->first();

            return [
                'invoice_date' => $date,

                'formatted_invoice_date' => Carbon::parse($date)
                    ->format('d M Y'),

                'invoice_miti' => $firstInvoice->invoice_miti,

                'invoice_count' => $group->count(),

                'sub_total' => number_format(
                    $group->sum('sub_total'),
                    2,
                    '.',
                    ''
                ),

                'total' => number_format(
                    $group->sum('total'),
                    2,
                    '.',
                    ''
                ),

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
            'summary' => $summary,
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

    protected function mitiRangeForType(string $type): array
    {
        $today = Carbon::today();

        switch ($type) {

            case 'daily':

                $from = $today->copy();
                $upto = $today->copy();

                break;

            case 'weekly':

                $from = $today->copy()->subDays(6);
                $upto = $today->copy();

                break;

            case 'monthly':

                $from = $today->copy()->startOfMonth();
                $upto = $today->copy();

                break;

            default:

                $from = $today->copy();
                $upto = $today->copy();

                break;
        }

        return [
            convertDate($from->toDateString(), 'bs'),
            convertDate($upto->toDateString(), 'bs'),
        ];
    }

    protected function fiscalYearRange(string $fiscalYear): array
    {
        $startYear = (int) preg_split('/[\/-]/', $fiscalYear)[0];

        return [$startYear.'-04-01', ($startYear + 1).'-03-31'];
    }

    protected function currentFiscalYear(): string
    {
        $today = Carbon::now('Asia/Kathmandu');
        $year = (int) now()->format('Y');
        $month = (int) now()->format('n');
        $miti = convertDate(now()->toDateString(), 'bs');

        if ($miti) {
            [$year, $month] = array_map('intval', explode('-', $miti));
        }

        $startYear = $month >= 4 ? $year : $year - 1;

        return $startYear.'/'.substr((string) ($startYear + 1), -2);
    }
}
