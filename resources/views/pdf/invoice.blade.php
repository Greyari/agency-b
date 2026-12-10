<!DOCTYPE html>
<html lang="en">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <title>{{ $docTitle }} {{ $number }}</title>
    <style>
        @page { margin: 41mm 14mm 14mm 14mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 8.5pt; color: #111; line-height: 1.3; }
        .pre { white-space: pre-line; }
        .strong { font-weight: bold; }
        .italic { font-style: italic; }
        .center { text-align: center; }
        .right { text-align: right; }
        .keep { page-break-inside: avoid; }
        .status-line { color: #b91c1c; font-weight: bold; font-size: 8pt; margin: 0 0 3pt 0; }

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

        /* Recipient & Invoice Header */
        table.to-block { width: 100%; border-collapse: collapse; margin-top: 1mm; }
        table.to-block td { vertical-align: top; padding: 0.5pt 0; }
        td.to-lbl { width: 12mm; font-weight: bold; }
        .doc-title {
            text-align: center;
            font-size: 11.5pt;
            font-weight: bold;
            text-decoration: underline;
            letter-spacing: 0.6pt;
            margin: 3.5mm 0 1.5mm 0;
        }
        .doc-sub { text-align: center; font-size: 8pt; color: #444; margin-bottom: 2mm; }
        table.meta-wrap { width: 100%; border-collapse: collapse; margin-bottom: 2.5mm; }
        table.meta-wrap td.meta-spacer { width: 52%; }
        table.meta-wrap td.meta-box { width: 48%; vertical-align: top; }
        table.meta-pairs { width: 100%; border-collapse: collapse; }
        table.meta-pairs td { padding: 1pt 2pt; vertical-align: top; }
        table.meta-pairs td.m-lbl { width: 22mm; }
        table.meta-pairs td.m-val { font-weight: normal; }

        /* 4-Column Line Table */
        table.lines { width: 100%; border-collapse: collapse; margin-top: 2mm; border: 1.2pt solid #111; }
        table.lines thead { display: table-header-group; }
        table.lines tr { page-break-inside: avoid; }
        table.lines th, table.lines td {
            border-left: 0.8pt solid #111;
            border-right: 0.8pt solid #111;
            border-top: none;
            border-bottom: none;
            padding: 2.5pt 4pt;
            vertical-align: top;
        }
        table.lines th {
            border-top: 1.2pt solid #111;
            border-bottom: 0.8pt solid #111;
            text-align: center;
            font-weight: bold;
            font-size: 8.5pt;
            padding: 2pt 4pt;
        }
        table.lines thead tr.th-ccy th { border-top: none; border-bottom: 1.2pt solid #111; padding-top: 0; }
        table.lines tbody td { padding-top: 3pt; padding-bottom: 3pt; }
        table.lines td.col-no { width: 6%; text-align: center; }
        table.lines td.col-date { width: 13%; text-align: center; white-space: nowrap; }
        table.lines td.col-desc { width: 57%; }
        table.lines td.col-amt { width: 24%; white-space: nowrap; padding: 3pt 4pt; }
        table.amt-inner { width: 100%; border-collapse: collapse; }
        table.amt-inner td { border: none !important; padding: 0 !important; font-size: 8.5pt; }
        table.amt-inner td.ccy { width: 24%; text-align: left; }
        table.amt-inner td.val { width: 76%; text-align: right; }
        table.lines tr.subtotal-row td {
            border-top: 1.2pt solid #111;
            border-bottom: none;
            font-weight: bold;
            padding: 3pt 4pt;
        }
        table.lines tr.advance-row td {
            border-top: none;
            border-bottom: none;
            font-style: italic;
            padding: 2pt 4pt 3pt 4pt;
        }
        table.lines tr.grand-total td {
            border-top: 1.2pt solid #111;
            border-bottom: 1.2pt solid #111;
            font-weight: bold;
            padding: 3pt 4pt;
        }
        .desc-indent { padding-left: 7mm; }
        .desc-sub { font-size: 7.4pt; color: #333; font-style: italic; margin-top: 1pt; }
        .desc-group { font-weight: bold; text-transform: uppercase; }

        .words { font-style: italic; margin: 2.5mm 0 4mm 0; font-size: 8.5pt; }

        /* Bank Block & Additional Info */
        .bank-intro { padding-left: 10mm; font-style: italic; font-weight: bold; text-decoration: underline; margin-bottom: 1.5mm; }
        table.bank-pairs { width: 100%; border-collapse: collapse; margin-bottom: 3mm; }
        table.bank-pairs td { padding: 1pt 3pt 1pt 0; vertical-align: top; }
        table.bank-pairs td.b-lbl { width: 32mm; }
        .notes-box { margin: 2mm 0 3mm 0; }
        .add-info-title { font-weight: bold; margin: 3mm 0 1.5mm 0; }
        table.add-info { width: 100%; border-collapse: collapse; font-style: italic; font-size: 8pt; }
        table.add-info td { padding: 0.8pt 2pt; vertical-align: top; }
        table.add-info td.ai-no { width: 5mm; }
        .signature { margin-top: 4mm; font-size: 8.5pt; }
        .signature .co-sign { font-weight: bold; margin-top: 1.5pt; }
    </style>
    @if ($mark)
        <style>
            .mark {
                position: fixed;
                top: 40%;
                left: 14%;
                font-size: 110pt;
                color: #c00;
                opacity: 0.16;
                transform: rotate(-30deg);
            }
        </style>
    @endif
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
                <div class="co-name">{{ $company['name'] ?? '' }}</div>
                @if (filled($company['tagline'] ?? null))
                    <div class="co-tagline">{{ $company['tagline'] }}</div>
                @endif
                @if (filled($company['address'] ?? null))
                    <div class="co-meta pre">{{ $company['address'] }}</div>
                @endif
                @if (filled($company['phone'] ?? null) || filled($company['fax'] ?? null))
                    <div class="co-meta">
                        @if (filled($company['phone'] ?? null))
                            T. {{ $company['phone'] }}
                        @endif
                        @if (filled($company['phone'] ?? null) && filled($company['fax'] ?? null))
                            &nbsp;&nbsp;&nbsp;
                        @endif
                        @if (filled($company['fax'] ?? null))
                            F. {{ $company['fax'] }}
                        @endif
                    </div>
                @endif
                @if (filled($company['email'] ?? null) || filled($company['website'] ?? null))
                    <div class="co-meta">
                        @if (filled($company['email'] ?? null))
                            Email : {{ $company['email'] }}
                        @endif
                        @if (filled($company['email'] ?? null) && filled($company['website'] ?? null))
                            &nbsp;&nbsp;&nbsp;
                        @endif
                        @if (filled($company['website'] ?? null))
                            Website : {{ $company['website'] }}
                        @endif
                    </div>
                @endif
            </td>
        </tr>
    </table>
    <div class="double-rule"></div>
</div>

@if ($mark)
    <div class="mark">{{ $mark }}</div>
@endif
@if ($statusLine)
    <p class="status-line">{{ $statusLine }}</p>
@endif

<table class="to-block">
    <tr>
        <td class="to-lbl">To&nbsp;&nbsp;&nbsp;:</td>
        <td>
            <div class="strong">{{ $client['name'] ?? '' }}</div>
            @if (filled($client['address'] ?? null))
                <div class="pre italic">{{ $client['address'] }}</div>
            @endif
            @if (filled($client['contact_phone'] ?? null) || filled($client['contact_email'] ?? null))
                <div class="italic">
                    @if (filled($client['contact_phone'] ?? null))
                        T. {{ $client['contact_phone'] }}
                    @endif
                    @if (filled($client['contact_phone'] ?? null) && filled($client['contact_email'] ?? null))
                        &nbsp;|&nbsp;
                    @endif
                    @if (filled($client['contact_email'] ?? null))
                        E. {{ $client['contact_email'] }}
                    @endif
                </div>
            @endif
        </td>
    </tr>
    @if (filled($client['contact_name'] ?? null))
        <tr>
            <td class="to-lbl">Attn :</td>
            <td class="strong">{{ $client['contact_name'] }}</td>
        </tr>
    @endif
</table>

<div class="doc-title">{{ $docTitle }}</div>
@if ($revisionLine)
    <div class="doc-sub">{{ $revisionLine }}</div>
@endif

<table class="meta-wrap">
    <tr>
        <td class="meta-spacer"></td>
        <td class="meta-box">
            <table class="meta-pairs">
                @if (! $isProforma)
                    <tr>
                        <td class="m-lbl">Invoice No.</td>
                        <td class="m-val">: <span class="strong">{{ $number }}</span></td>
                    </tr>
                @endif
                @if ($date)
                    <tr>
                        <td class="m-lbl">Date</td>
                        <td class="m-val">: {{ $date }}</td>
                    </tr>
                @endif
                @if (filled($subject))
                    <tr>
                        <td class="m-lbl">Subject</td>
                        <td class="m-val">: <span class="strong">{{ $subject }}</span></td>
                    </tr>
                @endif
            </table>
        </td>
    </tr>
</table>

<table class="lines">
    <thead>
        <tr>
            <th rowspan="2">No</th>
            <th rowspan="2">Date</th>
            <th rowspan="2">Description</th>
            <th>Amount</th>
        </tr>
        <tr class="th-ccy">
            <th>( {{ $currency }} )</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($lines as $idx => $line)
            @php
                $meta = $lineMeta[$idx] ?? [];
                $kind = $meta['line_kind'] ?? 'item';
                $isChild = in_array($kind, ['sub_item', 'handling_fee'], true);
                $isHeaderOrNote = in_array($kind, ['group_header', 'note'], true);
                $hideAmount = $isHeaderOrNote && $line['amount'] === '0.00';
            @endphp
            <tr>
                <td class="col-no">{{ $line['no'] }}</td>
                <td class="col-date">{{ $line['date'] }}</td>
                <td class="col-desc">
                    <div class="pre {{ $isChild ? 'desc-indent' : '' }} {{ $kind === 'group_header' ? 'desc-group' : '' }} {{ $kind === 'note' ? 'italic' : '' }}">{{ $line['description'] }}</div>
                    @if (filled($meta['crew_name'] ?? null))
                        <div class="desc-sub {{ $isChild ? 'desc-indent' : '' }}">Crew: {{ $meta['crew_name'] }}</div>
                    @endif
                    @if (filled($meta['formula_text'] ?? null))
                        <div class="desc-sub {{ $isChild ? 'desc-indent' : '' }}">{{ $meta['formula_text'] }}</div>
                    @endif
                </td>
                <td class="col-amt">
                    @if (! $hideAmount)
                        <table class="amt-inner">
                            <tr>
                                <td class="ccy">{{ $currency }}</td>
                                <td class="val">{{ $line['amount'] }}</td>
                            </tr>
                        </table>
                    @endif
                </td>
            </tr>
        @endforeach
        @if (filled($advanceDeduction))
            <tr class="subtotal-row">
                <td colspan="3" class="center">SUBTOTAL</td>
                <td class="col-amt">
                    <table class="amt-inner">
                        <tr>
                            <td class="ccy">{{ $currency }}</td>
                            <td class="val">{{ $subtotal }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
            <tr class="advance-row">
                <td colspan="3" class="center">Less: Advance / Proforma</td>
                <td class="col-amt">
                    <table class="amt-inner">
                        <tr>
                            <td class="ccy">{{ $currency }}</td>
                            <td class="val">-{{ $advanceDeduction }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        @endif
        <tr class="grand-total">
            <td colspan="3" class="center">GRAND TOTAL</td>
            <td class="col-amt">
                <table class="amt-inner">
                    <tr>
                        <td class="ccy strong">{{ $currency }}</td>
                        <td class="val strong">{{ $total }}</td>
                    </tr>
                </table>
            </td>
        </tr>
        @if (filled($paidAmount ?? null) && filled($balanceDue ?? null))
            <tr class="advance-row">
                <td colspan="3" class="center">Paid</td>
                <td class="col-amt">
                    <table class="amt-inner">
                        <tr>
                            <td class="ccy">{{ $currency }}</td>
                            <td class="val">-{{ $paidAmount }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
            <tr class="grand-total">
                <td colspan="3" class="center">BALANCE DUE</td>
                <td class="col-amt">
                    <table class="amt-inner">
                        <tr>
                            <td class="ccy strong">{{ $currency }}</td>
                            <td class="val strong">{{ $balanceDue }}</td>
                        </tr>
                    </table>
                </td>
            </tr>
        @endif
    </tbody>
</table>

<div class="words">{{ $totalWords }}</div>

<div class="keep">
    <div class="strong">Note :</div>
    @if ($bank)
        <div class="bank-intro">Please kindly to remit the above payment to the following bank accounts :</div>
        <table class="bank-pairs">
            @foreach ([
                'Beneficiary' => $bank['account_name'] ?? null,
                'Bank' => $bank['bank_name'] ?? null,
                'Location' => $bankLocation ?? $bank['branch'] ?? null,
                'Account No.' => $bank['account_number'] ?? null,
                'Currency' => $bankCurrencyLabel,
                'Bank Swift Code' => $bank['swift_code'] ?? null,
            ] as $label => $value)
                @if (filled($value))
                    <tr>
                        <td class="b-lbl">{{ $label }}</td>
                        <td>: {{ $value }}</td>
                    </tr>
                @endif
            @endforeach
        </table>
    @else
        <div>No bank account yet</div>
    @endif
</div>

@if (filled($notes))
    <div class="keep notes-box">
        <div class="strong">Notes :</div>
        <div class="pre">{{ $notes }}</div>
    </div>
@endif

<div class="keep">
    <div class="add-info-title">Additional Information :</div>
    <table class="add-info">
        @foreach ($additionalInfo as $idx => $info)
            <tr>
                <td class="ai-no">{{ $idx + 1 }}</td>
                <td>{{ $info }}</td>
            </tr>
        @endforeach
    </table>

    <div class="signature">
        <div>Best Regards,</div>
        <div class="co-sign">PT. Awak Samudera Transportasi</div>
    </div>
</div>
</body>
</html>
