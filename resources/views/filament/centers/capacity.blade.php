@php
    $capacity = $center?->seat_capacity;
    $rooms = $center?->rooms->where('is_rest_area', false);
    $difference = $capacity !== null && $rooms?->isNotEmpty()
        ? abs($capacity - $rooms->sum('seat_capacity'))
        : 0;
@endphp

<div>
    <div class="text-sm font-medium">{{ __('general.center_rooms.capacity') }}</div>
    <div @class(['mt-2 rounded-lg border px-3 py-2', 'text-danger-600 dark:text-danger-400' => $difference > 0])>
        {{ $capacity ?? __('general.labels.equipment_unknown') }}
    </div>
    @if ($difference > 0)
        <p class="mt-2 text-sm text-danger-600 dark:text-danger-400">
            {{ __('general.center_rooms.mismatch', ['count' => $difference]) }}
        </p>
    @endif
</div>
