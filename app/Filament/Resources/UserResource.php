<?php

namespace App\Filament\Resources;

use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Filament\Concerns\AuthorizesWithPermissions;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\Pages\ManageRolePermissions;
use App\Filament\Resources\UserResource\Pages\ManageUserPermissions;
use App\Filament\Resources\UserResource\Pages\PermissionHistory;
use App\Models\Center;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\CheckboxColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class UserResource extends Resource
{
    use AuthorizesWithPermissions {
        userCan as permissionAllows;
    }

    /** Roles that may open the users page at all; center admins are data-entry volunteers with nobody under them. */
    public const VIEWER_ROLES = [Roles::GeneralAdmin, Roles::CityAdmin, Roles::Observer];

    /** Activity log name for permission changes, shown on the history tab. */
    public const PERMISSIONS_LOG = 'permissions';

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    protected static ?string $model = User::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user';

    protected static ?int $navigationSort = 7;

    public static function getNavigationLabel(): string
    {
        return __('general.labels.users');
    }

    public static function getModelLabel(): string
    {
        return __('general.labels.user');
    }

    public static function getPluralModelLabel(): string
    {
        return __('general.labels.users');
    }

    protected static function permissionMap(): array
    {
        return [
            'view' => UserPermission::ViewUsers,
            'create' => UserPermission::CreateUser,
            'edit' => UserPermission::EditUser,
            'delete' => UserPermission::DeleteUser,
        ];
    }

    /**
     * Only the general admin creates, edits or removes accounts; the other
     * viewer roles may at most look, within scopeForUser(). A permission
     * stored earlier for another role is ignored, so it cannot reopen creation.
     */
    public static function userCan(string $ability): bool
    {
        $role = (int) auth()->user()?->role;

        if ($ability !== 'view' && $role !== Roles::GeneralAdmin()) {
            return false;
        }

        $viewers = array_map(fn (Roles $r): int => $r->value, self::VIEWER_ROLES);

        return in_array($role, $viewers, true) && static::permissionAllows($ability);
    }

    /** The permissions tab: the general admin sees every account's, a city admin their own users'. */
    public static function canViewPermissions(User $record): bool
    {
        return match ((int) auth()->user()?->role) {
            Roles::GeneralAdmin() => static::canEditPermissions(),
            Roles::CityAdmin() => static::canView($record),
            default => false,
        };
    }

    /** Changing permissions, for one account or a whole role, stays with the general admin. */
    public static function canEditPermissions(): bool
    {
        $user = auth()->user();

        return (int) $user?->role === Roles::GeneralAdmin() && (bool) $user->is_active;
    }

    /**
     * Roles the signed-in user may give an account. A city or center admin
     * only manages roles below their own, so a granted permission can never
     * be used to create or promote an admin.
     *
     * @return list<int>|null null means any role (general admin)
     */
    public static function assignableRoles(): ?array
    {
        return match ((int) auth()->user()?->role) {
            Roles::GeneralAdmin() => null,
            Roles::CityAdmin() => [Roles::CenterAdmin(), Roles::Cashier()],
            Roles::CenterAdmin() => [Roles::Cashier()],
            default => [],
        };
    }

    protected static function scopeForUser(Builder $query): Builder
    {
        $user = auth()->user();
        $roles = static::assignableRoles();

        if ($roles === null || (int) $user?->role === Roles::Observer()) {
            return $query;
        }

        return $query
            ->whereKeyNot($user->getKey())
            ->whereIn('role', $roles)
            ->when(
                (int) $user->role === Roles::CenterAdmin(),
                fn (Builder $q) => $q->where('center_id', $user->center_id),
                fn (Builder $q) => $q->where('city_id', $user->city_id),
            );
    }

    /**
     * Pin a submitted account to the signed-in user's own city/center and
     * re-check its role. Called from the create and edit pages; the form
     * state is never trusted on its own.
     *
     * @throws ValidationException
     */
    public static function enforceScope(array $data, bool $editing): array
    {
        $user = auth()->user();
        $roles = static::assignableRoles();

        if ($roles === null) {
            return $data;
        }

        if (array_key_exists('role', $data) && ! in_array((int) $data['role'], $roles, true)) {
            throw ValidationException::withMessages(['data.role' => __('general.validation.role_not_allowed')]);
        }

        if ($editing && ! $user->hasPermission(UserPermission::AssignUserLocation)) {
            unset($data['city_id'], $data['center_id']);

            return $data;
        }

        $data['city_id'] = $user->city_id;

        if ((int) $user->role === Roles::CenterAdmin()) {
            $data['center_id'] = $user->center_id;
        } elseif (filled($data['center_id'] ?? null)
            && ! Center::whereKey($data['center_id'])->where('city_id', $user->city_id)->exists()) {
            throw ValidationException::withMessages(['data.center_id' => __('general.validation.center_not_in_city')]);
        }

        return $data;
    }

    public static function form(Schema $schema): Schema
    {
        $user = auth()->user();
        $isGeneralAdmin = (int) $user->role === Roles::GeneralAdmin();
        $isCenterAdmin = (int) $user->role === Roles::CenterAdmin();
        $roleOptions = fn (): array => collect(__('general.roles'))
            ->only(static::assignableRoles() ?? array_keys(__('general.roles')))
            ->all();

        return $schema->components([
            TextInput::make('name')
                ->label(__('general.labels.name'))
                ->required(),
            Select::make('role')
                ->label(__('general.labels.user_role'))
                ->options($roleOptions)
                ->in(fn (): array => array_keys($roleOptions()))
                ->disabled(fn (string $operation): bool => $operation === 'edit' && ! $user->hasPermission(UserPermission::ChangeUserRole))
                ->live()
                ->required(),
            TextInput::make('email')
                ->label(__('general.labels.email'))
                ->email()
                ->unique(ignoreRecord: true)
                ->required(),
            TextInput::make('password')
                ->label(__('general.labels.password'))
                ->password()
                ->revealable()
                ->dehydrated(fn (?string $state): bool => filled($state))
                ->required(fn (string $operation): bool => $operation === 'create'),

            // City Selection: other admins always stay in their own city.
            Select::make('city_id')
                ->label(__('general.labels.city_for_admins'))
                ->relationship(name: 'city', titleAttribute: 'name', modifyQueryUsing: fn (Builder $query): Builder => $isGeneralAdmin ? $query : $query->whereKey($user->city_id))
                ->default($isGeneralAdmin ? null : $user->city_id)
                ->searchable()
                ->preload()
                ->live()
                ->disabled(! $isGeneralAdmin)
                ->required(fn ($get): bool => $isGeneralAdmin && in_array((int) $get('role'), [Roles::CenterAdmin(), Roles::CityAdmin()], true)),

            // Center Selection (Filtered by Selected City)
            Select::make('center_id')
                ->label(__('general.labels.center_for_admins'))
                ->searchable()
                ->preload()
                ->options(fn ($get) => Center::where('city_id', $isGeneralAdmin ? $get('city_id') : $user->city_id)
                    ->when($isCenterAdmin, fn ($q) => $q->whereKey($user->center_id))
                    ->pluck('name', 'id'))
                ->default($isCenterAdmin ? $user->center_id : null)
                ->disabled(fn (string $operation): bool => $isCenterAdmin
                    || ($operation === 'edit' && ! $isGeneralAdmin && ! $user->hasPermission(UserPermission::AssignUserLocation)))
                ->required(fn ($get, string $operation): bool => (int) $get('role') === Roles::CenterAdmin() && ! $isCenterAdmin
                    && ($operation === 'create' || $isGeneralAdmin || $user->hasPermission(UserPermission::AssignUserLocation))),
            Toggle::make('is_active')
                ->label(__('general.labels.active_user'))
                ->default(true)
                ->disabled(fn (string $operation): bool => $operation === 'edit' && ! $user->hasPermission(UserPermission::ToggleUserActive)),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('general.labels.full_name'))
                    ->sortable()
                    ->searchable(),

                TextColumn::make('email')
                    ->label(__('general.labels.email'))
                    ->sortable()
                    ->searchable(),

                BadgeColumn::make('role')
                    ->formatStateUsing(fn ($state) => __('general.roles.'.$state))
                    ->label(__('general.labels.role')),

                TextColumn::make('city.name')
                    ->label(__('general.labels.city'))
                    ->sortable()
                    ->searchable(),
                //                    ->hidden(fn ($record) => $record->role !== 'city_admin'),

                TextColumn::make('center.name')
                    ->label(__('general.labels.center'))
                    ->sortable()
                    ->searchable(),
                //                    ->hidden(fn ($record) => $record->role !== 'center_admin'),
                CheckboxColumn::make('is_active')->disabled(fn (User $record): bool => ! static::canEdit($record) || ! auth()->user()->hasPermission(UserPermission::ToggleUserActive)),

            ])
            ->filters([
                Filter::make('full_name')
                    ->label(__('general.user_permissions.search_name'))
                    ->schema([
                        TextInput::make('name')
                            ->label(__('general.labels.full_name')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled(trim($data['name'] ?? '')),
                        fn (Builder $query): Builder => $query->where('name', 'like', '%'.trim($data['name']).'%'),
                    )),
                SelectFilter::make('role')
                    ->options(__('general.roles'))
                    ->label(__('general.labels.filter_by_role')),
                SelectFilter::make('city_id')
                    ->relationship('city', 'name')
                    ->label(__('general.labels.filter_by_city')),
                SelectFilter::make('center_id')
                    ->relationship('center', 'name')
                    ->label(__('general.labels.filter_by_center')),

                SelectFilter::make('is_active')
                    ->label(__('general.labels.filter_by_status'))
                    ->options([
                        true => __('general.labels.active'),
                        false => __('general.labels.inactive'),
                    ]),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                Action::make('permissions')
                    ->label(__('general.user_permissions.matrix.tabs.permissions'))
                    ->icon('heroicon-o-shield-check')
                    ->color('gray')
                    ->url(fn (User $record): string => static::getUrl('permissions', ['record' => $record]))
                    ->visible(fn (User $record): bool => static::canViewPermissions($record)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'roles' => ManageRolePermissions::route('/roles'),
            'history' => PermissionHistory::route('/permissions-history'),
            'edit' => EditUser::route('/{record}/edit'),
            'permissions' => ManageUserPermissions::route('/{record}/permissions'),
        ];
    }

    /** Tabs above the users list: users, role permissions, permission history. */
    public static function listSubNavigation(Page $page): array
    {
        $items = $page->generateNavigationItems([ListUsers::class, ManageRolePermissions::class, PermissionHistory::class]);

        return count($items) > 1 ? $items : [];
    }

    /** Tabs on one account: its details and its permissions. */
    public static function getRecordSubNavigation(Page $page): array
    {
        $items = $page->generateNavigationItems([EditUser::class, ManageUserPermissions::class]);

        return count($items) > 1 ? $items : [];
    }
}
