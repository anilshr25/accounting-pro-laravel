<?php

namespace App\Http\Controllers\Tenant\Supplier;

use App\Exports\Tenant\Supplier\SuppliersExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Supplier\SupplierRequest;
use App\Services\Tenant\Supplier\SupplierService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Maatwebsite\Excel\Facades\Excel;

class SupplierController extends Controller
{
    protected $supplier;

    public function __construct(SupplierService $supplier)
    {
        $this->supplier = $supplier;
    }

    public function index(Request $request)
    {
        return $this->supplier->paginate($request, 25);
    }

    public function search(Request $request)
    {
        return $this->supplier->search($request, 10);
    }

    public function store(SupplierRequest $request)
    {
        $supplier = $this->supplier->store($request->validated());
        if ($supplier) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function show(Request $request, $id)
    {
        $supplier = $this->supplier->find($id, true, $request->input('fiscal_year'));

        return response(['data' => $supplier], 200);
    }

    public function update(SupplierRequest $request, $id)
    {
        $supplier = $this->supplier->update($id, $request->validated());
        if ($supplier) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function destroy($id)
    {
        if ($this->supplier->delete($id)) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function export(Request $request)
    {
        $format = strtolower((string) $request->input('format', 'xlsx'));
        if (! in_array($format, ['xlsx', 'csv', 'pdf'], true)) {
            return response()->json(['message' => 'Invalid format. Use xlsx, csv, or pdf.'], 422);
        }

        $parameters = $this->signedExportParameters($request);

        return response()->json([
            'message' => 'Supplier export URL generated successfully',
            'format' => $format,
            'url' => $this->signedExportUrl(
                'supplier.export.download',
                $request,
                array_merge($parameters, ['format' => $format])
            ),
        ]);
    }

    public function downloadExport(Request $request)
    {
        $format = strtolower((string) $request->query('format', 'xlsx'));
        $suppliers = $this->supplier->exportCollection($request);
        $baseName = 'suppliers_'.now()->format('Ymd_His');

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('pdf.supplier-export', [
                'suppliers' => $suppliers,
                'fiscalYear' => $request->input('fiscal_year'),
            ]);

            return $pdf->download($baseName.'.pdf');
        }

        if ($format === 'csv') {
            return Excel::download(new SuppliersExport($suppliers), $baseName.'.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new SuppliersExport($suppliers), $baseName.'.xlsx');
    }

    private function signedExportParameters(Request $request): array
    {
        $context = auth('owner')->check() ? 'owner' : 'user';
        $parameters = $request->only(['search', 'address', 'pan', 'fiscal_year', 'supplier_ids']);

        if (array_key_exists('supplier_ids', $parameters)) {
            $ids = $parameters['supplier_ids'];
            if (is_string($ids)) {
                $ids = explode(',', $ids);
            }
            $parameters['supplier_ids'] = is_array($ids)
                ? array_values(array_filter(array_map('intval', $ids), fn ($id) => $id > 0))
                : [];
        }

        return array_merge($parameters, [
            'context' => $context,
            'actor' => auth($context)->id(),
            'business' => $request->session()->get('tenant_id'),
        ]);
    }

    private function signedExportUrl(string $name, Request $request, array $parameters): string
    {
        return $request->getSchemeAndHttpHost().URL::temporarySignedRoute($name, now()->addMinutes(10), $parameters, false);
    }
}
