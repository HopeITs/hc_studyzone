@php
    $cell = 'padding: .5rem .75rem; text-align: start; vertical-align: top;';
    $box = 'border: 1px solid rgba(128, 128, 128, .3); border-radius: .5rem; overflow-x: auto; margin-top: .5rem;';
    $warning = 'border: 1px solid #d97706; border-radius: .5rem; padding: .75rem 1rem; background: rgba(217, 119, 6, .1); overflow-x: auto;';
    $money = fn (int $amount): string => \Illuminate\Support\Number::format($amount);
@endphp

<div style="display: grid; gap: 1.25rem; font-size: .875rem;">
    @if ($preview['missing_entry_days'] > 0)
        <div style="{{ $warning }}">
            {{ __('invoices.legacy_import.preview.missing_entries', [
                'days' => $preview['missing_entry_days'],
                'total' => $money($preview['missing_entry_total']),
            ]) }}
        </div>
    @endif

    @if ($preview['item_overlap_days'] > 0)
        <div style="{{ $warning }}">
            {{ __('invoices.legacy_import.preview.item_overlap', [
                'days' => $preview['item_overlap_days'],
                'total' => $money($preview['item_overlap_total']),
            ]) }}
        </div>
    @endif

    @foreach (['imported', 'on_dashboard', 'excluded'] as $side)
        <div>
            <strong>{{ __('invoices.legacy_import.preview.'.$side, ['total' => $money($preview[$side.'_total'])]) }}</strong>

            @if ($preview[$side] === [])
                <p>{{ __('invoices.legacy_import.preview.none_'.$side) }}</p>
            @else
                <div style="{{ $box }}">
                    <table style="width: 100%;">
                        <thead>
                            <tr>
                                @foreach (['section', 'items', 'quantity', 'total'] as $column)
                                    <th style="{{ $cell }}">{{ __('invoices.legacy_import.preview.'.$column) }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($preview[$side] as $row)
                                <tr style="border-top: 1px solid rgba(128, 128, 128, .2);">
                                    <td style="{{ $cell }}">{{ $row['section'] !== '' ? $row['section'] : '—' }}</td>
                                    <td style="{{ $cell }}">
                                        {{ implode('، ', $row['names']) }}
                                        @if ($row['more'] > 0)
                                            {{ __('invoices.legacy_import.preview.more', ['count' => $row['more']]) }}
                                        @endif
                                    </td>
                                    <td style="{{ $cell }}">{{ $money($row['quantity']) }}</td>
                                    <td style="{{ $cell }}">{{ $money($row['total']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endforeach
</div>
