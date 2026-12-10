@php
    $t = fn (string $key, array $r = []) => __('general.user_permissions.matrix.'.$key, $r);
@endphp

<x-filament-panels::page>
    @include('filament.resources.user-resource.permissions.history')
</x-filament-panels::page>
