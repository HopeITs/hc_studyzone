<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Models\RolePermission;
use App\Models\User;
use App\Support\PermissionMatrix;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Spatie\Activitylog\Models\Activity;

/**
 * Permissions as a matrix: sections → modules → actions. Every cell shows the
 * effective value; a cell that differs from what the target inherits is an
 * exception, and only exceptions are stored. Turning an action on also turns
 * on what it needs, and turning one off turns off what needs it.
 */
class UserPermissions extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected string $view = 'filament.pages.user-permissions';

    public const LOG_NAME = 'permissions';

    #[Locked]
    public string $tab = 'users';

    public string $search = '';

    public string $roleFilter = 'managers';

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

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user?->role === Roles::GeneralAdmin() && (bool) $user->is_active;
    }

    public static function getNavigationLabel(): string
    {
        return __('general.user_permissions.title');
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function setTab(string $tab): void
    {
        $this->authorizeAccess();
        abort_unless(in_array($tab, ['users', 'roles', 'history'], true), 422);

        $this->tab = $tab;
        $this->userId = null;
        $this->roleId = null;
        $this->choices = $this->saved = [];
        $this->reason = '';
    }

    public function selectUser(int $id): void
    {
        $this->authorizeAccess();
        $user = User::query()->findOrFail($id);

        $this->tab = 'users';
        $this->userId = $user->getKey();
        $this->roleId = null;
        unset($this->target);
        $this->load();
    }

    public function selectRole(int $role): void
    {
        $this->authorizeAccess();
        abort_unless(Roles::tryFrom($role) !== null, 422);

        $this->tab = 'roles';
        $this->roleId = $role;
        $this->userId = null;
        unset($this->target);
        $this->load();
    }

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
        $this->authorizeAccess();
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
                activity(self::LOG_NAME)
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

        return $role !== null && UserPermission::supportsOverrides($role);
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

    #[Computed]
    public function users(): Collection
    {
        $search = trim($this->search);

        return User::query()
            ->with(['city', 'center'])
            ->when($this->roleFilter === 'managers', fn ($q) => $q->whereIn('role', [Roles::CityAdmin(), Roles::CenterAdmin()]))
            ->when(is_numeric($this->roleFilter), fn ($q) => $q->where('role', (int) $this->roleFilter))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")))
            ->orderBy('role')->orderBy('name')
            ->limit(60)
            ->get();
    }

    public function userExceptionCount(User $user): int
    {
        $overrides = $user->permission_overrides ?? [];

        return ($overrides['role'] ?? null) === (int) $user->role ? count($overrides['permissions'] ?? []) : 0;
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

    /** How many users the open role reaches, and how many keep their own exceptions. */
    public function roleReach(): array
    {
        $users = User::query()->where('role', $this->roleId)->get(['id', 'role', 'permission_overrides']);

        return ['users' => $users->count(), 'with_exceptions' => $users->filter(fn (User $u): bool => $this->userExceptionCount($u) > 0)->count()];
    }

    #[Computed]
    public function history(): Collection
    {
        return Activity::query()
            ->where('log_name', self::LOG_NAME)
            ->with('causer')
            ->latest('id')
            ->limit(50)
            ->get();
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

    private function load(): void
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

    private function authorizeAccess(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    private function authorizeEdit(): void
    {
        $this->authorizeAccess();
        abort_unless($this->canEditTarget(), 403);
    }
}
