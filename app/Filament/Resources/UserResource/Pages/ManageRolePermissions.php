<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\Pages;

use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Filament\Concerns\EditsPermissionMatrix;
use App\Filament\Resources\UserResource;
use App\Models\RolePermission;
use App\Models\User;
use Filament\Resources\Pages\Page;

/** The roles tab of the users page: what every holder of a role gets by default. */
class ManageRolePermissions extends Page
{
    use EditsPermissionMatrix;

    protected static string $resource = UserResource::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    protected string $view = 'filament.resources.user-resource.pages.manage-role-permissions';

    public static function getNavigationLabel(): string
    {
        return __('general.user_permissions.matrix.tabs.roles');
    }

    public static function canAccess(array $parameters = []): bool
    {
        return UserResource::canEditPermissions();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->tab = 'roles';
    }

    public function getTitle(): string
    {
        return __('general.user_permissions.roles_title');
    }

    public function getSubNavigation(): array
    {
        return UserResource::listSubNavigation($this);
    }

    public function selectRole(int $role): void
    {
        $this->authorizePermissionsAccess();
        abort_unless(Roles::tryFrom($role) !== null, 422);

        $this->roleId = $role;
        $this->loadMatrix();
    }

    /** @return list<array{role: int, users: int, exceptions: int, editable: bool}> */
    public function roleSummaries(): array
    {
        $counts = User::query()->selectRaw('role, count(*) as c')->groupBy('role')->pluck('c', 'role');

        return collect(Roles::cases())
            ->reject(fn (Roles $role): bool => $role === Roles::Unknown)
            ->map(fn (Roles $role): array => [
                'role' => $role->value,
                'users' => (int) ($counts[$role->value] ?? 0),
                'exceptions' => count(RolePermission::overridesFor($role->value)),
                'editable' => UserPermission::supportsOverrides($role->value),
            ])->values()->all();
    }

    protected function mayViewPermissions(): bool
    {
        return static::canAccess();
    }
}
