<?php

namespace App\Filament\Resources\CashShiftResource\Pages;

use App\Enums\Roles;
use App\Enums\UserPermission;
use App\Filament\Resources\CashShiftResource;
use App\Models\CashShift;
use App\Models\Center;
use App\Models\LockedMonth;
use App\Support\FinanceAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class ListCashShifts extends ListRecords
{
    protected static string $resource = CashShiftResource::class;

    protected function getHeaderActions(): array
    {
        $user = Auth::user();
        $isGeneralAdmin = $user->role === Roles::GeneralAdmin();
        // A city admin opens a shift for one of their city's centers.
        $picksCenter = $isGeneralAdmin || $user->role === Roles::CityAdmin();

        return [
            Action::make('open_shift')
                ->label(__('finance.actions.open_shift'))
                ->icon('heroicon-o-lock-open')
                ->color('primary')
                ->visible(fn () => CashShiftResource::userManagesShifts())
                ->schema([
                    Select::make('center_id')
                        ->label(__('finance.labels.center'))
                        ->options(fn () => FinanceAccess::centerQuery($user)->where('is_active', true)->pluck('name', 'id'))
                        ->searchable()
                        ->preload()
                        ->required($picksCenter)
                        ->visible($picksCenter),

                    TextInput::make('opening_cash')
                        ->label(__('finance.labels.opening_cash'))
                        ->numeric()
                        ->integer()
                        ->minValue(0)
                        ->suffix('SYP')
                        // Centers move the whole drawer to the safe and start the day at zero.
                        ->default(0)
                        ->required(),

                    // Today by default; a manager ticks this to enter a past day's sales.
                    Checkbox::make('backdated')
                        ->label(__('finance.labels.backdated_entry'))
                        ->helperText(__('finance.labels.backdated_entry_hint'))
                        ->live()
                        ->visible(fn (): bool => FinanceAccess::permits(UserPermission::OpenBackdatedShift)),

                    DatePicker::make('day')
                        ->label(__('finance.labels.shift_day'))
                        ->native(false)
                        ->displayFormat('Y-m-d')
                        ->closeOnDateSelection()
                        ->maxDate(today()->subDay())
                        ->visible(fn (Get $get): bool => (bool) $get('backdated'))
                        ->required(fn (Get $get): bool => (bool) $get('backdated'))
                        ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                            if (LockedMonth::isLocked($value)) {
                                $fail(__('finance.validation.month_locked'));
                            }
                        }),
                ])
                ->action(function (array $data): void {
                    $user = Auth::user();

                    // Server-side role re-check — never trust visibility alone.
                    if (! CashShiftResource::userManagesShifts()) {
                        Notification::make()
                            ->title(__('finance.messages.not_allowed'))
                            ->danger()
                            ->send();

                        return;
                    }

                    // CenterAdmin and Cashier are always forced to their own center.
                    $centerId = in_array($user->role, [Roles::GeneralAdmin(), Roles::CityAdmin()], true)
                        ? (int) $data['center_id']
                        : (int) $user->center_id;

                    if (! FinanceAccess::canUseCenter($user, $centerId)) {
                        Notification::make()
                            ->title(__('finance.messages.not_allowed'))
                            ->danger()
                            ->send();

                        return;
                    }

                    $backdated = (bool) ($data['backdated'] ?? false);

                    if ($backdated && ! FinanceAccess::permits(UserPermission::OpenBackdatedShift)) {
                        Notification::make()
                            ->title(__('finance.messages.not_allowed'))
                            ->danger()
                            ->send();

                        return;
                    }

                    if (! $backdated && CashShift::openShiftForCenter($centerId)) {
                        Notification::make()
                            ->title(__('finance.messages.center_has_open_shift'))
                            ->danger()
                            ->send();

                        return;
                    }

                    // The model re-checks race-safely and throws if a shift
                    // was opened for this center in the meantime.
                    try {
                        $shift = CashShift::open($centerId, $user->id, (int) $data['opening_cash'], $backdated ? $data['day'] : null);
                    } catch (ValidationException $e) {
                        Notification::make()
                            ->title(collect($e->errors())->flatten()->first())
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title($shift->is_backdated
                            ? __('finance.messages.backdated_shift_opened', ['day' => $shift->opened_at->format('Y-m-d')])
                            : __('finance.messages.shift_opened'))
                        ->success()
                        ->send();
                }),
        ];
    }
}
