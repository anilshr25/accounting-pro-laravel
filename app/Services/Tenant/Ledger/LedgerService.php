<?php

namespace App\Services\Tenant\Ledger;

use App\Http\Resources\Tenant\Ledger\LedgerResource;
use App\Models\Tenant\Customer\Customer;
use App\Models\Tenant\Ledger\Ledger;
use App\Models\Tenant\Supplier\Supplier;
use App\Repositories\LedgerReportRepository;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;

class LedgerService
{
    protected $ledger;

    public function __construct(Ledger $ledger, private readonly LedgerReportRepository $reports)
    {
        $this->ledger = $ledger;
    }

    public static function deleteByReference(string $referenceType, int $referenceId): void
    {
        Ledger::withTrashed()
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->delete();
    }

    public function paginate($request, $limit = 25)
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

        $mitiFrom = $startYear.'-04-01';
        $mitiUpto = ((int) $startYear + 1).'-03-31';

        $openingBalance = 0;

        if ($request->filled('party_type') && $request->filled('party_id')) {
            $openingBalance = $this->ledger
                ->where('party_type', $request->party_type)
                ->where('party_id', $request->party_id)
                ->whereNull('deleted_at')
                ->where('miti', '<', $mitiFrom)
                ->latest('miti')
                ->latest('id')
                ->value('balance');

            if (is_null($openingBalance)) {

                if ($request->party_type === 'supplier') {
                    $openingBalance = Supplier::find($request->party_id)?->opening_balance ?? 0;
                } else {
                    $openingBalance = Customer::find($request->party_id)?->credit_balance ?? 0;
                }
            }
        }
        $ledgers = $this->ledger
            ->with(['party', 'reference'])
            ->whereNull('deleted_at')
            ->whereBetween('miti', [$mitiFrom, $mitiUpto])

            ->when($request->filled('search'), function ($query) use ($request) {

                $search = $request->search;

                $query->where(function ($q) use ($search) {

                    $q->orWhere('remarks', 'like', "%{$search}%")
                        ->orWhere('reference_type', 'like', "%{$search}%");

                    if (is_numeric($search)) {
                        $q->orWhere('debit', $search)
                            ->orWhere('credit', $search)
                            ->orWhere('balance', $search);
                    }

                    $q->orWhereHasMorph(
                        'party',
                        ['supplier', 'customer'],
                        function ($party) use ($search) {
                            $party->where('name', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%")
                                ->orWhere('phone', 'like', "%{$search}%");
                        }
                    );
                });
            })
            ->tap(fn ($query) => $this->reports->filterDates($query, $request))
            ->when(
                $request->filled('miti'),
                fn ($q) => $q->whereDate('miti', $request->miti)
            )
            ->when($request->filled('miti_from'), function ($query) use ($request) {
                $query->where('miti', '>=', $request->miti_from);
            })
            ->when($request->filled('miti_upto'), function ($query) use ($request) {
                $query->where('miti', '<=', $request->miti_upto);
            })
            ->when(
                $request->filled('party_type'),
                fn ($q) => $q->where('party_type', $request->party_type)
            )
            ->when(
                $request->filled('party_id'),
                fn ($q) => $q->where('party_id', $request->party_id)
            )
            ->when(
                $request->filled('remarks'),
                fn ($q) => $q->where('remarks', 'like', "%{$request->remarks}%")
            )
            ->when(
                $request->filled('invoice_number'),
                fn ($q) => $q->where('invoice_number', $request->invoice_number)
            )
            ->when(
                $request->filled('amount'),
                fn ($q) => $q->where(function ($query) use ($request) {
                    $amount = $request->amount;
                    $query->where('debit', $amount)
                        ->orWhere('credit', $amount);
                })
            )
            ->when(
                $request->filled('party_info'),
                fn ($q) => $q->whereHasMorph('party', ['supplier', 'customer'], function ($query, $type) use ($request) {
                    $info = $request->party_info;
                    $query->where('name', 'like', "%{$info}%")
                        ->orWhere('email', 'like', "%{$info}%");
                    if ($type === 'supplier') {
                        $query->orWhere('pan', 'like', "%{$info}%");
                    }
                })
            )
            ->when(
                $request->filled('reference_type'),
                fn ($q) => $q->where('reference_type', $request->reference_type)
            )
            ->when(
                $request->filled('reference_id'),
                fn ($q) => $q->where('reference_id', $request->reference_id)
            )
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($request->integer('limit', $limit));

        return [
            'fiscal_year' => $fiscalYear,
            'opening_balance' => $openingBalance,
            'data' => LedgerResource::collection($ledgers),
            'links' => [
                'first' => $ledgers->url(1),
                'last' => $ledgers->url($ledgers->lastPage()),
                'prev' => $ledgers->previousPageUrl(),
                'next' => $ledgers->nextPageUrl(),
            ],
            'meta' => [
                'current_page' => $ledgers->currentPage(),
                'from' => $ledgers->firstItem(),
                'last_page' => $ledgers->lastPage(),
                'per_page' => $ledgers->perPage(),
                'to' => $ledgers->lastItem(),
                'total' => $ledgers->total(),
            ],
        ];
    }

    public function store($data)
    {
        try {
            return $this->ledger->create($data);
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id)
    {
        return $this->ledger->withoutTrashed()->find($id);
    }

    public function update($id, $data)
    {
        try {
            $ledger = $this->find($id);
            if (! $ledger) {
                return false;
            }

            return $ledger->update($data);
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        try {
            $ledger = $this->find($id);
            if (! $ledger) {
                return false;
            }

            return $ledger->delete();
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function adjustBalances(string $partyType, int $partyId, ?string $dateFrom = null)
    {
        try {
            $openingBalance = $this->getOpeningBalance($partyType, $partyId);
            $query = Ledger::query()
                ->where('party_type', $partyType)
                ->where('party_id', $partyId)
                ->orderBy('date')
                ->orderBy('id');

            if ($dateFrom) {
                $query->whereDate('date', '>=', $dateFrom);
            }

            $ledgers = $query->get();

            if ($ledgers->isEmpty()) {
                return 0;
            }

            $previousBalance = null;
            if ($dateFrom) {
                $previousBalance = Ledger::query()
                    ->where('party_type', $partyType)
                    ->where('party_id', $partyId)
                    ->whereDate('date', '<', $dateFrom)
                    ->orderBy('date', 'DESC')
                    ->orderBy('id', 'DESC')
                    ->value('balance');
            }

            $currentBalance = $previousBalance ?? $openingBalance;
            $first = $previousBalance === null;
            $useOpening = $previousBalance === null && $openingBalance != 0;
            $updated = 0;

            foreach ($ledgers as $ledger) {
                $debit = (float) ($ledger->debit ?? 0);
                $credit = (float) ($ledger->credit ?? 0);

                if ($first && $useOpening) {
                    $currentBalance = $this->calculateBalance($partyType, $openingBalance, $debit, $credit);
                    $first = false;
                } else {
                    $currentBalance = $this->calculateBalance($partyType, $currentBalance, $debit, $credit);
                }
                if ($ledger->balance === null || round((float) $ledger->balance * 100) !== round($currentBalance * 100)) {
                    $ledger->update(['balance' => $currentBalance]);
                }
                $updated++;
            }

            return $updated;
        } catch (DeadlockException $ex) {
            throw $ex;
        } catch (\Exception $ex) {
            return false;
        }
    }

    public static function postPurchaseOrder($purchaseOrder)
    {
        DB::transaction(function () use ($purchaseOrder) {
            $partyType = 'supplier';
            $partyId = $purchaseOrder->supplier_id;

            $existing = Ledger::withTrashed()
                ->where('reference_type', 'purchase_order')
                ->where('reference_id', $purchaseOrder->id)
                ->first();

            if ($existing && $existing->trashed()) {
                return;
            }

            $lastBalanceQuery = Ledger::where('party_type', $partyType)
                ->where('party_id', $partyId);

            if ($existing) {
                $lastBalanceQuery->where('id', '!=', $existing->id);
            }

            $lastBalance = $lastBalanceQuery->latest('date')->latest('id')->value('balance');
            $openingBalance = $purchaseOrder->supplier?->opening_balance ?? 0;
            $baseBalance = $lastBalance ?? $openingBalance;
            $debit = $purchaseOrder->total ?? 0;
            $newBalance = $baseBalance + $debit;

            $data = [
                'date' => $purchaseOrder->order_date ?? $purchaseOrder->received_date,
                'miti' => $purchaseOrder->order_date_miti ?? $purchaseOrder->received_date_miti,
                'party_type' => $partyType,
                'party_id' => $partyId,
                'debit' => $debit,
                'credit' => 0,
                'reference_type' => 'purchase_order',
                'reference_id' => $purchaseOrder->id,
                'remarks' => 'Purchase Order',
                'balance' => $newBalance,
            ];

            if ($existing) {
                $existing->update($data);
            } else {
                $existing = Ledger::create($data);
            }

            self::recalculateLedger(
                $partyType,
                $partyId,
                $data['date']
            );
        });
    }

    public static function postPurchaseReturn($purchaseReturn)
    {
        DB::transaction(function () use ($purchaseReturn) {

            $purchaseReturn->load('supplier');

            $supplier = $purchaseReturn->supplier;

            if (! $supplier) {
                throw new \Exception('Supplier not found for Purchase Return');
            }

            $partyType = 'supplier';
            $partyId = $supplier->id;

            $existing = Ledger::withTrashed()
                ->where('reference_type', 'purchase_return')
                ->where('reference_id', $purchaseReturn->id)
                ->first();

            if ($existing && $existing->trashed()) {
                return;
            }

            $lastBalanceQuery = Ledger::where('party_type', $partyType)
                ->where('party_id', $partyId);

            if ($existing) {
                $lastBalanceQuery->where('id', '!=', $existing->id);
            }

            $lastBalance = $lastBalanceQuery
                ->latest('date')
                ->latest('id')
                ->value('balance');

            $openingBalance = $supplier->opening_balance ?? 0;
            $baseBalance = $lastBalance ?? $openingBalance;

            $credit = $purchaseReturn->total ?? 0;
            $newBalance = $baseBalance - $credit;

            $data = [
                'date' => $purchaseReturn->return_date,
                'miti' => $purchaseReturn->return_miti,
                'party_type' => $partyType,
                'party_id' => $partyId,
                'debit' => 0,
                'credit' => $credit,
                'reference_type' => 'purchase_return',
                'reference_id' => $purchaseReturn->id,
                'remarks' => 'Purchase Return',
                'balance' => $newBalance,
            ];

            if ($existing) {
                $existing->update($data);
            } else {
                $existing = Ledger::create($data);
            }

            self::recalculateLedger(
                $partyType,
                $partyId,
                $data['date']
            );
        });
    }

    public static function postInvoiceReturn($invoiceReturn)
    {
        DB::transaction(function () use ($invoiceReturn) {

            $invoiceReturn->load('customer');

            $customer = $invoiceReturn->customer;

            if (! $customer) {
                throw new \Exception('Customer not found for Invoice');
            }

            $partyType = 'customer';
            $partyId = $customer->id;

            $existing = Ledger::withTrashed()
                ->where('reference_type', 'invoice_return')
                ->where('reference_id', $invoiceReturn->id)
                ->first();

            if ($existing && $existing->trashed()) {
                return;
            }

            $lastBalanceQuery = Ledger::where('party_type', $partyType)
                ->where('party_id', $partyId);

            if ($existing) {
                $lastBalanceQuery->where('id', '!=', $existing->id);
            }

            $lastBalance = $lastBalanceQuery
                ->latest('date')
                ->latest('id')
                ->value('balance');

            $openingBalance = $customer->credit_balance ?? 0;
            $baseBalance = $lastBalance ?? $openingBalance;

            $debit = $invoiceReturn->total ?? 0;
            $newBalance = $baseBalance - $debit;

            $data = [
                'date' => $invoiceReturn->return_date,
                'miti' => $invoiceReturn->return_miti,
                'party_type' => $partyType,
                'party_id' => $partyId,
                'debit' => $debit,
                'credit' => 0,
                'reference_type' => 'invoice_return',
                'reference_id' => $invoiceReturn->id,
                'remarks' => 'Invoice Return',
                'balance' => $newBalance,
            ];

            if ($existing) {
                $existing->update($data);
            } else {
                $existing = Ledger::create($data);
            }

            self::recalculateLedger(
                $partyType,
                $partyId,
                $data['date']
            );
        });
    }

    public static function postCredit($credit)
    {
        DB::transaction(function () use ($credit) {
            $partyType = 'customer';
            $partyId = $credit->customer_id;

            if (! $partyId) {
                return;
            }

            $existing = Ledger::withTrashed()
                ->where('reference_type', 'credit')
                ->where('reference_id', $credit->id)
                ->first();

            if ($existing && $existing->trashed()) {
                return;
            }

            $lastBalanceQuery = Ledger::where('party_type', $partyType)
                ->where('party_id', $partyId);

            if ($existing) {
                $lastBalanceQuery->where('id', '!=', $existing->id);
            }

            $lastBalance = $lastBalanceQuery->latest('date')->latest('id')->value('balance');
            $openingBalance = $credit->customer?->credit_balance ?? 0;
            $baseBalance = $lastBalance ?? $openingBalance;
            $creditAmount = $credit->amount ?? 0;
            $newBalance = $baseBalance + $creditAmount;

            $data = [
                'date' => $credit->date,
                'miti' => $credit->miti,
                'party_type' => $partyType,
                'party_id' => $partyId,
                'debit' => 0,
                'credit' => $creditAmount,
                'reference_type' => 'credit',
                'reference_id' => $credit->id,
                'remarks' => 'Credit',
                'balance' => $newBalance,
            ];

            if ($existing) {
                $existing->update($data);
            } else {
                $existing = Ledger::create($data);
            }

            self::recalculateLedger(
                $partyType,
                $partyId,
                $data['date']
            );
        });
    }

    protected function getOpeningBalance(string $partyType, int $partyId): float
    {
        $ledger = new Ledger([
            'party_type' => $partyType,
            'party_id' => $partyId,
        ]);
        $party = $ledger->party;

        if (! $party) {
            return 0.0;
        }

        if ($partyType === 'supplier') {
            return (float) ($party->opening_balance ?? 0);
        }
        if ($partyType === 'customer') {
            return (float) ($party->credit_balance ?? 0);
        }

        return 0.0;
    }

    protected function calculateBalance(string $partyType, float $base, float $debit, float $credit): float
    {
        if ($partyType === 'supplier') {
            return $debit != 0 ? $base + $debit : $base - $credit;
        }

        if ($partyType === 'customer') {
            return $credit != 0 ? $base + $credit : $base - $debit;
        }

        return $base + ($credit - $debit);
    }

    public function getLedger($request)
    {
        return $this->ledger
            ->with(['party', 'reference'])
            ->whereNull('deleted_at')
            ->where('party_type', $request->party_type)
            ->where('party_id', $request->party_id)
            ->when(
                ! empty($request->date_from),
                fn ($q) => $q->whereDate('date', '>=', $request->date_from)
            )
            ->when(
                ! empty($request->date_to),
                fn ($q) => $q->whereDate('date', '<=', $request->date_to)
            )
            ->when(
                ! empty($request->miti_from),
                fn ($q) => $q->whereDate('miti', '>=', $request->miti_from)
            )
            ->when(
                ! empty($request->miti_to),
                fn ($q) => $q->whereDate('miti', '<=', $request->miti_to)
            )
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();
    }

    protected static function recalculateLedger(
        string $partyType,
        int $partyId,
        string $date
    ): void {
        app(self::class)->adjustBalances(
            $partyType,
            $partyId,
            $date
        );
    }
}
