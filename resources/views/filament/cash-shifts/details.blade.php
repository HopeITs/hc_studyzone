@php
    $money = fn (int $amount): string => number_format($amount).' SYP';
    // Unicode isolates keep a date or a minus sign in order inside Arabic text.
    $isolate = fn (string $text): string => "\u{2066}{$text}\u{2069}";
    $card = 'finance-surface rounded-xl p-4 shadow-sm ring-1 ring-gray-950/5 dark:ring-white/10';
    $title = 'text-base font-bold text-gray-950 dark:text-white';
    $th = 'px-2 py-2 text-start font-semibold text-gray-700 dark:text-gray-200';
    $thEnd = 'px-2 py-2 text-end font-semibold text-gray-700 dark:text-gray-200';
    $td = 'px-2 py-1.5 text-gray-800 dark:text-gray-200';
    $tdMuted = 'whitespace-nowrap px-2 py-1.5 text-gray-500 dark:text-gray-400';
    $tdEnd = 'whitespace-nowrap px-2 py-1.5 text-end font-semibold text-gray-800 dark:text-gray-200';
    $headRow = 'border-b border-gray-200 dark:border-white/10';
    $body = 'divide-y divide-gray-100 dark:divide-white/10';
    $warning = 'flex items-center gap-2 rounded-xl bg-warning-50 px-3 py-2 text-sm font-medium text-warning-700 ring-1 ring-warning-200 dark:bg-warning-500/10 dark:text-warning-400 dark:ring-warning-500/30';
    $archive = $details['archive'];
@endphp

<div class="space-y-6">
    @if ($details['changed_after_close'] !== 0)
        <div class="{{ $warning }}" role="status">
            <x-heroicon-o-exclamation-triangle class="h-4 w-4 shrink-0" />
            <span>{{ __('finance.details.changed_after_close', ['amount' => $isolate($money($details['changed_after_close']))]) }}</span>
        </div>
    @endif

    {{-- The shift beside the financial report of the same days --}}
    @if ($comparison !== null)
        @php($matches = collect($comparison['lines'])->every(fn (array $line): bool => $line['shift'] === $line['report']))
        <div class="{{ $card }}">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="{{ $title }}">{{ __('finance.details.comparison') }}</h2>
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        {{ __($comparison['from'] === $comparison['to'] ? 'finance.details.comparison_day' : 'finance.details.comparison_period', ['from' => $isolate($comparison['from']), 'to' => $isolate($comparison['to'])]) }}
                    </p>
                </div>
                <x-filament::badge :color="$matches ? 'success' : 'warning'" :icon="$matches ? 'heroicon-m-check-circle' : 'heroicon-m-exclamation-triangle'">
                    {{ __($matches ? 'finance.details.matches' : 'finance.details.differs') }}
                </x-filament::badge>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="{{ $headRow }}">
                            <th class="{{ $th }}">{{ __('finance.details.line') }}</th>
                            <th class="{{ $thEnd }}">{{ __('finance.details.in_shift') }}</th>
                            <th class="{{ $thEnd }}">{{ __('finance.details.in_report') }}</th>
                            <th class="{{ $thEnd }}">{{ __('finance.labels.difference') }}</th>
                        </tr>
                    </thead>
                    <tbody class="{{ $body }}">
                        @foreach ($comparison['lines'] as $line)
                            @php($difference = $line['shift'] - $line['report'])
                            <tr @class(['bg-gray-50 font-bold dark:bg-white/5' => $line['key'] === 'net'])>
                                <td class="{{ $td }}">{{ __('finance.details.lines.'.$line['key']) }}</td>
                                <td class="{{ $tdEnd }}">{{ $money($line['shift']) }}</td>
                                <td class="{{ $tdEnd }}">{{ $money($line['report']) }}</td>
                                <td @class([
                                    'whitespace-nowrap px-2 py-1.5 text-end font-semibold',
                                    'text-success-600 dark:text-success-400' => $difference === 0,
                                    'text-danger-600 dark:text-danger-400' => $difference !== 0,
                                ])>{{ $difference < 0 ? $isolate($money($difference)) : $money($difference) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($comparison['rows'] !== [])
                <h3 class="mt-4 text-sm font-bold text-gray-950 dark:text-white">
                    {{ __('finance.details.differences') }} ({{ number_format(count($comparison['rows'])) }})
                </h3>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="{{ $headRow }}">
                                <th class="{{ $th }}">{{ __('finance.details.time') }}</th>
                                <th class="{{ $th }}">{{ __('finance.details.kind') }}</th>
                                <th class="{{ $th }}">{{ __('finance.details.name') }}</th>
                                <th class="{{ $th }}">{{ __('finance.details.where') }}</th>
                                <th class="{{ $thEnd }}">{{ __('finance.details.amount') }}</th>
                            </tr>
                        </thead>
                        <tbody class="{{ $body }}">
                            @foreach ($comparison['rows'] as $row)
                                <tr>
                                    <td class="{{ $tdMuted }}">{{ $row->at }}</td>
                                    <td class="{{ $tdMuted }}">{{ __('finance.details.kinds.'.$row->kind) }}</td>
                                    <td class="{{ $td }}">{{ $canSee[$row->kind] ? $row->description : '—' }}</td>
                                    <td class="{{ $td }}">
                                        {{ match (true) {
                                            $row->side === 'shift' => __('finance.details.only_shift'),
                                            $row->shift_id !== null => __('finance.details.only_report_shift', ['shift' => $row->shift_id]),
                                            default => __('finance.details.only_report'),
                                        } }}
                                    </td>
                                    <td class="{{ $tdEnd }}">{{ $money($row->amount) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

    {{-- What was sold, laid out like the financial report --}}
    <div class="{{ $card }}">
        <h2 class="mb-3 {{ $title }}">{{ __('finance.details.sold') }}</h2>

        @if ($archive['groups'] === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('finance.details.empty') }}</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="{{ $headRow }}">
                            <th class="{{ $th }}">{{ __('reports.archive.name') }}</th>
                            <th class="{{ $th }}">{{ __('reports.archive.type') }}</th>
                            <th class="{{ $thEnd }}">{{ __('reports.archive.price') }}</th>
                            <th class="{{ $thEnd }}">{{ __('reports.archive.quantity') }}</th>
                            <th class="{{ $thEnd }}">{{ __('reports.archive.total') }}</th>
                        </tr>
                    </thead>
                    @foreach ($archive['groups'] as $group)
                        <tbody class="{{ $body }}">
                            @foreach ($group['rows'] as $row)
                                <tr>
                                    <td class="{{ $td }}">{{ $row->name }}</td>
                                    <td class="{{ $tdMuted }}">{{ $group['name'] }}</td>
                                    <td class="{{ $tdEnd }}">{{ $row->price === null ? '—' : $money($row->price) }}</td>
                                    <td class="{{ $tdEnd }}">{{ number_format($row->quantity) }}</td>
                                    <td class="{{ $tdEnd }}">{{ $money($row->total) }}</td>
                                </tr>
                            @endforeach
                            <tr class="bg-gray-50 dark:bg-white/5">
                                <td colspan="3" class="px-2 py-1.5 text-sm font-bold text-gray-950 dark:text-white">{{ __('reports.archive.group_total', ['group' => $group['name']]) }}</td>
                                <td class="{{ $tdEnd }}">{{ number_format($group['quantity']) }}</td>
                                <td class="{{ $tdEnd }}">{{ $money($group['total']) }}</td>
                            </tr>
                        </tbody>
                    @endforeach
                </table>
            </div>
            @if ($archive['discounts'] !== 0)
                <p class="mt-3 text-sm font-bold text-gray-950 dark:text-white">
                    {{ __('reports.archive.footer.discounts') }}: {{ $money($archive['discounts']) }}
                    — {{ __('reports.archive.footer.net') }}: {{ $money($archive['net']) }}
                </p>
            @endif
        @endif
    </div>

    {{-- Every record the shift counts --}}
    @if ($canSee['invoices'])
        <details class="{{ $card }}">
            <summary class="cursor-pointer {{ $title }}">
                {{ __('finance.details.invoices') }}
                ({{ __('finance.details.count_total', ['count' => number_format($details['invoices']->count()), 'total' => $money($details['totals']['invoices'])]) }})
            </summary>
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="{{ $headRow }}">
                            <th class="{{ $th }}">{{ __('finance.details.number') }}</th>
                            <th class="{{ $th }}">{{ __('finance.details.time') }}</th>
                            <th class="{{ $th }}">{{ __('finance.details.name') }}</th>
                            <th class="{{ $th }}">{{ __('finance.details.contents') }}</th>
                            <th class="{{ $th }}">{{ __('finance.labels.user') }}</th>
                            <th class="{{ $thEnd }}">{{ __('finance.details.amount') }}</th>
                        </tr>
                    </thead>
                    <tbody class="{{ $body }}">
                        @forelse ($details['invoices'] as $invoice)
                            <tr>
                                <td class="whitespace-nowrap px-2 py-1.5">
                                    <a href="{{ \App\Filament\Resources\InvoiceResource::getUrl('view', ['record' => $invoice]) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">#{{ $invoice->number }}</a>
                                </td>
                                <td class="{{ $tdMuted }}">{{ $invoice->created_at->format('Y-m-d H:i') }}</td>
                                <td class="{{ $td }}">
                                    {{ $invoice->beneficiary_name }}
                                    @if ($invoice->shift_id === null)
                                        <span class="text-xs text-gray-500 dark:text-gray-400">({{ __('finance.details.no_shift_invoice') }})</span>
                                    @endif
                                </td>
                                <td class="{{ $td }}">{{ implode('، ', $invoice->itemsSummary()) ?: '-' }}</td>
                                <td class="{{ $tdMuted }}">{{ $invoice->user?->name }}</td>
                                <td class="{{ $tdEnd }}">{{ $money((int) $invoice->total) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="{{ $tdMuted }}">{{ __('finance.details.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </details>
    @endif

    @if ($canSee['admissions'])
        <details class="{{ $card }}">
            <summary class="cursor-pointer {{ $title }}">
                {{ __('finance.details.admissions') }}
                ({{ __('finance.details.count_total', ['count' => number_format($details['entries']->count()), 'total' => $money($details['totals']['admissions'])]) }})
            </summary>
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="{{ $headRow }}">
                            <th class="{{ $th }}">{{ __('finance.details.time') }}</th>
                            <th class="{{ $th }}">{{ __('finance.details.name') }}</th>
                            <th class="{{ $th }}">{{ __('finance.details.admission_type') }}</th>
                            <th class="{{ $thEnd }}">{{ __('finance.details.amount') }}</th>
                        </tr>
                    </thead>
                    <tbody class="{{ $body }}">
                        @forelse ($details['entries'] as $entry)
                            <tr>
                                <td class="{{ $tdMuted }}">{{ $entry->entry_time->format('Y-m-d H:i') }}</td>
                                <td class="{{ $td }}">{{ $entry->student?->getFilamentName() ?? '—' }}</td>
                                <td class="{{ $tdMuted }}">{{ __('general.entry-types.'.$entry->entry_type) }}</td>
                                <td class="{{ $tdEnd }}">{{ $money(\App\Services\ShiftDetailsService::entryFee($entry)) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="{{ $tdMuted }}">{{ __('finance.details.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </details>
    @endif

    @if ($canSee['subscriptions'] && $details['subscriptions']->isNotEmpty())
        <details class="{{ $card }}">
            <summary class="cursor-pointer {{ $title }}">
                {{ __('finance.details.subscriptions') }}
                ({{ __('finance.details.count_total', ['count' => number_format($details['subscriptions']->count()), 'total' => $money($details['totals']['subscriptions'])]) }})
            </summary>
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-sm">
                    <tbody class="{{ $body }}">
                        @foreach ($details['subscriptions'] as $subscription)
                            <tr>
                                <td class="{{ $tdMuted }}">{{ $subscription->starts_on->format('Y-m-d') }}</td>
                                <td class="{{ $td }}">{{ $subscription->student?->getFilamentName() ?? '—' }}</td>
                                <td class="{{ $tdEnd }}">{{ $money((int) $subscription->amount) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    @endif

    @if ($canSee['expenses'])
        <details class="{{ $card }}">
            <summary class="cursor-pointer {{ $title }}">
                {{ __('finance.details.expenses') }}
                ({{ __('finance.details.count_total', ['count' => number_format($details['expenses']->count()), 'total' => $money($details['totals']['expenses'])]) }})
            </summary>
            <div class="mt-3 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="{{ $headRow }}">
                            <th class="{{ $th }}">{{ __('finance.labels.date') }}</th>
                            <th class="{{ $th }}">{{ __('finance.labels.type') }}</th>
                            <th class="{{ $th }}">{{ __('finance.labels.payee') }}</th>
                            <th class="{{ $th }}">{{ __('finance.labels.note') }}</th>
                            <th class="{{ $thEnd }}">{{ __('finance.details.amount') }}</th>
                        </tr>
                    </thead>
                    <tbody class="{{ $body }}">
                        @forelse ($details['expenses'] as $expense)
                            <tr>
                                <td class="{{ $tdMuted }}">{{ $expense->date->format('Y-m-d') }}</td>
                                <td class="{{ $tdMuted }}">{{ __('finance.expense_types.'.$expense->type->value) }}</td>
                                <td class="{{ $td }}">{{ $expense->payee }}</td>
                                <td class="{{ $td }}">{{ $expense->note ?: '-' }}</td>
                                <td class="{{ $tdEnd }}">{{ $money((int) $expense->amount) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="{{ $tdMuted }}">{{ __('finance.details.empty') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </details>
    @endif
</div>
