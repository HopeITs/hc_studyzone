@php
    use App\Enums\UserPermission;
    use App\Support\PermissionMatrix;

    $t = fn (string $key, array $r = []) => __('general.user_permissions.matrix.'.$key, $r);
    $role = $this->targetRole();
    $hasTarget = $role !== null;
    $editable = $this->canEditTarget();
    $pending = $hasTarget ? $this->pendingChanges() : [];
    $dirty = $pending !== [];

@endphp

<x-filament-panels::page>
<div class="flex flex-col gap-6" x-data data-dirty="{{ $dirty ? '1' : '0' }}"
    x-on:click.capture="if ($event.target.closest('[data-leave]') && $el.dataset.dirty === '1' && ! confirm(@js($t('unsaved_confirm')))) { $event.stopPropagation(); $event.preventDefault() }">
    {{-- Tabs --}}
    <nav class="flex flex-wrap gap-1 rounded-xl bg-gray-100 p-1 dark:bg-white/5" role="tablist">
        @foreach (['users' => 'heroicon-o-user', 'roles' => 'heroicon-o-user-group', 'history' => 'heroicon-o-clock'] as $key => $icon)
            <button type="button" role="tab" aria-selected="{{ $tab === $key ? 'true' : 'false' }}"
                wire:click="setTab('{{ $key }}')" data-leave
                @class([
                    'flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-medium transition',
                    'bg-white text-gray-950 shadow-sm dark:bg-gray-800 dark:text-white' => $tab === $key,
                    'text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200' => $tab !== $key,
                ])>
                <x-filament::icon :icon="$icon" class="h-5 w-5" />
                {{ $t('tabs.'.$key) }}
            </button>
        @endforeach
    </nav>

    @if ($tab === 'history')
        @include('filament.pages.user-permissions.history')
    @else
        <div class="grid gap-6 lg:grid-cols-[18rem_minmax(0,1fr)]">
            {{-- Picker --}}
            <aside class="flex flex-col gap-3 self-start rounded-xl bg-white p-3 ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10 lg:sticky lg:top-20">
                @if ($tab === 'users')
                    <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                        <x-filament::input type="search" wire:model.live.debounce.300ms="search" :placeholder="$t('search_users')" />
                    </x-filament::input.wrapper>
                    <x-filament::input.wrapper>
                        <x-filament::input.select wire:model.live="roleFilter">
                            <option value="managers">{{ $t('filter_managers') }}</option>
                            <option value="all">{{ $t('filter_all') }}</option>
                            @foreach (__('general.roles') as $value => $label)
                                @if ($value) <option value="{{ $value }}">{{ $label }}</option> @endif
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>

                    <ul class="-mx-1 flex max-h-[32rem] flex-col gap-0.5 overflow-y-auto">
                        @forelse ($this->users as $user)
                            @php $count = $this->userExceptionCount($user); @endphp
                            <li>
                                <button type="button" wire:click="selectUser({{ $user->id }})" data-leave
                                    @class([
                                        'w-full rounded-lg px-3 py-2 text-start transition',
                                        'bg-primary-50 ring-1 ring-primary-500/40 dark:bg-primary-500/10' => $userId === $user->id,
                                        'hover:bg-gray-50 dark:hover:bg-white/5' => $userId !== $user->id,
                                    ])>
                                    <div class="truncate text-sm font-medium text-gray-950 dark:text-white">{{ $user->name }}</div>
                                    <div class="mt-0.5 flex items-center justify-between gap-2 text-xs text-gray-500 dark:text-gray-400">
                                        <span class="truncate">{{ __('general.roles.'.$user->role) }}@if ($user->center) · {{ $user->center->name }}@elseif ($user->city) · {{ $user->city->name }}@endif</span>
                                        @if ($count)
                                            <span class="shrink-0 rounded-full bg-info-50 px-2 py-0.5 text-[11px] font-medium text-info-700 dark:bg-info-500/10 dark:text-info-400">{{ $t('exceptions', ['count' => $count]) }}</span>
                                        @endif
                                    </div>
                                </button>
                            </li>
                        @empty
                            <li class="px-3 py-6 text-center text-sm text-gray-500">{{ $t('no_users') }}</li>
                        @endforelse
                    </ul>
                @else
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
                @endif
            </aside>

            {{-- Matrix --}}
            <section class="min-w-0">
                @if (! $hasTarget)
                    <div class="flex flex-col items-center justify-center gap-3 rounded-xl border border-dashed border-gray-300 px-6 py-20 text-center dark:border-white/15">
                        <x-filament::icon icon="heroicon-o-shield-check" class="h-10 w-10 text-gray-400" />
                        <div class="text-base font-medium text-gray-950 dark:text-white">{{ $t($tab === 'users' ? 'pick_user' : 'pick_role') }}</div>
                        <p class="max-w-md text-sm text-gray-500 dark:text-gray-400">{{ $t($tab === 'users' ? 'pick_user_hint' : 'pick_role_hint') }}</p>
                    </div>
                @else
                    @include('filament.pages.user-permissions.matrix')
                @endif
            </section>
        </div>
    @endif

    @if ($hasTarget)
        @include('filament.pages.user-permissions.modals')
    @endif
</div>
</x-filament-panels::page>
