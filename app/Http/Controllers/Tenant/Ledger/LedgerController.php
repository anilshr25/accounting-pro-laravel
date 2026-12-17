<?php

namespace App\Http\Controllers\Tenant\Ledger;

use App\Services\Tenant\Ledger\LedgerService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\URL;

class LedgerController extends Controller
{
    protected $ledger;

    public function __construct(LedgerService $ledger)
    {
        $this->ledger = $ledger;
    }

    public function index(Request $request)
    {
        return $this->ledger->paginate($request, 25);
    }

    public function exportPdf(Request $request)
    {
        if (! $request->filled('party_type') || ! $request->filled('party_id')) {
            return response()->json([
                'message' => 'party_type and party_id are required',
            ], 422);
        }

        $context = auth('owner')->check() ? 'owner' : 'user';
        $url = URL::temporarySignedRoute('ledger.pdf', now()->addMinutes(10), [
            'context' => $context,
            'actor' => auth($context)->id(),
            'business' => $request->session()->get('tenant_id'),
            'party' => $request->party_id,
            'party_type' => $request->party_type,
            'date_from' => $request->date_from,
            'date_to' => $request->date_to,
            'miti_from' => $request->miti_from,
            'miti_to' => $request->miti_to,
        ]);

        return response()->json([
            'message' => 'PDF URL generated successfully',
            'url' => $url,
        ]);
    }

    public function downloadPdf(Request $request, $partyId, $partyType)
    {
        $filters = [
            'party_id' => $partyId,
            'party_type' => $partyType,
            'date_from' => $request->query('date_from'),
            'date_to' => $request->query('date_to'),
            'miti_from' => $request->query('miti_from'),
            'miti_to' => $request->query('miti_to'),
        ];

        $ledgers = $this->ledger->getLedger((object) $filters);

        if ($ledgers->isEmpty()) {
            abort(404, 'No ledger data found');
        }

        $party = $ledgers->first()->party;

        $pdf = Pdf::loadView('pdf.ledger', [
            'ledgers' => $ledgers,
            'party' => $party,
            'partyType' => $partyType,
            'dateFrom' => $filters['date_from'],
            'dateTo' => $filters['date_to'],
            'mitiFrom' => $filters['miti_from'],
            'mitiTo' => $filters['miti_to'],
        ]);

        $fileName = 'ledger_'.$party->id.'_'.now()->format('Ymd_His').'.pdf';

        return $pdf->stream($fileName);
    }
}
