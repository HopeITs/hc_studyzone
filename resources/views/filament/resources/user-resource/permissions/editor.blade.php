{{-- The permissions matrix for the open target, with its review and preview modals. --}}
@php
    $t = fn (string $key, array $r = []) => __('general.user_permissions.matrix.'.$key, $r);
    $role = $this->targetRole();
    $editable = $this->canEditTarget();
    $pending = $this->pendingChanges();
    $dirty = $pending !== [];
@endphp

{{-- Ask before leaving with unsaved changes: tabs, links and the role list all count. --}}
<div data-dirty="{{ $dirty ? '1' : '0' }}"
    x-data
    x-on:click.window.capture="if ($el.dataset.dirty === '1' && $event.target.closest('a[href], [data-leave]') && ! confirm(@js($t('unsaved_confirm')))) { $event.preventDefault(); $event.stopImmediatePropagation() }">
    @include('filament.resources.user-resource.permissions.matrix')
    @include('filament.resources.user-resource.permissions.modals')
</div>
