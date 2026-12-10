@php
    $t = fn (string $key, array $r = []) => __('general.user_permissions.matrix.'.$key, $r);
@endphp

<x-filament-panels::page>
    <div class="grid gap-6 lg:grid-cols-[18rem_minmax(0,1fr)]">
        {{-- Role picker --}}
        <aside class="flex flex-col gap-3 self-start rounded-xl bg-white p-3 ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10 lg:sticky lg:top-20">
            <ul class="-mx-1 flex flex-col gap-0.5">
                @foreach ($this->roleSummaries() as $summary)
                    <li>
                        <button type="button" wire:click="selectRole({{ $summary['role'] }})" data-leave
                            @class([
                                'w-full rounded-lg px-3 py-2 text-start transition',
                                'bg-primary-50 ring-1 ring-primary-500/40 dark:bg-primary-500/10' => $roleId === $summary['role'],
                                'hover:bg-gray-50 dark:hover:bg-white/5' => $roleId !== $summary['role'],
                            ])>
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-sm font-medium text-gray-950 dark:text-white">{{ __('general.roles.'.$summary['role']) }}</span>
                                @unless ($summary['editable'])
                                    <x-filament::icon icon="heroicon-m-lock-closed" class="h-4 w-4 text-gray-400" />
                                @endunless
                            </div>
                            <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                {{ $t('users_count', ['count' => $summary['users']]) }}@if ($summary['exceptions']) · {{ $t('changed_from_default', ['count' => $summary['exceptions']]) }}@endif
                            </div>
                        </button>
                    </li>
                @endforeach
            </ul>
        </aside>

        {{-- Matrix --}}
        <section class="min-w-0">
            @if ($roleId === null)
                <div class="flex flex-col items-center justify-center gap-3 rounded-xl border border-dashed border-gray-300 px-6 py-20 text-center dark:border-white/15">
                    <x-filament::icon icon="heroicon-o-shield-check" class="h-10 w-10 text-gray-400" />
                    <div class="text-base font-medium text-gray-950 dark:text-white">{{ $t('pick_role') }}</div>
                    <p class="max-w-md text-sm text-gray-500 dark:text-gray-400">{{ $t('pick_role_hint') }}</p>
                </div>
            @else
                @include('filament.resources.user-resource.permissions.editor')
            @endif
        </section>
    </div>
</x-filament-panels::page>
