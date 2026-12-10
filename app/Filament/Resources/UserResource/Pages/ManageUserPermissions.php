<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Concerns\EditsPermissionMatrix;
use App\Filament\Resources\UserResource;
use App\Models\User;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;

/** One account's permissions tab: editable by the general admin, readable by a city admin for their own users. */
class ManageUserPermissions extends Page
{
    use EditsPermissionMatrix;
    use InteractsWithRecord;

    protected static string $resource = UserResource::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected string $view = 'filament.resources.user-resource.pages.manage-user-permissions';

    public static function getNavigationLabel(): string
    {
        return __('general.user_permissions.matrix.tabs.permissions');
    }

    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        return $record instanceof User && UserResource::canViewPermissions($record);
    }

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        abort_unless(UserResource::canViewPermissions($this->record), 403);

        $this->tab = 'users';
        $this->userId = $this->record->getKey();
        $this->loadMatrix();
    }

    public function getTitle(): string
    {
        return $this->record->name;
    }

    protected function mayViewPermissions(): bool
    {
        return UserResource::canViewPermissions($this->record);
    }
}
