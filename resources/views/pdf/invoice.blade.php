<!DOCTYPE html>
<html lang="en">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <title>Invoice {{ $number }}</title>
    <style>
        @page { margin: 18mm 15mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 9pt; color: #111; }
        h1 { font-size: 20pt; margin: 0 0 2pt 0; letter-spacing: 1pt; }
        .strong { font-weight: bold; }
        .pre { white-space: pre-line; }
        .right { text-align: right; }
        .muted { color: #555; }
        .keep { page-break-inside: avoid; }
        .gap { margin-top: 12pt; }
        .block-title { font-weight: bold; border-bottom: 0.5pt solid #999; margin: 12pt 0 4pt 0; padding-bottom: 2pt; }
        .status-line { color: #c00; font-weight: bold; }
        table.head { width: 100%; border-collapse: collapse; }
        table.head td { vertical-align: top; width: 50%; padding: 0; }
        table.pairs td { padding: 1pt 8pt 1pt 0; vertical-align: top; }
        table.lines { width: 100%; border-collapse: collapse; margin-top: 8pt; }
        table.lines thead { display: table-header-group; }
        table.lines tr { page-break-inside: avoid; }
        table.lines th, table.lines td { border: 0.5pt solid #999; padding: 3pt 4pt; vertical-align: top; text-align: left; }
        table.lines th { background: #eee; }
        table.lines .n { text-align: right; white-space: nowrap; }
        table.lines tr.sum td { font-weight: bold; }
    </style>
    @if ($mark)
        <style>
            .mark { position: fixed; top: 38%; left: 12%; font-size: 110pt; color: #c00; opacity: 0.18; transform: rotate(-30deg); }
        </style>
    @endif
</head>
<body>
@if ($mark)
    <div class="mark">{{ $mark }}</div>
@endif
@if ($statusLine)
    <p class="status-line">{{ $statusLine }}</p>
@endif

<table class="head">
    <tr>
        <td>
            <div class="strong">{{ $company['name'] ?? '' }}</div>
            @if (filled($company['address'] ?? null))
                <div class="pre">{{ $company['address'] }}</div>
            @endif
            @if (filled($company['npwp'] ?? null))
                <div>NPWP: {{ $company['npwp'] }}</div>
            @endif
            @if (filled($company['phone'] ?? null))
                <div>Phone: {{ $company['phone'] }}</div>
            @endif
            @if (filled($company['email'] ?? null))
                <div>{{ $company['email'] }}</div>
            @endif
        </td>
        <td class="right">
            <h1>INVOICE</h1>
            <div class="strong">{{ $number }}</div>
            <div>{{ $type }}</div>
            @if ($revisionLine)
                <div>{{ $revisionLine }}</div>
            @endif
            @if ($date)
                <div>Date: {{ $date }}</div>
            @endif
            @if ($dueDate)
                <div>Due date: {{ $dueDate }}</div>
            @endif
        </td>
    </tr>
</table>

<div class="block-title">Billed to</div>
<div class="strong">{{ $client['name'] ?? '' }}</div>
@if (filled($client['address'] ?? null))
    <div class="pre">{{ $client['address'] }}</div>
@endif
@if (filled($client['contact_name'] ?? null))
    <div>Attn: {{ $client['contact_name'] }}</div>
@endif
@if (filled($client['contact_email'] ?? null))
    <div>{{ $client['contact_email'] }}</div>
@endif

<div class="block-title">Job</div>
<table class="pairs">
    @foreach ([
        'Job order' => $job['jo_number'] ?? null,
        'Vessel' => $job['vessel_name'] ?? null,
        'Flag' => $job['flag'] ?? null,
        'GRT' => $job['grt'] ?? null,
        'Location' => $job['location'] ?? null,
        'ETA' => $job['eta'] ?? null,
        'ETD' => $job['etd'] ?? null,
    ] as $label => $value)
        @if (filled($value))
            <tr><td class="muted">{{ $label }}</td><td>{{ $value }}</td></tr>
        @endif
    @endforeach
</table>

<table class="lines">
    <thead>
        <tr>
            <th>No</th>
            <th>Description</th>
            <th class="n">Qty</th>
            <th class="n">Unit price</th>
            <th class="n">Amount</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($lines as $line)
            <tr>
                <td>{{ $line['no'] }}</td>
                <td class="pre">{{ $line['description'] }}</td>
                <td class="n">{{ $line['qty'] }}</td>
                <td class="n">{{ $line['unit_price'] }}</td>
                <td class="n">{{ $line['amount'] }}</td>
            </tr>
        @endforeach
        <tr class="sum">
            <td colspan="4" class="n">Total</td>
            <td class="n">{{ $currency }} {{ $total }}</td>
        </tr>
    </tbody>
</table>

<div class="keep">
<div class="block-title">Payment to</div>
@if ($bank)
    <table class="pairs">
        @foreach ([
            'Bank' => $bank['bank_name'] ?? null,
            'Account name' => $bank['account_name'] ?? null,
            'Account number' => $bank['account_number'] ?? null,
            'SWIFT' => $bank['swift_code'] ?? null,
            'Branch' => $bank['branch'] ?? null,
            'Currency' => $bank['currency'] ?? null,
        ] as $label => $value)
            @if (filled($value))
                <tr><td class="muted">{{ $label }}</td><td>{{ $value }}</td></tr>
            @endif
        @endforeach
    </table>
@else
    <div>No bank account yet</div>
@endif
</div>

@if (filled($notes))
    <div class="keep">
        <div class="block-title">Notes</div>
        <div class="pre">{{ $notes }}</div>
    </div>
@endif
</body>
</html>
