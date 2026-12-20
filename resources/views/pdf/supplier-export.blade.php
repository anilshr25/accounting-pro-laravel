<!DOCTYPE html>
<html>

<head>
    <meta charset="UTF-8">
    <title>Suppliers Export</title>
    <style>
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
        }

        h2 {
            text-align: center;
            margin-bottom: 5px;
        }

        .meta {
            text-align: center;
            margin-bottom: 10px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            border: 1px solid #000;
            padding: 6px;
            vertical-align: top;
        }

        th {
            background: #f2f2f2;
        }

        .amount {
            text-align: right;
        }
    </style>
</head>

<body>
    <h2>Suppliers</h2>
    @if(!empty($fiscalYear))
        <div class="meta">Fiscal Year: {{ $fiscalYear }}</div>
    @endif
    <table>
        <thead>
            <tr>
                <th>SN</th>
                <th>Name</th>
                <th>Email</th>
                <th>Phone</th>
                <th>Address</th>
                <th>Opening Balance</th>
                <th>Closing Balance</th>
                <th>PAN</th>
                <th>Payment Terms</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($suppliers as $supplier)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $supplier->name }}</td>
                    <td>{{ $supplier->email ?? '-' }}</td>
                    <td>{{ $supplier->phone ?? '-' }}</td>
                    <td>{{ $supplier->address ?? '-' }}</td>
                    <td class="amount">{{ number_format((float) ($supplier->fiscal_opening_balance ?? $supplier->opening_balance ?? 0), 2) }}</td>
                    <td class="amount">{{ number_format((float) ($supplier->fiscal_closing_balance ?? $supplier->closing_balance ?? 0), 2) }}</td>
                    <td>{{ $supplier->pan ?? '-' }}</td>
                    <td>{{ $supplier->payment_terms ?? '-' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>

</html>
