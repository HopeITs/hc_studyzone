<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Filament\Resources\UserResource;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\PermissionMatrix;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * The permissions matrix for one target: a user ($tab 'users') or a role
 * ($tab 'roles'). Every cell shows the effective value; a cell that differs
 * from what the target inherits is an exception, and only exceptions are
 * stored. Turning an action on also turns on what it needs, and turning one
 * off turns off what needs it.
 *
 * Used by the user's permissions tab and the roles tab of the users page.
 * Only the general admin may change anything (UserResource::canEditPermissions()).
 */
trait EditsPermissionMatrix
{
    #[Locked]
    public string $tab = 'users';

    #[Locked]
    public ?int $userId = null;

    #[Locked]
    public ?int $roleId = null;

    /** @var array<string, bool> effective value per permission, as edited */
    #[Locked]
    public array $choices = [];

    /** @var array<string, bool> effective values as last loaded or saved */
    #[Locked]
    public array $saved = [];

    public string $reason = '';

    /** Whether the signed-in user may look at this page's target at all. */
    abstract protected function mayViewPermissions(): bool;

    public function toggle(string $value): void
    {
        $permission = $this->editablePermission($value);

        $this->set($permission, ! ($this->choices[$permission->value] ?? false));
    }

    /** Turns a whole module on (every available action) or off. */
    public function toggleModule(string $module, bool $on): void
    {
        $this->authorizeEdit();
        abort_unless(isset(PermissionMatrix::modules()[$module]), 422);

        $definition = PermissionMatrix::modules()[$module];
        foreach ($on ? [...array_values($definition['columns']), ...$definition['extras']] : [PermissionMatrix::viewOf($module)] as $permission) {
            if ($this->isAvailable($permission)) {
                $this->set($permission, $on);
            }
        }
    }

    public function applyPreset(string $preset): void
    {
        $this->authorizeEdit();
        abort_unless(in_array($preset, ['inherit', 'read_only', 'full', 'none'], true), 422);

        foreach (UserPermission::cases() as $permission) {
            if (! $this->isAvailable($permission)) {
                continue;
            }

            $this->choices[$permission->value] = match ($preset) {
                'inherit' => $this->inherited()[$permission->value],
                'read_only' => in_array($permission, $this->viewPermissions(), true),
                'full' => true,
                'none' => false,
            };
        }
    }

    public function copyFrom(int $id): void
    {
        $this->authorizeEdit();
        $source = User::query()->findOrFail($id);

        foreach (UserPermission::cases() as $permission) {
            if ($this->isAvailable($permission)) {
                $this->choices[$permission->value] = $source->hasPermission($permission);
            }
        }
    }

    public function discard(): void
    {
        $this->authorizePermissionsAccess();
        $this->choices = $this->saved;
        $this->reason = '';
    }

    public function save(): void
    {
        $this->authorizeEdit();
        $this->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $changes = $this->pendingChanges();
        $base = $this->tab === 'roles' ? $this->roleDefaults() : $this->inherited();
        $overrides = [];

        foreach (UserPermission::cases() as $permission) {
            $value = $this->choices[$permission->value] ?? $base[$permission->value];
            if ($this->isAvailable($permission) && $value !== $base[$permission->value]) {
                $overrides[$permission->value] = $value;
            }
        }

        DB::transaction(function () use ($overrides, $changes): void {
            $subject = $this->tab === 'roles'
                ? RolePermission::query()->updateOrCreate(['role' => $this->roleId], ['permissions' => $overrides])
                : $this->persistUser($overrides);

            if ($changes !== []) {
                activity(UserResource::PERMISSIONS_LOG)
                    ->performedOn($subject)
                    ->causedBy(auth()->user())
                    ->withProperties([
                        'target' => $this->targetLabel(),
                        'changes' => $changes,
                        'reason' => trim($this->reason) ?: null,
                    ])
                    ->log('updated');
            }
        });

        $this->saved = $this->choices;
        $this->reason = '';
        unset($this->target);

        Notification::make()->success()->title(__('general.user_permissions.saved'))->send();
        $this->dispatch('close-modal', id: 'review-permissions');
    }

    // ----- What the view reads -------------------------------------------------

    #[Computed]
    public function target(): ?User
    {
        return $this->userId ? User::query()->with(['city', 'center'])->find($this->userId) : null;
    }

    public function targetRole(): ?int
    {
        return $this->tab === 'roles' ? $this->roleId : ($this->target ? (int) $this->target->role : null);
    }

    public function canEditTarget(): bool
    {
        $role = $this->targetRole();

        return $role !== null && UserPermission::supportsOverrides($role) && UserResource::canEditPermissions();
    }

    /** Why the matrix is read-only, for the notice above it. */
    public function readOnlyMessage(): string
    {
        $role = $this->targetRole();

        return $role !== null && ! UserPermission::supportsOverrides($role)
            ? __('general.user_permissions.read_only_role')
            : __('general.user_permissions.read_only_viewer');
    }

    /** @return array<string, bool> what the target gets with no exceptions of its own */
    public function inherited(): array
    {
        $role = (int) $this->targetRole();
        $roleOverrides = $this->tab === 'roles' ? [] : RolePermission::overridesFor($role);

        return collect(UserPermission::cases())->mapWithKeys(fn (UserPermission $p): array => [
            $p->value => $roleOverrides[$p->value] ?? $p->defaultFor($role),
        ])->all();
    }

    public function isAvailable(UserPermission $permission): bool
    {
        return PermissionMatrix::unavailableReason($permission, $this->targetRole()) === null;
    }

    public function isException(UserPermission $permission): bool
    {
        $base = $this->tab === 'roles' ? $this->roleDefaults() : $this->inherited();

        return $this->isAvailable($permission) && ($this->choices[$permission->value] ?? false) !== $base[$permission->value];
    }

    /** @return list<array{permission: string, label: string, module: string, on: bool, sensitive: bool}> */
    public function pendingChanges(): array
    {
        $changes = [];
        foreach (UserPermission::cases() as $permission) {
            $now = $this->choices[$permission->value] ?? null;
            if ($now !== null && $now !== ($this->saved[$permission->value] ?? null)) {
                $module = PermissionMatrix::moduleOf()[$permission->value];
                $changes[] = [
                    'permission' => $permission->value,
                    'label' => PermissionMatrix::label($permission),
                    'module' => __("general.user_permissions.matrix.modules.{$module}"),
                    'on' => $now,
                    'sensitive' => PermissionMatrix::isSensitive($module),
                ];
            }
        }

        return $changes;
    }

    public function exceptionCount(): int
    {
        return count(array_filter(UserPermission::cases(), fn (UserPermission $p): bool => $this->isException($p)));
    }

    public function targetLabel(): string
    {
        return $this->tab === 'roles'
            ? __('general.roles.'.$this->roleId)
            : $this->target->name.' · '.__('general.roles.'.$this->target->role);
    }

    /** Where the target's data access reaches. */
    public function scopeLabel(): string
    {
        $user = $this->target;

        if ($this->tab === 'roles') {
            return match ($this->roleId) {
                Roles::CityAdmin() => __('general.user_permissions.matrix.scope_role_city'),
                Roles::CenterAdmin(), Roles::Cashier() => __('general.user_permissions.matrix.scope_role_center'),
                default => __('general.user_permissions.matrix.scope_all'),
            };
        }

        return match (true) {
            $user->center !== null && (int) $user->role !== Roles::CityAdmin() => __('general.user_permissions.matrix.scope_center', ['name' => $user->center->name]),
            $user->city !== null && (int) $user->role !== Roles::GeneralAdmin() => __('general.user_permissions.matrix.scope_city', ['name' => $user->city->name]),
            default => __('general.user_permissions.matrix.scope_all'),
        };
    }

    public static function userExceptionCount(User $user): int
    {
        $overrides = $user->permission_overrides ?? [];

        return ($overrides['role'] ?? null) === (int) $user->role ? count($overrides['permissions'] ?? []) : 0;
    }

    /** How many users the open role reaches, and how many keep their own exceptions. */
    public function roleReach(): array
    {
        $users = User::query()->where('role', $this->roleId)->get(['id', 'role', 'permission_overrides']);

        return ['users' => $users->count(), 'with_exceptions' => $users->filter(fn (User $u): bool => static::userExceptionCount($u) > 0)->count()];
    }

    /** @return list<array{module: string, actions: list<string>}> what the target can open, as they'd see it */
    public function effectiveSummary(): array
    {
        $summary = [];
        foreach (PermissionMatrix::modules() as $key => $module) {
            $all = [...array_values($module['columns']), ...$module['extras']];
            if (! ($this->choices[$all[0]->value] ?? false) || ! $this->isAvailable($all[0])) {
                continue;
            }

            $summary[] = [
                'module' => __("general.user_permissions.matrix.modules.{$key}"),
                'actions' => collect($all)->filter(fn (UserPermission $p): bool => ($this->choices[$p->value] ?? false) && $this->isAvailable($p))
                    ->map(fn (UserPermission $p): string => PermissionMatrix::label($p))->values()->all(),
            ];
        }

        return $summary;
    }

    public function copySources(): Collection
    {
        return User::query()
            ->whereIn('role', [Roles::CityAdmin(), Roles::CenterAdmin()])
            ->whereKeyNot($this->userId)
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'role']);
    }

    // ----- Internals -----------------------------------------------------------

    protected function loadMatrix(): void
    {
        $effective = $this->tab === 'roles' ? $this->inheritedWithRoleOverrides() : $this->effectiveForUser();
        $this->choices = $this->saved = $effective;
        $this->reason = '';
    }

    /** @return array<string, bool> */
    private function effectiveForUser(): array
    {
        $user = $this->target;

        return collect(UserPermission::cases())->mapWithKeys(fn (UserPermission $p): array => [$p->value => $user->hasPermission($p)])->all();
    }

    /** @return array<string, bool> */
    private function inheritedWithRoleOverrides(): array
    {
        $overrides = RolePermission::overridesFor((int) $this->roleId);

        return collect(UserPermission::cases())->mapWithKeys(fn (UserPermission $p): array => [
            $p->value => $overrides[$p->value] ?? $p->defaultFor((int) $this->roleId),
        ])->all();
    }

    /** @return array<string, bool> */
    private function roleDefaults(): array
    {
        return collect(UserPermission::cases())->mapWithKeys(fn (UserPermission $p): array => [$p->value => $p->defaultFor((int) $this->roleId)])->all();
    }

    private function set(UserPermission $permission, bool $on): void
    {
        $this->choices[$permission->value] = $on;

        foreach ($on ? PermissionMatrix::requires($permission) : PermissionMatrix::dependents($permission) as $linked) {
            if ($this->isAvailable($linked) && ($this->choices[$linked->value] ?? false) !== $on) {
                $this->set($linked, $on);
            }
        }
    }

    /** @return list<UserPermission> */
    private function viewPermissions(): array
    {
        return array_map(fn (string $module): UserPermission => PermissionMatrix::viewOf($module), array_keys(PermissionMatrix::modules()));
    }

    private function persistUser(array $overrides): User
    {
        $user = User::query()->lockForUpdate()->findOrFail($this->userId);
        abort_unless(UserPermission::supportsOverrides((int) $user->role), 403);

        $user->permission_overrides = $overrides === [] ? null : ['role' => (int) $user->role, 'permissions' => $overrides];
        $user->save();

        return $user;
    }

    private function editablePermission(string $value): UserPermission
    {
        $this->authorizeEdit();
        $permission = UserPermission::tryFrom($value);
        abort_unless($permission !== null && $this->isAvailable($permission), 422);

        return $permission;
    }

    protected function authorizePermissionsAccess(): void
    {
        abort_unless($this->mayViewPermissions(), 403);
    }

    private function authorizeEdit(): void
    {
        $this->authorizePermissionsAccess();
        abort_unless($this->canEditTarget(), 403);
    }
}
