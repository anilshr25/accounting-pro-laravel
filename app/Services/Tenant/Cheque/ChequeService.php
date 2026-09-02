<?php

namespace App\Services\Tenant\Cheque;

use App\Http\Resources\Tenant\Cheque\ChequeResource;
use App\Models\Tenant\Cheque\Cheque;
use App\Repositories\PaymentPostingRepository;
use App\Services\Tenant\Ledger\PartyPostingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ChequeService
{
    protected $cheque;

    public function __construct(Cheque $cheque, private readonly PaymentPostingRepository $posting, private readonly PartyPostingService $ledger)
    {
        $this->cheque = $cheque;
    }

    public function paginate($request, $limit = 25)
    {
        $fiscalYear = $request->input('fiscal_year');

        [$startYear] = explode('/', $fiscalYear);

        $mitiFrom = $startYear.'-04-01';
        $mitiUpto = ($startYear + 1).'-03-31';

        $bankAccountIds = [];
        if ($request->filled('bank_account_ids')) {
            $bankAccountIds = json_decode($request->bank_account_ids, true);
            if (!is_array($bankAccountIds)) {
                $bankAccountIds = [];
            }
        }
        $query = $this->cheque
            ->whereBetween('miti', [$mitiFrom, $mitiUpto])
            ->when(!empty($bankAccountIds), function ($q) use ($bankAccountIds) {
                $q->whereIn('bank_account_id', $bankAccountIds);
            })
            ->when($request->filled('party_type'), fn($q) => $q->where('party_type', $request->party_type))
            ->when($request->filled('party_id'), fn($q) => $q->where('party_id', $request->party_id))
            ->when($request->filled('type'), fn($q) => $q->where('type', $request->type))
            ->when($request->filled('cheque_number'), fn($q) => $q->where('cheque_number', 'like', "%{$request->cheque_number}%"))
            ->when($request->filled('amount'), fn($q) => $q->where('amount', $request->amount))
            ->when(
                $request->filled('date_from'),
                fn ($q) => $q->whereDate('date', '>=', $request->date_from)
            )
            ->when(
                $request->filled('date_upto'),
                fn ($q) => $q->whereDate('date', '<=', $request->date_upto)
            )
            ->when(
                $request->filled('miti_from'),
                fn ($q) => $q->where('miti', '>=', $request->miti_from)
            )
            ->when(
                $request->filled('miti_upto'),
                fn ($q) => $q->where('miti', '<=', $request->miti_upto)
            )
            ->when(
                !$request->filled('date_from') &&
                    !$request->filled('date_upto') &&
                    !$request->filled('miti_from') &&
                    !$request->filled('miti_upto'),
                fn($q) => $q->whereDate('date', '<=', Carbon::today())
            )
            ->when($request->filled('status'), fn($q) => $q->where('status', $request->status))
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = $request->search;

                $q->where(function ($query) use ($search) {
                    $query->whereHasMorph(
                        'party',
                        ['supplier', 'customer'],
                        function ($partyQuery) use ($search) {
                            $partyQuery->where(
                                'name',
                                'like',
                                "%{$search}%"
                            );
                        }
                    )
                        ->orWhere(
                            'cheque_number',
                            'like',
                            "%{$search}%"
                        )
                        ->orWhere(
                            'type',
                            'like',
                            "%{$search}%"
                        )
                        ->orWhere(
                            'status',
                            'like',
                            "%{$search}%"
                        );

                    if (is_numeric($search)) {
                        $query->orWhere('amount', $search);
                    }
                });
            });

        $summaryQuery = clone $query;

        $bankAccountIds = $request->filled('bank_account_id')
            ? (
                is_array($request->bank_account_id)
                ? $request->bank_account_id
                : [$request->bank_account_id]
            )
            : [];

        $summaryCheques = $summaryQuery->get();

        $summary = [
            'cheque_count' => $request->filled('status')
                ? $summaryCheques->where('status', $request->status)->count()
                : $summaryCheques->count(),

            'cleared_amount' => round(
                $summaryCheques
                    ->where('status', 'cleared')
                    ->sum('amount'),
                2
            ),

            'pending_amount' => round(
                $summaryCheques
                    ->where('status', 'pending')
                    ->sum('amount'),
                2
            ),

            'cancelled_amount' => round(
                $summaryCheques
                    ->where('status', 'cancelled')
                    ->sum('amount'),
                2
            ),

            'total_amount' => round(
                $summaryCheques->sum('amount'),
                2
            ),
        ];

        $query->when(
            $request->filled('status'),
            fn ($q) => $q->where('status', $request->status)
        );

        if ($request->status === 'pending') {
            $query->orderBy('date', 'ASC');
        } else {
            $query->orderBy('date', 'DESC');
        }

        $cheques = $query->paginate($request->limit ?? $limit);

        return [
            'summary' => $summary,
            'data' => ChequeResource::collection($cheques),
            'links' => [
                'first' => $cheques->url(1),
                'last' => $cheques->url($cheques->lastPage()),
                'prev' => $cheques->previousPageUrl(),
                'next' => $cheques->nextPageUrl(),
            ],
            'meta' => [
                'current_page' => $cheques->currentPage(),
                'from' => $cheques->firstItem(),
                'last_page' => $cheques->lastPage(),
                'per_page' => $cheques->perPage(),
                'to' => $cheques->lastItem(),
                'total' => $cheques->total(),
            ],
        ];
    }

    public function store($data)
    {
        return DB::transaction(function () use ($data) {
            $party = $this->posting->lockParty($data['type'], $data['party_id']);
            $cheque = $this->posting->saveCheque($data, $party);
            if ($cheque->status === 'cancelled') {
                $this->posting->cancel($cheque);
            } else {
                $this->ledger->append($cheque);
            }

            return $cheque;
        }, 3);
    }

    public function find($id, $resource = false)
    {
        $cheque = $this->cheque->find($id);
        if (! $cheque) {
            return null;
        }

        return $resource ? new ChequeResource($cheque) : $cheque;
    }

    public function update($id, $data)
    {
        return DB::transaction(function () use ($id, $data) {
            $cheque = $this->posting->lockCheque($id);
            $oldType = $cheque->party_type;
            $oldId = $cheque->party_id;
            $date = $cheque->date->toDateString();
            $this->posting->lockParty($oldType, $oldId);
            $party = $this->posting->lockParty($data['type'] ?? $oldType, $data['party_id'] ?? $oldId);
            $this->posting->saveCheque($data, $party, $cheque);
            if ($cheque->status === 'cancelled') {
                $this->posting->cancel($cheque);
            } else {
                $this->ledger->post($cheque, 0);
            }
            if ($oldType !== $cheque->party_type || $oldId != $cheque->party_id) {
                $this->ledger->rebuild($oldType, $oldId, $date);
                $date = $cheque->date->toDateString();
            }
            $this->ledger->rebuild($cheque->party_type, $cheque->party_id, min($date, $cheque->date->toDateString()));

            return true;
        }, 3);
    }

    public function chequeClear($id, $data)
    {
        return $this->update($id, $data);
    }

    public function chequeCancel($id, $data)
    {
        return $this->update($id, $data);
    }

    public function delete($id)
    {
        return DB::transaction(function () use ($id) {
            $cheque = $this->posting->lockCheque($id);
            $this->posting->lockParty($cheque->party_type, $cheque->party_id);
            $this->posting->remove($cheque);
            $this->ledger->rebuild($cheque->party_type, $cheque->party_id, $cheque->date->toDateString());

            return true;
        }, 3);
    }
}
