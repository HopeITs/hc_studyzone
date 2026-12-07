<?php

namespace App\Filament\Resources\CashShiftResource\Pages;

use App\Enums\Roles;
use App\Filament\Resources\CashShiftResource;
use App\Models\CashShift;
use App\Models\Center;
use App\Support\FinanceAccess;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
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
                        ->required(),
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

                    if (CashShift::openShiftForCenter($centerId)) {
                        Notification::make()
                            ->title(__('finance.messages.center_has_open_shift'))
                            ->danger()
                            ->send();

                        return;
                    }

                    // The model re-checks race-safely and throws if a shift
                    // was opened for this center in the meantime.
                    try {
                        CashShift::open($centerId, $user->id, (int) $data['opening_cash']);
                    } catch (ValidationException $e) {
                        Notification::make()
                            ->title(collect($e->errors())->flatten()->first())
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('finance.messages.shift_opened'))
                        ->success()
                        ->send();
                }),
        ];
    }
}
