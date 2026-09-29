<!DOCTYPE html>
<html>
<head>
    <title>Invoices Export</title>
    <style>
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f2f2f2; }
    </style>
</head>
<body>
    <h2>Invoices Export</h2>
    <table>
        <thead>
            <tr>
                <th>Invoice Number</th>
                <th>Status</th>
                <th>Currency</th>
                <th>Total</th>
                <th>Client</th>
                <th>Lines</th>
            </tr>
        </thead>
        <tbody>
            @foreach($invoices as $invoice)
            <tr>
                <td>{{ $invoice->invoice_number }}</td>
                <td>{{ $invoice->status }}</td>
                <td>{{ $invoice->currency }}</td>
                <td>{{ $invoice->total }}</td>
                <td>{{ $invoice->client ? $invoice->client->name : $invoice->billed_to }}</td>
                <td>
                    @foreach($invoice->lines as $line)
                        <div>{{ $line->description }} ({{ $line->category->name ?? 'Uncategorized' }}): {{ $line->amount }}</div>
                    @endforeach
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
