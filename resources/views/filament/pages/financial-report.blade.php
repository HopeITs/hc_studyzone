<x-filament-panels::page>
    <style>
        .fr-print-only {
            display: none;
        }

        @media print {
            .fi-sidebar,
            .fi-sidebar-nav,
            .fi-topbar,
            .fi-header,
            header.fi-header,
            .fr-no-print {
                display: none !important;
            }

            .fr-print-only {
                display: block !important;
            }

            html,
            body,
            .fi-body,
            .fi-main,
            .fi-main-ctn {
                background: #fff !important;
                color: #000 !important;
            }

            .fi-main,
            .fi-main-ctn {
                padding: 0 !important;
                margin: 0 !important;
                max-width: 100% !important;
            }

            .fr-table-card {
                background: #fff !important;
                box-shadow: none !important;
                border: none !important;
                padding: 0 !important;
                break-inside: auto;
            }

            .fr-table-card table {
                font-size: 11px;
                border-collapse: collapse;
            }

            .fr-table-card th,
            .fr-table-card td {
                color: #000 !important;
                border: 1px solid #999 !important;
            }

            .fr-table-card thead th {
                background: #ddd !important;
            }

            .fr-table-card tr {
                break-inside: avoid;
            }
        }
    </style>

    @php
        $archive = $this->archive;
        $totals = $this->totals;
    @endphp

    {{-- Print-only header, like the Java report: title, period, centers --}}
    <div class="fr-print-only" dir="rtl" style="color:#000; margin-bottom:12px;">
        <h1 style="font-size:20px; font-weight:700; text-align:center; margin-bottom:4px;">
            Study Zone — {{ __('reports.archive.title') }}
        </h1>
        <div style="display:flex; justify-content:space-between; font-size:12px; border-bottom:2px solid #000; padding-bottom:6px; margin-bottom:6px;">
            <span>
                {{ __('reports.filters.from') }} {{ $this->data['from'] ?? '—' }}
                {{ __('reports.filters.to') }} {{ $this->data['to'] ?? '—' }}
            </span>
            <span>{{ __('reports.print.center') }}: {{ $this->filteredCentersLabel() }}</span>
            <span>{{ __('reports.print.printed_at') }}: {{ now()->format('Y-m-d H:i') }}</span>
        </div>
        @if ($this->oldCurrencyEnabled())
            <p style="font-size:11px; margin-bottom:8px;">{{ __('reports.old_currency.note') }}</p>
        @endif
    </div>

    <div class="space-y-6">
        {{-- Filters --}}
        <div class="fr-no-print">
            {{ $this->form }}
        </div>

        {{-- Headline cards --}}
        <div class="fr-no-print grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div class="finance-surface rounded-xl p-4 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10">
                <p class="text-sm font-medium text-gray-500 dark:text-gray-400">
                    {{ __('reports.cards.entries') }}
                </p>
                <p class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">
                    {{ number_format($archive['entries']['count']) }}
                </p>
                <p class="mt-1 text-sm font-semibold text-success-600 dark:text-success-400">
                    {{ $this->formatMoney($archive['entries']['total']) }}
                </p>
                <a href="{{ $this->entriesUrl() }}" class="mt-2 inline-flex items-center gap-1 text-xs font-medium text-primary-600 hover:underline dark:text-primary-400">
                    {{ __('reports.cards.details') }}
                    <x-heroicon-m-arrow-left class="h-3 w-3" />
                </a>
            </div>

            <div class="finance-surface rounded-xl p-4 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10">
                <p class="text-sm font-medium text-gray-500 dark:text-gray-400">
                    {{ __('reports.cards.free_entries') }}
                </p>
                <p class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">
                    {{ number_format($archive['entries']['free']) }}
                </p>
                <a href="{{ $this->entriesUrl([\App\Enums\EntryType::Free()]) }}" class="mt-2 inline-flex items-center gap-1 text-xs font-medium text-primary-600 hover:underline dark:text-primary-400">
                    {{ __('reports.cards.details') }}
                    <x-heroicon-m-arrow-left class="h-3 w-3" />
                </a>
            </div>

            <div class="finance-surface rounded-xl p-4 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10">
                <p class="text-sm font-medium text-gray-500 dark:text-gray-400">
                    {{ __('reports.cards.drinks') }}
                </p>
                <p class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">
                    {{ $this->formatMoney($archive['drinks']) }}
                </p>
            </div>

            <div class="finance-surface rounded-xl p-4 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10">
                <p class="text-sm font-medium text-gray-500 dark:text-gray-400">
                    {{ __('reports.cards.food') }}
                </p>
                <p class="mt-1 text-2xl font-bold text-gray-950 dark:text-white">
                    {{ $this->formatMoney($archive['food']) }}
                </p>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
            <div class="finance-surface rounded-xl p-4 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10">
                <p class="text-sm font-medium text-gray-500 dark:text-gray-400">
                    {{ __('reports.totals.income') }}
                </p>
                <p class="mt-1 text-2xl font-bold text-success-600 dark:text-success-400">
                    {{ $this->formatMoney($totals['income']) }}
                </p>
            </div>

            <div class="finance-surface rounded-xl p-4 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10">
                <p class="text-sm font-medium text-gray-500 dark:text-gray-400">
                    {{ __('reports.totals.expenses') }}
                </p>
                <p class="mt-1 text-2xl font-bold text-danger-600 dark:text-danger-400">
                    {{ $this->formatMoney($totals['expenses']) }}
                </p>
            </div>

            <div class="finance-surface rounded-xl p-4 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10">
                <p class="text-sm font-medium text-gray-500 dark:text-gray-400">
                    {{ __('reports.totals.net') }}
                </p>
                <p class="mt-1 text-2xl font-bold text-primary-600 dark:text-primary-400">
                    {{ $this->formatMoney($totals['net']) }}
                </p>
            </div>
        </div>

        {{-- Old-currency display note --}}
        @if ($this->oldCurrencyEnabled())
            <div class="fr-no-print flex items-center gap-2 rounded-xl bg-warning-50 px-3 py-2 text-xs font-medium text-warning-700 ring-1 ring-warning-200 dark:bg-warning-500/10 dark:text-warning-400 dark:ring-warning-500/30">
                <x-heroicon-o-information-circle class="h-4 w-4 shrink-0" />
                <span>{{ __('reports.old_currency.note') }}</span>
            </div>
        @endif

        {{-- Materials archive, like the Java report --}}
        <div class="finance-surface fr-table-card rounded-xl p-4 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10">
            <h2 class="fr-no-print mb-3 text-base font-bold text-gray-950 dark:text-white">
                {{ __('reports.archive.title') }}
            </h2>

            @if ($archive['groups'] === [])
                <p class="py-8 text-center text-sm text-gray-500 dark:text-gray-400">
                    {{ __('reports.archive.empty') }}
                </p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 dark:border-white/10">
                                <th class="px-2 py-2 text-start font-semibold text-gray-700 dark:text-gray-200">{{ __('reports.archive.name') }}</th>
                                <th class="px-2 py-2 text-start font-semibold text-gray-700 dark:text-gray-200">{{ __('reports.archive.type') }}</th>
                                <th class="px-2 py-2 text-start font-semibold text-gray-700 dark:text-gray-200">{{ __('reports.archive.unit') }}</th>
                                <th class="px-2 py-2 text-end font-semibold text-gray-700 dark:text-gray-200">{{ __('reports.archive.price') }}</th>
                                <th class="px-2 py-2 text-end font-semibold text-gray-700 dark:text-gray-200">{{ __('reports.archive.quantity') }}</th>
                                <th class="px-2 py-2 text-end font-semibold text-gray-700 dark:text-gray-200">{{ __('reports.archive.total') }}</th>
                            </tr>
                        </thead>
                        @foreach ($archive['groups'] as $group)
                            <tbody wire:key="group-{{ $loop->index }}" class="divide-y divide-gray-100 dark:divide-white/10">
                                @foreach ($group['rows'] as $row)
                                    <tr>
                                        <td class="px-2 py-1.5 text-gray-800 dark:text-gray-200">{{ $row->name }}</td>
                                        <td class="whitespace-nowrap px-2 py-1.5 text-gray-500 dark:text-gray-400">{{ $group['name'] }}</td>
                                        <td class="whitespace-nowrap px-2 py-1.5 text-gray-500 dark:text-gray-400">{{ $row->unit }}</td>
                                        <td class="whitespace-nowrap px-2 py-1.5 text-end text-gray-700 dark:text-gray-300">
                                            {{ $row->price === null ? '—' : $this->formatMoney($row->price) }}
                                        </td>
                                        <td class="whitespace-nowrap px-2 py-1.5 text-end font-semibold text-gray-800 dark:text-gray-200">{{ number_format($row->quantity) }}</td>
                                        <td class="whitespace-nowrap px-2 py-1.5 text-end font-semibold text-gray-800 dark:text-gray-200">{{ $this->formatMoney($row->total) }}</td>
                                    </tr>
                                @endforeach
                                <tr class="bg-gray-50 dark:bg-white/5">
                                    <td colspan="4" class="px-2 py-1.5 text-sm font-bold text-gray-950 dark:text-white">
                                        {{ __('reports.archive.group_total', ['group' => $group['name']]) }}
                                    </td>
                                    <td class="whitespace-nowrap px-2 py-1.5 text-end font-bold text-gray-950 dark:text-white">{{ number_format($group['quantity']) }}</td>
                                    <td class="whitespace-nowrap px-2 py-1.5 text-end font-bold text-gray-950 dark:text-white">{{ $this->formatMoney($group['total']) }}</td>
                                </tr>
                            </tbody>
                        @endforeach
                    </table>
                </div>

                {{-- Footer line, same order as the Java report --}}
                <div style="column-gap: 1.5rem; row-gap: 0.25rem;" class="mt-4 flex flex-wrap border-t-2 border-gray-300 pt-3 text-sm font-bold text-gray-950 dark:border-white/20 dark:text-white">
                    <span>{{ __('reports.archive.footer.food') }}: {{ $this->formatMoney($archive['food']) }}</span>
                    <span>{{ __('reports.archive.footer.drinks') }}: {{ $this->formatMoney($archive['drinks']) }}</span>
                    <span>{{ __('reports.archive.footer.other') }}: {{ $this->formatMoney($archive['other']) }}</span>
                    <span>{{ __('reports.archive.footer.total') }}: {{ $this->formatMoney($archive['gross']) }}</span>
                    @if ($archive['discounts'] !== 0)
                        <span>{{ __('reports.archive.footer.discounts') }}: {{ $this->formatMoney($archive['discounts']) }}</span>
                        <span>{{ __('reports.archive.footer.net') }}: {{ $this->formatMoney($archive['net']) }}</span>
                    @endif
                </div>
            @endif
        </div>

        {{-- Expenses of the period --}}
        <div class="finance-surface fr-table-card rounded-xl p-4 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10">
            <h2 class="mb-3 text-base font-bold text-gray-950 dark:text-white">
                {{ __('reports.expenses.title') }}
            </h2>

            @if ($this->rows->isEmpty())
                <p class="py-8 text-center text-sm text-gray-500 dark:text-gray-400">
                    {{ __('reports.expenses.empty') }}
                </p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="border-b border-gray-200 dark:border-white/10">
                                <th class="px-2 py-2 text-start font-semibold text-gray-700 dark:text-gray-200">{{ __('reports.table.date') }}</th>
                                <th class="px-2 py-2 text-start font-semibold text-gray-700 dark:text-gray-200">{{ __('reports.table.category') }}</th>
                                <th class="px-2 py-2 text-start font-semibold text-gray-700 dark:text-gray-200">{{ __('reports.table.description') }}</th>
                                <th class="px-2 py-2 text-start font-semibold text-gray-700 dark:text-gray-200">{{ __('reports.table.center') }}</th>
                                <th class="px-2 py-2 text-end font-semibold text-gray-700 dark:text-gray-200">{{ __('reports.table.amount') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/10">
                            @foreach ($this->rows as $row)
                                <tr wire:key="expense-{{ $row->reference }}">
                                    <td class="whitespace-nowrap px-2 py-2 text-gray-700 dark:text-gray-300">{{ $row->date }}</td>
                                    <td class="whitespace-nowrap px-2 py-2 text-gray-500 dark:text-gray-400">
                                        {{ $row->category ? __('finance.expense_types.'.$row->category) : '—' }}
                                    </td>
                                    <td class="px-2 py-2 text-gray-700 dark:text-gray-300">{{ $row->description }}</td>
                                    <td class="whitespace-nowrap px-2 py-2 text-gray-500 dark:text-gray-400">{{ $this->centerNames[$row->center_id] ?? '—' }}</td>
                                    <td class="whitespace-nowrap px-2 py-2 text-end font-semibold text-danger-600 dark:text-danger-400">
                                        {{ $this->formatMoney((int) $row->amount) }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="fr-no-print mt-4">
                    {{ $this->rows->links() }}
                </div>
            @endif
        </div>
    </div>

    <script>
        document.addEventListener('livewire:init', () => {
            Livewire.on('financial-report-print', () => {
                window.print();
            });
        });
    </script>
</x-filament-panels::page>
