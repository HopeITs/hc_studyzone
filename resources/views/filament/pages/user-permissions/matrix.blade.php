@php
    use App\Enums\UserPermission;
    use App\Support\PermissionMatrix;

    $exceptionTotal = $this->exceptionCount();

    $cell = function (UserPermission $permission) use ($editable, $t) {
        $on = (bool) ($this->choices[$permission->value] ?? false);
        $reason = PermissionMatrix::unavailableReason($permission, $this->targetRole());
        $exception = $this->isException($permission);

        return compact('on', 'reason', 'exception');
    };
@endphp

<div class="flex flex-col gap-4" x-data="{ q: '' }">
    {{-- Target header --}}
    <div class="flex flex-wrap items-start justify-between gap-4 rounded-xl bg-white p-4 ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
                <h2 class="text-lg font-semibold text-gray-950 dark:text-white">
                    {{ $tab === 'roles' ? __('general.roles.'.$roleId) : $this->target->name }}
                </h2>
                @if ($tab === 'users')
                    <x-filament::badge color="gray">{{ __('general.roles.'.$this->target->role) }}</x-filament::badge>
                @endif
            </div>
            <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-gray-500 dark:text-gray-400">
                <span class="inline-flex items-center gap-1.5">
                    <x-filament::icon icon="heroicon-m-map-pin" class="h-4 w-4" />
                    {{ $t('scope_label') }}
                    <span class="font-medium text-gray-800 dark:text-gray-200">{{ $this->scopeLabel() }}</span>
                </span>
                @if ($tab === 'roles')
                    @php $reach = $this->roleReach(); @endphp
                    <span class="inline-flex items-center gap-1.5">
                        <x-filament::icon icon="heroicon-m-users" class="h-4 w-4" />
                        {{ $t('role_reach', ['users' => $reach['users'], 'exceptions' => $reach['with_exceptions']]) }}
                    </span>
                @endif
            </div>
        </div>

        <div class="flex flex-wrap gap-2">
            @if ($editable)
                <x-filament::dropdown placement="bottom-end">
                    <x-slot name="trigger">
                        <x-filament::button color="gray" size="sm" icon="heroicon-m-sparkles">{{ $t('presets') }}</x-filament::button>
                    </x-slot>
                    <x-filament::dropdown.list>
                        <x-filament::dropdown.list.item wire:click="applyPreset('inherit')" icon="heroicon-m-arrow-uturn-left">{{ $t($tab === 'roles' ? 'preset_default' : 'preset_inherit') }}</x-filament::dropdown.list.item>
                        <x-filament::dropdown.list.item wire:click="applyPreset('read_only')" icon="heroicon-m-eye">{{ $t('preset_read_only') }}</x-filament::dropdown.list.item>
                        <x-filament::dropdown.list.item wire:click="applyPreset('full')" icon="heroicon-m-check-badge">{{ $t('preset_full') }}</x-filament::dropdown.list.item>
                        <x-filament::dropdown.list.item wire:click="applyPreset('none')" icon="heroicon-m-no-symbol" color="danger">{{ $t('preset_none') }}</x-filament::dropdown.list.item>
                    </x-filament::dropdown.list>
                </x-filament::dropdown>

                @if ($tab === 'users')
                    <x-filament::dropdown placement="bottom-end" max-height="20rem">
                        <x-slot name="trigger">
                            <x-filament::button color="gray" size="sm" icon="heroicon-m-document-duplicate">{{ $t('copy_from') }}</x-filament::button>
                        </x-slot>
                        <x-filament::dropdown.list>
                            @foreach ($this->copySources() as $source)
                                <x-filament::dropdown.list.item wire:click="copyFrom({{ $source->id }})">
                                    {{ $source->name }} <span class="text-xs text-gray-400">· {{ __('general.roles.'.$source->role) }}</span>
                                </x-filament::dropdown.list.item>
                            @endforeach
                        </x-filament::dropdown.list>
                    </x-filament::dropdown>
                @endif
            @endif

            <x-filament::button color="gray" size="sm" icon="heroicon-m-eye" x-on:click="$dispatch('open-modal', { id: 'view-as' })">
                {{ $t($tab === 'roles' ? 'view_as_role' : 'view_as') }}
            </x-filament::button>
        </div>
    </div>

    @unless ($editable)
        <div class="flex items-center gap-2 rounded-lg bg-gray-50 px-4 py-3 text-sm text-gray-600 ring-1 ring-gray-950/5 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10">
            <x-filament::icon icon="heroicon-m-lock-closed" class="h-5 w-5 shrink-0 text-gray-400" />
            {{ __('general.user_permissions.read_only_role') }}
        </div>
    @endunless

    {{-- Search + legend --}}
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="w-full sm:w-72">
            <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                <x-filament::input type="search" x-model="q" :placeholder="$t('search_permissions')" />
            </x-filament::input.wrapper>
        </div>
        <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
            <span class="inline-flex items-center gap-1.5"><span class="grid h-4 w-4 place-items-center rounded bg-success-500 text-white"><x-filament::icon icon="heroicon-m-check" class="h-3 w-3" /></span>{{ $t('legend_on') }}</span>
            <span class="inline-flex items-center gap-1.5"><span class="h-4 w-4 rounded ring-1 ring-inset ring-gray-300 dark:ring-white/20"></span>{{ $t('legend_off') }}</span>
            <span class="inline-flex items-center gap-1.5"><span class="h-4 w-4 rounded ring-2 ring-info-500"></span>{{ $t($tab === 'roles' ? 'legend_changed' : 'legend_exception') }}</span>
            <span class="inline-flex items-center gap-1.5"><span class="h-4 w-4 rounded bg-gray-100 dark:bg-white/5" style="background-image: repeating-linear-gradient(45deg, transparent 0 3px, rgb(156 163 175 / .35) 3px 4px)"></span>{{ $t('legend_unavailable') }}</span>
            <span class="inline-flex items-center gap-1.5"><x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-4 w-4 text-warning-500" />{{ $t('sensitive') }}</span>
        </div>
    </div>

    {{-- Sections --}}
    <div wire:loading.class="opacity-60" wire:target="toggle,toggleModule,applyPreset,copyFrom,discard" class="flex flex-col gap-4 transition-opacity">
        @foreach (PermissionMatrix::sections() as $sectionKey => $modules)
            @php
                $sectionLabels = collect($modules)->flatMap(fn ($m, $k) => [$t('modules.'.$k), ...collect([...array_values($m['columns']), ...$m['extras']])->map(fn ($p) => PermissionMatrix::label($p))])->implode(' ');
            @endphp
            <div class="overflow-hidden rounded-xl bg-white ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10"
                wire:key="section-{{ $sectionKey }}" x-show="! q || @js($sectionLabels).includes(q)">
                <table class="w-full table-fixed text-sm">
                    <colgroup>
                        <col />
                        @foreach (PermissionMatrix::COLUMNS as $c) <col class="w-14 sm:w-20" /> @endforeach
                    </colgroup>
                    <thead class="bg-gray-50 dark:bg-white/5">
                        <tr>
                            <th class="px-4 py-2.5 text-start text-xs font-semibold uppercase tracking-wide text-gray-600 dark:text-gray-300">{{ $t('sections.'.$sectionKey) }}</th>
                            @foreach (PermissionMatrix::COLUMNS as $column)
                                <th class="px-1 py-2.5 text-center text-xs font-medium text-gray-500 dark:text-gray-400">{{ $t('columns.'.$column) }}</th>
                            @endforeach
                        </tr>
                    </thead>
                        @foreach ($modules as $moduleKey => $module)
                            @php
                                $all = [...array_values($module['columns']), ...$module['extras']];
                                $labels = collect($all)->map(fn ($p) => PermissionMatrix::label($p))->push($t('modules.'.$moduleKey))->implode(' ');
                                $moduleExceptions = collect($all)->filter(fn ($p) => $this->isException($p))->count();
                                $extrasOn = collect($module['extras'])->filter(fn ($p) => ($this->choices[$p->value] ?? false) && $this->isAvailable($p))->count();
                                $sensitive = PermissionMatrix::isSensitive($moduleKey);
                            @endphp
                            <tbody x-data="{ open: false }" x-show="! q || @js($labels).includes(q)" wire:key="row-{{ $moduleKey }}" class="border-t border-gray-100 first:border-t-0 dark:border-white/5">
                            <tr class="align-top">
                                <td class="px-4 py-2.5">
                                    <div class="flex items-center gap-2">
                                        <span class="font-medium text-gray-950 dark:text-white">{{ $t('modules.'.$moduleKey) }}</span>
                                        @if ($sensitive)
                                            <span title="{{ $t('sensitive_hint') }}"><x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-4 w-4 text-warning-500" /></span>
                                        @endif
                                        @if ($moduleExceptions)
                                            <span class="rounded-full bg-info-50 px-1.5 text-[11px] font-medium text-info-700 dark:bg-info-500/10 dark:text-info-400">{{ $moduleExceptions }}</span>
                                        @endif
                                    </div>
                                    @if ($module['extras'])
                                        <button type="button" x-on:click="open = ! open" class="mt-1 inline-flex items-center gap-1 text-xs text-primary-700 hover:underline dark:text-primary-400">
                                            <x-filament::icon icon="heroicon-m-chevron-down" class="h-3.5 w-3.5 transition" x-bind:class="open && 'rotate-180'" />
                                            {{ $t('extras', ['on' => $extrasOn, 'total' => count($module['extras'])]) }}
                                        </button>
                                    @endif
                                </td>
                                @foreach (PermissionMatrix::COLUMNS as $column)
                                    <td class="px-1 py-2.5 text-center">
                                        @isset($module['columns'][$column])
                                            @php $p = $module['columns'][$column]; $c = $cell($p); @endphp
                                            <button type="button"
                                                @if ($editable && ! $c['reason']) wire:click="toggle('{{ $p->value }}')" @else disabled @endif
                                                aria-pressed="{{ $c['on'] ? 'true' : 'false' }}"
                                                aria-label="{{ PermissionMatrix::label($p) }}"
                                                title="{{ PermissionMatrix::label($p) }}{{ $c['reason'] ? ' — '.$c['reason'] : ($c['exception'] ? ' — '.$t($tab === 'roles' ? 'legend_changed' : 'legend_exception') : '') }}"
                                                @if ($c['reason']) style="background-image: repeating-linear-gradient(45deg, transparent 0 4px, rgb(156 163 175 / .3) 4px 5px)" @endif
                                                @class([
                                                    'mx-auto grid h-8 w-8 place-items-center rounded-lg transition',
                                                    'cursor-not-allowed bg-gray-100 dark:bg-white/5' => $c['reason'],
                                                    'bg-success-500 text-white hover:bg-success-600' => ! $c['reason'] && $c['on'],
                                                    'ring-1 ring-inset ring-gray-300 hover:bg-gray-50 hover:ring-gray-400 dark:ring-white/15 dark:hover:bg-white/5' => ! $c['reason'] && ! $c['on'],
                                                    'outline outline-2 outline-offset-2 outline-info-500' => $c['exception'],
                                                    'cursor-default' => ! $editable,
                                                ])>
                                                @if ($c['on'] && ! $c['reason'])
                                                    <x-filament::icon icon="heroicon-m-check" class="h-5 w-5" />
                                                @endif
                                            </button>
                                        @else
                                            <span class="text-gray-300 dark:text-gray-600">—</span>
                                        @endisset
                                    </td>
                                @endforeach
                            </tr>
                            @if ($module['extras'])
                                <tr x-show="open || q" x-cloak>
                                    <td colspan="6" class="px-4 pb-3">
                                        <div class="flex flex-wrap gap-1.5 rounded-lg bg-gray-50 p-2.5 dark:bg-white/5">
                                            @foreach ($module['extras'] as $extra)
                                                @php $c = $cell($extra); @endphp
                                                <button type="button"
                                                    @if ($editable && ! $c['reason']) wire:click="toggle('{{ $extra->value }}')" @else disabled @endif
                                                    title="{{ $c['reason'] ?? ($c['exception'] ? $t($tab === 'roles' ? 'legend_changed' : 'legend_exception') : '') }}"
                                                    @class([
                                                        'inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-xs font-medium transition',
                                                        'cursor-not-allowed bg-gray-100 text-gray-400 line-through dark:bg-white/5 dark:text-gray-500' => $c['reason'],
                                                        'bg-success-50 text-success-700 ring-1 ring-success-600/30 dark:bg-success-500/10 dark:text-success-400' => ! $c['reason'] && $c['on'],
                                                        'text-gray-600 ring-1 ring-gray-300 hover:bg-gray-50 dark:text-gray-300 dark:ring-white/15 dark:hover:bg-white/5' => ! $c['reason'] && ! $c['on'],
                                                        'outline outline-2 outline-offset-1 outline-info-500' => $c['exception'],
                                                    ])>
                                                    <x-filament::icon :icon="$c['on'] && ! $c['reason'] ? 'heroicon-m-check' : 'heroicon-m-plus'" class="h-3.5 w-3.5" />
                                                    {{ PermissionMatrix::label($extra) }}
                                                </button>
                                            @endforeach
                                        </div>
                                    </td>
                                </tr>
                            @endif
                            </tbody>
                        @endforeach
                </table>
            </div>
        @endforeach
    </div>

    <p class="text-xs text-gray-500 dark:text-gray-400">{{ $t('dependency_hint') }}</p>

    {{-- Save bar --}}
    @if ($editable)
        <div class="sticky bottom-3 z-10">
            <div @class([
                'flex flex-wrap items-center justify-between gap-3 rounded-xl px-4 py-3 ring-1 shadow-lg transition',
                'bg-white ring-gray-950/10 dark:bg-gray-800 dark:ring-white/10' => ! $dirty,
                'bg-primary-50 ring-primary-500/40 dark:bg-gray-800 dark:ring-primary-500/50' => $dirty,
            ])>
                <div class="text-sm">
                    @if ($dirty)
                        <span class="font-medium text-gray-950 dark:text-white">{{ $t('pending', ['count' => count($pending)]) }}</span>
                    @else
                        <span class="text-gray-500 dark:text-gray-400">{{ $t('no_pending') }}</span>
                    @endif
                    <span class="text-gray-500 dark:text-gray-400">· {{ $t($tab === 'roles' ? 'changed_total' : 'exceptions_total', ['count' => $exceptionTotal]) }}</span>
                </div>
                <div class="flex gap-2">
                    @if ($dirty)
                        <x-filament::button color="gray" size="sm" wire:click="discard">{{ $t('discard') }}</x-filament::button>
                    @endif
                    <x-filament::button size="sm" icon="heroicon-m-check" :disabled="! $dirty" x-on:click="$dispatch('open-modal', { id: 'review-permissions' })">
                        {{ $t('review_save') }}
                    </x-filament::button>
                </div>
            </div>
        </div>
    @endif
</div>
