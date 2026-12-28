<?php

namespace App\Services\Tenant\Daybook;

use App\Http\Resources\Tenant\Daybook\DaybookResource;
use App\Models\Tenant\Daybook\Daybook;
use App\Repositories\DaybookReportRepository;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DaybookService
{
    public function __construct(private Daybook $daybook, private DaybookReportRepository $reports) {}

    public function paginate(Request $request, int $limit = 25)
    {
        $date = Carbon::parse($request->date)->toDateString();
        $summary = $this->reports->daily($date, $request->integer('limit', $limit), $request->integer('page', 1));
        $daybooks = $summary['entries'];
        unset($summary['entries']);
        $summary['grossSales'] = $summary['cashSales'] + $summary['fonepaySales'] + $summary['cardpaySales']
            + $summary['creditSales'] + $summary['customerCheques'];
        $summary['totalProfit'] = $summary['grossSales'] - $summary['salesReturns'];
        $summary['closingBalance'] ??= $summary['openingBalance'] + $summary['totalProfit'];

        return response()->json([
            'date' => $date,
            'shift' => 'all',
            'summary' => $summary,
            'data' => DaybookResource::collection($daybooks),
            'pagination' => [
                'current_page' => $daybooks->currentPage(),
                'last_page' => $daybooks->lastPage(),
                'per_page' => $daybooks->perPage(),
                'total' => $daybooks->total(),
            ],
        ]);
    }

    public function store($data)
    {
        try {
            return $this->daybook->create($data);
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function find($id, $resource = false)
    {
        $daybook = $this->daybook->find($id);
        if (! $daybook) {
            return null;
        }

        return $resource ? new DaybookResource($daybook) : $daybook;
    }

    public function update($id, $data)
    {
        try {
            $daybook = $this->find($id);
            if (! $daybook) {
                return false;
            }

            return $daybook->update($data);
        } catch (\Exception $ex) {
            return false;
        }
    }

    public function delete($id)
    {
        try {
            $daybook = $this->find($id);
            if (! $daybook) {
                return false;
            }

            return $daybook->delete();
        } catch (\Exception $ex) {
            return false;
        }
    }
}
