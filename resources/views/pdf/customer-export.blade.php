<!DOCTYPE html>
<html>

<head>
    <meta charset="UTF-8">
    <title>Customers Export</title>
    <style>
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
        }

        h2 {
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
    <h2>Customers</h2>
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
            </tr>
        </thead>
        <tbody>
            @foreach ($customers as $customer)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $customer->name }}</td>
                    <td>{{ $customer->email ?? '-' }}</td>
                    <td>{{ $customer->phone ?? '-' }}</td>
                    <td>{{ $customer->address ?? '-' }}</td>
                    <td class="amount">{{ number_format((float) ($customer->opening_balance ?? 0), 2) }}</td>
                    <td class="amount">{{ number_format((float) ($customer->closing_balance ?? 0), 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</body>

</html>
