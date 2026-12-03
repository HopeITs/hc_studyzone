<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Enums\Roles;
use App\Enums\UserPermission;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * Drives a resource's view/create/edit/delete checks from UserPermission.
 * Filament's pages and its Create/Edit/Delete/View actions all call these
 * get*AuthorizationResponse() methods, so one map covers every entry point.
 *
 * A resource can narrow which records a city or center admin reaches by
 * overriding scopeForUser(); records outside the scope are never authorized.
 */
trait AuthorizesWithPermissions
{
    /** @return array{view: UserPermission, create?: UserPermission, edit?: UserPermission, delete?: UserPermission} */
    abstract protected static function permissionMap(): array;

    public static function userCan(string $ability): bool
    {
        $permission = static::permissionMap()[$ability] ?? null;
        $user = auth()->user();

        if ($permission === null || $user === null || ! $user->hasPermission($permission)) {
            return false;
        }

        return $ability === 'view' || static::userCan('view');
    }

    /**
     * Narrow the query for the signed-in user. The default keeps every row;
     * resources with city/center data override it.
     */
    protected static function scopeForUser(Builder $query): Builder
    {
        return $query;
    }

    public static function getEloquentQuery(): Builder
    {
        return static::scopeForUser(parent::getEloquentQuery());
    }

    public static function recordInScope(Model $record): bool
    {
        return static::scopeForUser($record->newQuery())->whereKey($record->getKey())->exists();
    }

    public static function getViewAnyAuthorizationResponse(): Response
    {
        return static::permissionResponse(static::userCan('view'));
    }

    public static function getViewAuthorizationResponse(Model $record): Response
    {
        return static::permissionResponse(static::userCan('view') && static::recordInScope($record));
    }

    public static function getCreateAuthorizationResponse(): Response
    {
        return static::permissionResponse(static::userCan('create'));
    }

    public static function getEditAuthorizationResponse(Model $record): Response
    {
        return static::permissionResponse(static::userCan('edit') && static::recordInScope($record));
    }

    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return static::permissionResponse(static::userCan('delete') && static::recordInScope($record));
    }

    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return static::permissionResponse(static::userCan('delete'));
    }

    protected static function permissionResponse(bool $allowed): Response
    {
        return $allowed ? Response::allow() : Response::deny();
    }

    /**
     * City ids the signed-in user may assign a record to, or null for no
     * limit. Used to validate city selects server-side.
     *
     * @return list<int>|null
     */
    public static function assignableCityIds(): ?array
    {
        $user = auth()->user();

        return in_array((int) $user?->role, [Roles::CityAdmin(), Roles::CenterAdmin()], true)
            ? array_filter([(int) $user->city_id])
            : null;
    }

    /** @return list<In> */
    public static function assignableCityRules(): array
    {
        $ids = static::assignableCityIds();

        return $ids === null ? [] : [Rule::in($ids)];
    }

    /** Scope a query by a city_id column for city/center admins. */
    protected static function scopeToUserCity(Builder $query, string $column = 'city_id'): Builder
    {
        $user = auth()->user();

        return match ((int) $user?->role) {
            Roles::CityAdmin(), Roles::CenterAdmin() => $query->where($query->qualifyColumn($column), $user->city_id),
            default => $query,
        };
    }
}
