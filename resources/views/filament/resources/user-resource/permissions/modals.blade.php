@php $hasSensitive = collect($pending)->contains('sensitive', true); @endphp

<x-filament::modal id="review-permissions" width="lg" :heading="$t('review_title', ['target' => $this->targetLabel()])">
    @if ($pending === [])
        <p class="text-sm text-gray-500">{{ $t('review_empty') }}</p>
    @else
        @if ($tab === 'roles')
            @php $reach = $this->roleReach(); @endphp
            <p class="text-sm text-gray-600 dark:text-gray-300">{{ $t('role_reach', ['users' => $reach['users'], 'exceptions' => $reach['with_exceptions']]) }}</p>
        @endif

        <ul class="flex max-h-80 flex-col divide-y divide-gray-100 overflow-y-auto rounded-lg ring-1 ring-gray-950/5 dark:divide-white/5 dark:ring-white/10">
            @foreach ($pending as $change)
                <li class="flex items-center gap-3 px-3 py-2 text-sm">
                    <span @class([
                        'grid h-6 w-6 shrink-0 place-items-center rounded-full text-white',
                        'bg-success-500' => $change['on'],
                        'bg-danger-500' => ! $change['on'],
                    ])>
                        <x-filament::icon :icon="$change['on'] ? 'heroicon-m-plus' : 'heroicon-m-minus'" class="h-4 w-4" />
                    </span>
                    <span class="min-w-0 flex-1">
                        <span class="font-medium text-gray-950 dark:text-white">{{ $change['label'] }}</span>
                        <span class="text-xs text-gray-500"> · {{ $change['module'] }}</span>
                    </span>
                    @if ($change['sensitive'])
                        <x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-4 w-4 shrink-0 text-warning-500" />
                    @endif
                </li>
            @endforeach
        </ul>

        @if ($hasSensitive)
            <div class="flex gap-2 rounded-lg bg-warning-50 px-3 py-2 text-sm text-warning-800 dark:bg-warning-500/10 dark:text-warning-300">
                <x-filament::icon icon="heroicon-m-exclamation-triangle" class="h-5 w-5 shrink-0" />
                {{ $t('review_sensitive_warning') }}
            </div>
        @endif

        <label class="flex flex-col gap-1.5">
            <span class="text-sm font-medium text-gray-950 dark:text-white">{{ $t('reason') }}</span>
            <x-filament::input.wrapper :valid="! $errors->has('reason')">
                <x-filament::input type="text" wire:model="reason" maxlength="500" :placeholder="$t('reason_placeholder')" />
            </x-filament::input.wrapper>
            @error('reason') <span class="text-xs text-danger-600">{{ $message }}</span> @enderror
        </label>
    @endif

    <x-slot name="footerActions">
        <x-filament::button wire:click="save" :disabled="$pending === []" wire:loading.attr="disabled" wire:target="save">{{ $t('confirm_save') }}</x-filament::button>
        <x-filament::button color="gray" x-on:click="close">{{ $t('back') }}</x-filament::button>
    </x-slot>
</x-filament::modal>

<x-filament::modal id="view-as" width="2xl" :heading="$t('view_as_title', ['target' => $this->targetLabel()])" :description="$t('view_as_description', ['scope' => $this->scopeLabel()])">
    @php $summary = $this->effectiveSummary(); @endphp
    @if ($summary === [])
        <p class="text-sm text-gray-500">{{ $t('view_as_empty') }}</p>
    @else
        <div class="grid gap-3 sm:grid-cols-2">
            @foreach ($summary as $item)
                <div class="rounded-lg p-3 ring-1 ring-gray-950/5 dark:ring-white/10">
                    <div class="flex items-center gap-2 text-sm font-medium text-gray-950 dark:text-white">
                        <x-filament::icon icon="heroicon-m-folder-open" class="h-4 w-4 text-primary-500" />
                        {{ $item['module'] }}
                    </div>
                    <div class="mt-2 flex flex-wrap gap-1">
                        @foreach ($item['actions'] as $action)
                            <span class="rounded-md bg-gray-100 px-1.5 py-0.5 text-xs text-gray-700 dark:bg-white/5 dark:text-gray-300">{{ $action }}</span>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    @endif
    @if ($dirty)
        <p class="text-xs text-gray-500">{{ $t('view_as_unsaved') }}</p>
    @endif
</x-filament::modal>
