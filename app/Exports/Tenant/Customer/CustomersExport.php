<?php

namespace App\Exports\Tenant\Customer;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class CustomersExport implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping
{
    public function __construct(private $customers) {}

    public function collection()
    {
        return $this->customers;
    }

    public function headings(): array
    {
        return ['ID', 'Name', 'Email', 'Phone', 'Address', 'Opening Balance', 'Closing Balance'];
    }

    public function map($customer): array
    {
        return [
            $customer->id,
            $customer->name,
            $customer->email,
            $customer->phone,
            $customer->address,
            $customer->opening_balance,
            $customer->closing_balance,
        ];
    }
}
