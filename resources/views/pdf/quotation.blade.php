<!DOCTYPE html>
<html lang="en">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <title>{{ $title }} - {{ $date }}</title>
    <style>
        @page { margin: 41mm 14mm 14mm 14mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 8.2pt; color: #111; line-height: 1.3; }
        .pre { white-space: pre-line; }
        .strong { font-weight: bold; }
        .italic { font-style: italic; }
        .center { text-align: center; }
        .right { text-align: right; }
        .keep { page-break-inside: avoid; }

        /* Repeating AST letterhead on every PDF page */
        .letterhead {
            position: fixed;
            top: -32mm;
            left: 0;
            right: 0;
            height: 29mm;
        }
        table.lh-grid { width: 100%; border-collapse: collapse; }
        table.lh-grid td { vertical-align: middle; padding: 0; }
        td.lh-logo { width: 32%; }
        td.lh-logo img { width: 44mm; height: auto; display: block; }
        td.lh-info { width: 68%; padding-left: 3mm; }
        .co-name { font-size: 11.5pt; font-weight: bold; color: #c02026; line-height: 1.15; letter-spacing: 0.2pt; }
        .co-tagline { font-size: 8.5pt; font-weight: bold; color: #111; margin: 1pt 0 2pt 0; }
        .co-meta { font-size: 7.2pt; color: #222; line-height: 1.25; }
        .double-rule {
            margin-top: 2mm;
            border-top: 1.5pt solid #444;
            border-bottom: 0.75pt solid #444;
            height: 1.2pt;
        }

        .doc-title {
            text-align: center;
            font-size: 12pt;
            font-weight: bold;
            text-decoration: underline;
            letter-spacing: 0.8pt;
            margin: 2mm 0 1mm 0;
        }
        .doc-date { text-align: right; font-size: 8pt; margin-bottom: 2.5mm; }
        .to-box { margin-bottom: 3mm; }

        .sec-title {
            font-weight: bold;
            font-size: 8.5pt;
            background-color: #f3f4f6;
            border: 0.8pt solid #111;
            padding: 2.5pt 5pt;
            margin-top: 3mm;
        }
        table.q-table { width: 100%; border-collapse: collapse; margin-bottom: 2mm; border: 0.8pt solid #111; }
        table.q-table th, table.q-table td {
            border: 0.6pt solid #333;
            padding: 2.2pt 4pt;
            vertical-align: top;
        }
        table.q-table th {
            background-color: #e5e7eb;
            font-weight: bold;
            font-size: 7.8pt;
            text-align: center;
        }
        table.q-table td.col-no { width: 6%; text-align: center; }
        table.q-table td.col-code { width: 13%; font-size: 7.5pt; }
        table.q-table td.col-item { width: 41%; }
        table.q-table td.col-rate { width: 40%; }

        table.tug-table th { font-size: 7.3pt; }
        table.tug-table td { font-size: 7.5pt; }

        ul.terms { margin: 1.5mm 0 3mm 4.5mm; padding: 0; font-size: 7.8pt; }
        ul.terms li { margin-bottom: 1.5pt; }

        table.bank-pairs { width: 100%; border-collapse: collapse; margin-bottom: 3mm; font-size: 8pt; }
        table.bank-pairs td { padding: 1pt 3pt 1pt 0; vertical-align: top; }
        table.bank-pairs td.b-lbl { width: 32mm; }

        table.contacts { width: 100%; border-collapse: collapse; margin-top: 2mm; font-size: 7.8pt; }
        table.contacts th, table.contacts td { border: 0.6pt solid #666; padding: 2pt 4pt; vertical-align: top; text-align: left; }
        table.contacts th { background-color: #f3f4f6; font-weight: bold; }

        .signature { margin-top: 5mm; font-size: 8.5pt; }
        .signature .co-sign { font-weight: bold; margin-top: 1.5pt; }
    </style>
</head>
<body>
<div class="letterhead">
    <table class="lh-grid">
        <tr>
            @if ($logo)
                <td class="lh-logo">
                    <img src="{{ $logo }}" alt="AST">
                </td>
            @endif
            <td class="lh-info">
                <div class="co-name">{{ $company['name'] ?? 'PT. AWAK SAMUDERA TRANSPORTASI' }}</div>
                @if (filled($company['tagline'] ?? null))
                    <div class="co-tagline">{{ $company['tagline'] }}</div>
                @endif
                @if (filled($company['address'] ?? null))
                    <div class="co-meta pre">{{ $company['address'] }}</div>
                @endif
                @if (filled($company['phone'] ?? null) || filled($company['fax'] ?? null))
                    <div class="co-meta">
                        @if (filled($company['phone'] ?? null)) T. {{ $company['phone'] }} @endif
                        @if (filled($company['phone'] ?? null) && filled($company['fax'] ?? null)) &nbsp;&nbsp;&nbsp; @endif
                        @if (filled($company['fax'] ?? null)) F. {{ $company['fax'] }} @endif
                    </div>
                @endif
                @if (filled($company['email'] ?? null) || filled($company['website'] ?? null))
                    <div class="co-meta">
                        @if (filled($company['email'] ?? null)) Email : {{ $company['email'] }} @endif
                        @if (filled($company['email'] ?? null) && filled($company['website'] ?? null)) &nbsp;&nbsp;&nbsp; @endif
                        @if (filled($company['website'] ?? null)) Website : {{ $company['website'] }} @endif
                    </div>
                @endif
            </td>
        </tr>
    </table>
    <div class="double-rule"></div>
</div>

<div class="doc-date">Batam, {{ $date }}</div>
<div class="doc-title">{{ $title }}</div>

<div class="to-box">
    @if ($client)
        <div><span class="strong">To :</span> {{ $client['name'] ?? '' }}</div>
        @if (filled($client['address'] ?? null))
            <div class="pre italic">{{ $client['address'] }}</div>
        @endif
        @if (filled($client['contact_name'] ?? null))
            <div><span class="strong">Attn :</span> {{ $client['contact_name'] }}</div>
        @endif
    @else
        <div><span class="strong">To :</span> Valued Client / Principal</div>
    @endif
</div>

@foreach ($sections as $section)
    <div class="sec-title">{{ $section['title'] }}</div>
    <table class="q-table">
        <thead>
            <tr>
                <th>No</th>
                <th>Code</th>
                <th>Description</th>
                <th>Tariff / Rate ({{ $currency }})</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($section['items'] as $idx => $item)
                <tr>
                    <td class="col-no">{{ $idx + 1 }}</td>
                    <td class="col-code">{{ $item['code'] }}</td>
                    <td class="col-item">
                        <div class="strong">{{ $item['name'] }}</div>
                        @if (filled($item['category'] ?? null))
                            <div class="italic" style="font-size: 7.2pt; color: #444;">{{ $item['category'] }}</div>
                        @endif
                    </td>
                    <td class="col-rate">{{ $item['tariff'] }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="4" class="center italic">Tariffs as per official port authority / catalog schedule</td>
                </tr>
            @endforelse
        </tbody>
    </table>
@endforeach

<div class="keep">
    <div class="sec-title">BP BATAM ASSIST / ESCORT TUG TARIFF SCHEDULE (IDR / HOUR, MIN. 2.17 HRS / WAY)</div>
    <table class="q-table tug-table">
        <thead>
            <tr>
                <th rowspan="2">GR (Gross Ton) Range</th>
                <th colspan="2">Foreign Vessel</th>
                <th colspan="2">Domestic Vessel</th>
            </tr>
            <tr>
                <th>Fixed (IDR/hr)</th>
                <th>Variable (IDR/GR/hr)</th>
                <th>Fixed (IDR/hr)</th>
                <th>Variable (IDR/GR/hr)</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($escort_tug_tiers as $tier)
                <tr>
                    <td>{{ $tier['label'] }}</td>
                    <td class="right">{{ number_format((float) $tier['foreign_fixed'], 0, '.', ',') }}</td>
                    <td class="right">{{ number_format((float) $tier['foreign_var'], 0, '.', ',') }}</td>
                    <td class="right">{{ number_format((float) $tier['domestic_fixed'], 0, '.', ',') }}</td>
                    <td class="right">{{ number_format((float) $tier['domestic_var'], 0, '.', ',') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

<div class="keep">
    <div class="strong" style="margin-top: 2mm;">Terms &amp; Conditions of Payment :</div>
    <ul class="terms">
        @foreach ($payment_terms as $term)
            <li>{{ $term }}</li>
        @endforeach
    </ul>

    @if ($bank)
        <div class="strong" style="margin-bottom: 1mm;">Designated Remittance Account ({{ $currency }}) :</div>
        <table class="bank-pairs">
            @foreach ([
                'Beneficiary' => $bank['account_name'] ?? null,
                'Bank' => $bank['bank_name'] ?? null,
                'Location' => $bank['location'] ?? $bank['branch'] ?? null,
                'Account No.' => $bank['account_number'] ?? null,
                'Swift Code' => $bank['swift_code'] ?? null,
            ] as $label => $val)
                @if (filled($val))
                    <tr>
                        <td class="b-lbl">{{ $label }}</td>
                        <td>: {{ $val }}</td>
                    </tr>
                @endif
            @endforeach
        </table>
    @endif
</div>

<div class="keep">
    <div class="strong" style="margin-top: 2mm;">Operational &amp; Marketing Contacts :</div>
    <table class="contacts">
        <thead>
            <tr>
                <th style="width: 34%;">Department / Role</th>
                <th style="width: 66%;">Contact Person</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($contact_persons as $group)
                <tr>
                    <td class="strong">{{ $group['division'] }}</td>
                    <td>
                        @foreach ($group['contacts'] as $c)
                            <div>{{ $c['name'] }} &mdash; {{ $c['phone'] }}</div>
                        @endforeach
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="signature">
        <div>Best Regards,</div>
        <div class="co-sign">PT. Awak Samudera Transportasi</div>
    </div>
</div>
</body>
</html>
