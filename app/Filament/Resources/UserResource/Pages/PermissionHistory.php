<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use Filament\Resources\Pages\Page;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Spatie\Activitylog\Models\Activity;

/** The history tab of the users page: every saved permission change, newest first. */
class PermissionHistory extends Page
{
    protected static string $resource = UserResource::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    protected string $view = 'filament.resources.user-resource.pages.permission-history';

    public static function getNavigationLabel(): string
    {
        return __('general.user_permissions.matrix.tabs.history');
    }

    public static function canAccess(array $parameters = []): bool
    {
        return UserResource::canEditPermissions();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function getTitle(): string
    {
        return __('general.user_permissions.matrix.history_title');
    }

    public function getSubNavigation(): array
    {
        return UserResource::listSubNavigation($this);
    }

    #[Computed]
    public function history(): Collection
    {
        return Activity::query()
            ->where('log_name', UserResource::PERMISSIONS_LOG)
            ->with('causer')
            ->latest('id')
            ->limit(50)
            ->get();
    }
}
