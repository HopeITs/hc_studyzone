<details class="rounded-lg border p-3">
    <summary class="cursor-pointer font-medium">{{ __('general.center_rooms.title') }}</summary>

    @forelse (collect($rooms)->groupBy(fn ($room) => $room->is_rest_area ? 'rest' : 'rooms')->sortKeysDesc() as $group => $items)
        @if ($group === 'rest')
            <h4 class="mt-3 font-medium">{{ __('general.center_rooms.rest') }}</h4>
        @endif
        <ul class="mt-2 divide-y">
            @foreach ($items as $room)
                <li class="flex items-center justify-between gap-3 py-2">
                    <bdi>{{ $room->name }}</bdi>
                    <span>{{ __('general.center_rooms.seats', ['count' => $room->seat_capacity]) }}</span>
                </li>
            @endforeach
        </ul>
    @empty
        <p class="mt-2 text-sm">{{ __('general.center_rooms.empty') }}</p>
    @endforelse
</details>
