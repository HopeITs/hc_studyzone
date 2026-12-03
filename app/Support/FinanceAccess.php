<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Models\Center;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final class FinanceAccess
{
    public static function allowed(?User $user = null): bool
    {
        $user ??= Auth::user();

        // Center admins and cashiers work the POS, cash shifts and stock of
        // their own center only; every finance query below scopes them to center_id.
        return $user !== null && ($user->role === Roles::GeneralAdmin()
            || ($user->role === Roles::CityAdmin() && $user->city_id !== null)
            || (in_array($user->role, [Roles::CenterAdmin(), Roles::Cashier()], true) && $user->center_id !== null));
    }

    public static function permits(UserPermission $permission, ?Invoice $invoice = null): bool
    {
        $user = Auth::user();

        return self::allowed($user)
            && $user->hasPermission($permission)
            && ($invoice === null || match ($user->role) {
                Roles::GeneralAdmin() => true,
                Roles::CenterAdmin(), Roles::Cashier() => (int) $invoice->center_id === (int) $user->center_id,
                default => (int) $invoice->center?->city_id === (int) $user->city_id,
            });
    }

    /** @return Builder<Center> */
    public static function centerQuery(User $user): Builder
    {
        return Center::query()
            ->when($user->role === Roles::CityAdmin(), fn (Builder $query) => $query->where('city_id', $user->city_id))
            ->when(in_array($user->role, [Roles::CenterAdmin(), Roles::Cashier()], true), fn (Builder $query) => $query->whereKey((int) $user->center_id));
    }

    public static function canUseCenter(?User $user, int $centerId): bool
    {
        return match ($user?->role) {
            Roles::CityAdmin() => self::centerQuery($user)->where('is_active', true)->whereKey($centerId)->exists(),
            Roles::CenterAdmin(), Roles::Cashier() => (int) $user->center_id === $centerId,
            default => true,
        };
    }

    public static function validateCityCenter(User $user, int $centerId): void
    {
        if (! self::canUseCenter($user, $centerId)) {
            throw ValidationException::withMessages([
                'data.center_id' => __('finance.messages.not_allowed'),
            ]);
        }
    }
}
