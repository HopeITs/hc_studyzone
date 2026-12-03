<div class="flex flex-col gap-3">
    @forelse ($this->history as $entry)
        @php
            $changes = $entry->properties['changes'] ?? [];
            $reason = $entry->properties['reason'] ?? null;
        @endphp
        <article class="rounded-xl bg-white p-4 ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10" wire:key="log-{{ $entry->id }}">
            <header class="flex flex-wrap items-center justify-between gap-2">
                <div class="text-sm">
                    <span class="font-medium text-gray-950 dark:text-white">{{ $entry->causer?->name ?? '—' }}</span>
                    <span class="text-gray-500 dark:text-gray-400">{{ $t('history_changed') }}</span>
                    <span class="font-medium text-gray-950 dark:text-white">{{ $entry->properties['target'] ?? '—' }}</span>
                </div>
                <time class="text-xs text-gray-500 dark:text-gray-400" datetime="{{ $entry->created_at->toIso8601String() }}" title="{{ $entry->created_at->format('Y-m-d H:i') }}">
                    {{ $entry->created_at->diffForHumans() }}
                </time>
            </header>
            <div class="mt-3 flex flex-wrap gap-1.5">
                @foreach ($changes as $change)
                    <span @class([
                        'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium',
                        'bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-400' => $change['on'],
                        'bg-danger-50 text-danger-700 dark:bg-danger-500/10 dark:text-danger-400' => ! $change['on'],
                    ])>
                        {{ $change['on'] ? '+' : '−' }} {{ $change['label'] }}
                        <span class="opacity-70">· {{ $change['module'] }}</span>
                    </span>
                @endforeach
            </div>
            @if ($reason)
                <p class="mt-3 border-s-2 border-gray-200 ps-3 text-sm text-gray-600 dark:border-white/10 dark:text-gray-300">{{ $reason }}</p>
            @endif
        </article>
    @empty
        <div class="rounded-xl border border-dashed border-gray-300 px-6 py-16 text-center text-sm text-gray-500 dark:border-white/15">{{ $t('history_empty') }}</div>
    @endforelse
</div>
