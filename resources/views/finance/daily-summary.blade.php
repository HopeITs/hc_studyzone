@php
    $money = fn (int $amount): string => \App\Support\FinanceDisplay::format($amount);
@endphp
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('reports.summary.title') }} {{ $from }}</title>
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
            font-size: 11px;
            direction: rtl;
        }

        .header {
            text-align: center;
            margin-bottom: 6px;
        }

        .header .brand {
            font-size: 16px;
            font-weight: 700;
        }

        .header .title {
            font-size: 13px;
            font-weight: 700;
            margin-top: 2px;
        }

        .meta {
            margin: 6px 0;
            border-top: 1px dashed #000;
            border-bottom: 1px dashed #000;
            padding: 4px 0;
        }

        .meta div,
        .totals div {
            display: flex;
            justify-content: space-between;
            margin-bottom: 2px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            border: 1px dotted #000;
            padding: 2px 3px;
            vertical-align: top;
        }

        th {
            font-weight: 700;
        }

        td.num,
        th.num {
            text-align: left;
            white-space: nowrap;
        }

        td.qty {
            text-align: center;
            white-space: nowrap;
        }

        tr.group td {
            font-weight: 700;
            background: #eee;
        }

        .totals {
            margin-top: 6px;
        }

        .totals .grand {
            font-size: 13px;
            font-weight: 700;
            border-top: 1px solid #000;
            padding-top: 3px;
            margin-top: 3px;
        }

        .section-title {
            margin-top: 8px;
            font-weight: 700;
            border-top: 1px dashed #000;
            padding-top: 4px;
        }

        .footer {
            margin-top: 8px;
            text-align: center;
            font-size: 10px;
            border-top: 1px dashed #000;
            padding-top: 4px;
        }

        @media print {
            body {
                width: 80mm;
                padding: 0;
            }
        }
    </style>
</head>
<body onload="window.print()">
    <div class="header">
        <div class="brand">Study Zone</div>
        <div class="title">{{ __('reports.summary.title') }}</div>
    </div>

    <div class="meta">
        <div>
            <span>{{ __('reports.summary.date') }}</span>
            <span>{{ $from === $to ? $from : $from.' ← '.$to }}</span>
        </div>
        <div>
            <span>{{ __('reports.summary.center') }}</span>
            <span>{{ $centersLabel }}</span>
        </div>
        <div>
            <span>{{ __('reports.summary.entries') }}</span>
            <span>{{ number_format($archive['entries']['count']) }} ({{ __('reports.summary.free_entries') }} {{ number_format($archive['entries']['free']) }})</span>
        </div>
    </div>

    @if ($archive['groups'] === [])
        <p style="text-align:center; padding:6px 0;">{{ __('reports.summary.empty') }}</p>
    @else
        <table>
            <thead>
                <tr>
                    <th>{{ __('reports.summary.quantity') }}</th>
                    <th>{{ __('reports.summary.item') }}</th>
                    <th class="num">{{ __('reports.summary.price') }}</th>
                    <th class="num">{{ __('reports.summary.total') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($archive['groups'] as $group)
                    <tr class="group">
                        <td class="qty">{{ number_format($group['quantity']) }}</td>
                        <td>{{ $group['name'] }}</td>
                        <td></td>
                        <td class="num">{{ $money($group['total']) }}</td>
                    </tr>
                    @foreach ($group['rows'] as $row)
                        <tr>
                            <td class="qty">{{ number_format($row->quantity) }}</td>
                            <td>{{ $row->name }}</td>
                            <td class="num">{{ $row->price === null ? '—' : $money($row->price) }}</td>
                            <td class="num">{{ $money($row->total) }}</td>
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="totals">
        <div>
            <span>{{ __('reports.archive.footer.food') }}</span>
            <span>{{ $money($archive['food']) }}</span>
        </div>
        <div>
            <span>{{ __('reports.archive.footer.drinks') }}</span>
            <span>{{ $money($archive['drinks']) }}</span>
        </div>
        <div>
            <span>{{ __('reports.archive.footer.other') }}</span>
            <span>{{ $money($archive['other']) }}</span>
        </div>
        <div class="grand">
            <span>{{ __('reports.summary.grand_total') }}</span>
            <span>{{ $money($archive['gross']) }}</span>
        </div>
        @if ($archive['discounts'] !== 0)
            <div>
                <span>{{ __('reports.summary.discounts') }}</span>
                <span>- {{ $money($archive['discounts']) }}</span>
            </div>
        @endif
        <div>
            <span>{{ __('reports.summary.income') }}</span>
            <span>{{ $money($totals['income']) }}</span>
        </div>
        <div>
            <span>{{ __('reports.summary.expenses') }}</span>
            <span>- {{ $money($totals['expenses']) }}</span>
        </div>
        <div class="grand">
            <span>{{ __('reports.summary.net') }}</span>
            <span>{{ $money($totals['net']) }}</span>
        </div>
    </div>

    @if ($expenses !== [])
        <div class="section-title">{{ __('reports.expenses.title') }}</div>
        <table>
            <tbody>
                @foreach ($expenses as $expense)
                    <tr>
                        <td>{{ $expense->category ? __('finance.expense_types.'.$expense->category) : '—' }}</td>
                        <td>{{ $expense->description }}</td>
                        <td class="num">{{ $money((int) $expense->amount) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="footer">
        <div>{{ __('reports.summary.user') }}: {{ $user?->name }}</div>
        <div>{{ __('reports.summary.printed_at') }}: {{ now()->format('Y-m-d H:i') }}</div>
        @if (\App\Support\FinanceDisplay::enabled())
            <div>{{ __('reports.old_currency.note') }}</div>
        @endif
    </div>
</body>
</html>
