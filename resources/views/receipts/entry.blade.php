<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('invoices.print.entry_title') }}</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Somar Sans', 'Segoe UI', Tahoma, Arial, sans-serif;
            width: 80mm;
            margin: 0 auto;
            padding: 4mm;
            color: #000;
            background: #fff;
            font-size: 12px;
            direction: rtl;
        }

        .header {
            text-align: center;
            margin-bottom: 8px;
        }

        .header img {
            max-width: 40mm;
            max-height: 20mm;
            object-fit: contain;
        }

        .center-name {
            font-size: 14px;
            font-weight: 700;
            margin-top: 4px;
        }

        .meta {
            margin: 8px 0;
            border-top: 1px dashed #000;
            border-bottom: 1px dashed #000;
            padding: 6px 0;
        }

        .meta div {
            display: flex;
            justify-content: space-between;
            margin-bottom: 2px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 8px;
        }

        th, td {
            padding: 3px 2px;
            text-align: right;
            vertical-align: top;
        }

        th {
            border-bottom: 1px solid #000;
            font-size: 11px;
        }

        td.num, th.num {
            text-align: left;
            white-space: nowrap;
        }

        .totals {
            border-top: 1px dashed #000;
            padding-top: 6px;
        }

        .totals div {
            display: flex;
            justify-content: space-between;
            margin-bottom: 2px;
        }

        .totals .grand {
            font-size: 14px;
            font-weight: 700;
            border-top: 1px solid #000;
            padding-top: 4px;
            margin-top: 4px;
        }

        .footer {
            margin-top: 10px;
            text-align: center;
            font-size: 11px;
            border-top: 1px dashed #000;
            padding-top: 6px;
        }

        @media print {
            body {
                width: 80mm;
                padding: 0;
            }
        }
    </style>
</head>
<body>
    <div class="header">
        @include('receipts.heading', ['auto' => false])
        <img src="{{ asset('images/logo.png') }}" alt="">
        <div class="center-name">{{ $entry->center?->name }}</div>
        <div>{{ __('invoices.print.entry_title') }}</div>
    </div>

    <div class="meta">
        <div>
            <span>{{ __('invoices.print.entry_time') }}</span>
            <span>{{ $entry->entry_time->format('Y-m-d H:i') }}</span>
        </div>
        <div>
            <span>{{ __('invoices.fields.beneficiary_name') }}</span>
            <span>{{ $entry->student?->getFilamentName() }}</span>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th>{{ __('invoices.fields.item') }}</th>
                <th class="num">{{ __('invoices.fields.quantity') }}</th>
                <th class="num">{{ __('invoices.fields.unit_price') }}</th>
                <th class="num">{{ __('invoices.fields.line_total') }}</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>{{ __('invoices.print.admission', ['type' => __('general.entry-types.'.$entry->entry_type)]) }}</td>
                <td class="num">1</td>
                <td class="num">{{ number_format($fee) }}</td>
                <td class="num">{{ number_format($fee) }}</td>
            </tr>
            @foreach ($services as $line)
                <tr>
                    <td>{{ $line->service?->name }}</td>
                    <td class="num">{{ $line->amount }}</td>
                    <td class="num">{{ number_format((int) $line->price_at_time) }}</td>
                    <td class="num">{{ number_format((int) $line->total) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="totals">
        <div class="grand">
            <span>{{ __('invoices.fields.total') }}</span>
            <span>{{ number_format($total) }} SYP</span>
        </div>
    </div>

    <div class="footer">
        <div>{{ __('invoices.fields.user') }}: {{ $entry->user?->name }}</div>
    </div>
</body>
</html>
