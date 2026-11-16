<!DOCTYPE html>
<html lang="en">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <title>Invoices Export</title>
    <style>
        @page { margin: 12mm 10mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 8pt; color: #111; }
        h2 { font-size: 12pt; margin: 0 0 6pt 0; }
        table { width: 100%; border-collapse: collapse; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        th, td { border: 0.5pt solid #bbb; padding: 3pt 4pt; text-align: left; vertical-align: top; }
        th { background-color: #f2f2f2; }
        .n { text-align: right; white-space: nowrap; }
    </style>
</head>
<body>
    <h2>Invoices Export</h2>
    <table>
        <thead>
            <tr>
                <th>Invoice Number</th>
                <th>Type</th>
                <th>Status</th>
                <th>Currency</th>
                <th class="n">Total</th>
                <th>Client</th>
                <th>Job Order</th>
                <th>Vessel</th>
                <th>Invoice Date</th>
                <th>Due Date</th>
            </tr>
        </thead>
        <tbody>
            @foreach($invoices as $invoice)
            <tr>
                <td>{{ $invoice->display_number }}</td>
                <td>{{ $invoice->type }}</td>
                <td>{{ $invoice->status }}</td>
                <td>{{ $invoice->currency }}</td>
                <td class="n">{{ $invoice->total }}</td>
                <td>{{ $invoice->billed_to }}</td>
                <td>{{ $invoice->jobOrder?->jo_number }}</td>
                <td>{{ $invoice->jobOrder?->vessel_name }}</td>
                <td>{{ $invoice->invoice_date?->format('Y-m-d') }}</td>
                <td>{{ $invoice->due_date?->format('Y-m-d') }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
