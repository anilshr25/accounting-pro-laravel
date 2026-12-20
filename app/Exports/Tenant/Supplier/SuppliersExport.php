<?php

namespace App\Exports\Tenant\Supplier;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class SuppliersExport implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping
{
    public function __construct(private $suppliers) {}

    public function collection()
    {
        return $this->suppliers;
    }

    public function headings(): array
    {
        return ['ID', 'Name', 'Email', 'Phone', 'Address', 'Opening Balance', 'Closing Balance', 'PAN', 'Payment Terms'];
    }

    public function map($supplier): array
    {
        return [
            $supplier->id,
            $supplier->name,
            $supplier->email,
            $supplier->phone,
            $supplier->address,
            $supplier->fiscal_opening_balance ?? number_format((float) $supplier->opening_balance, 2, '.', ''),
            $supplier->fiscal_closing_balance ?? number_format((float) ($supplier->closing_balance ?? 0), 2, '.', ''),
            $supplier->pan,
            $supplier->payment_terms,
        ];
    }
}
