<?php

namespace App\Http\Controllers\Tenant\Customer;

use App\Exports\Tenant\Customer\CustomersExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Customer\CustomerRequest;
use App\Services\Tenant\Customer\CustomerService;
use App\Services\Tenant\Export\ExportLinkService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class CustomerController extends Controller
{
    protected $customer;

    protected ExportLinkService $exportLinks;

    public function __construct(CustomerService $customer, ExportLinkService $exportLinks)
    {
        $this->customer = $customer;
        $this->exportLinks = $exportLinks;
    }

    public function index(Request $request)
    {
        return $this->customer->paginate($request, 25);
    }

    public function search(Request $request)
    {
        return $this->customer->search($request, 10);
    }

    public function store(CustomerRequest $request)
    {
        $customer = $this->customer->store($request->validated());
        if ($customer) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function show($id)
    {
        $customer = $this->customer->find($id, true);

        return response(['data' => $customer], 200);
    }

    public function update(CustomerRequest $request, $id)
    {
        $customer = $this->customer->update($id, $request->validated());
        if ($customer) {
            return response(['status' => 'OK'], 200);
        }

        return response(['status' => 'ERROR'], 500);
    }

    public function destroy($id)
    {
        if ($this->customer->delete($id)) {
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
            'message' => 'Customer export URL generated successfully',
            'format' => $format,
            'url' => $this->exportLinks->build(
                $request,
                'customer.export.download',
                'customer',
                $parameters,
                $format
            ),
        ]);
    }

    public function downloadExport(Request $request)
    {
        $request->merge($this->exportLinks->parameters($request, 'customer'));

        $format = strtolower((string) $request->query('format', 'xlsx'));
        $customers = $this->customer->exportCollection($request);
        $baseName = 'customers_'.now()->format('Ymd_His');

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('pdf.customer-export', [
                'customers' => $customers,
            ]);

            return $pdf->download($baseName.'.pdf');
        }

        if ($format === 'csv') {
            return Excel::download(new CustomersExport($customers), $baseName.'.csv', \Maatwebsite\Excel\Excel::CSV);
        }

        return Excel::download(new CustomersExport($customers), $baseName.'.xlsx');
    }

    private function signedExportParameters(Request $request): array
    {
        $context = auth('owner')->check() ? 'owner' : 'user';
        $parameters = $request->only(['search', 'address', 'credit_balance', 'vat', 'customer_ids']);

        if (array_key_exists('customer_ids', $parameters)) {
            $ids = $parameters['customer_ids'];
            if (is_string($ids)) {
                $ids = explode(',', $ids);
            }
            $parameters['customer_ids'] = is_array($ids)
                ? array_values(array_filter(array_map('intval', $ids), fn ($id) => $id > 0))
                : [];
        }

        return array_merge($parameters, [
            'context' => $context,
            'actor' => auth($context)->id(),
            'business' => $request->session()->get('tenant_id'),
        ]);
    }
}
