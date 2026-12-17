<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\Roles;
use App\Filament\Resources\CenterClosureResource\Pages\ListCenterClosures;
use App\Models\Center;
use App\Models\CenterClosure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Days centers are closed (long holidays). The general admin records them,
 * and the monthly subscriptions running in those centers are lengthened by
 * the closed days.
 */
class CenterClosureResource extends Resource
{
    protected static ?string $model = CenterClosure::class;

    protected static ?string $slug = 'center-closures';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    public static function getNavigationLabel(): string
    {
        return __('general.center_closures.title');
    }

    public static function getModelLabel(): string
    {
        return __('general.center_closures.single');
    }

    public static function getPluralModelLabel(): string
    {
        return __('general.center_closures.title');
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->role === Roles::GeneralAdmin();
    }

    public static function canCreate(): bool
    {
        return static::canViewAny();
    }

    public static function canEdit($record): bool
    {
        return static::canViewAny();
    }

    public static function canDelete($record): bool
    {
        return static::canViewAny();
    }

    public static function getEloquentQuery(): Builder
    {
        return static::canViewAny()
            ? parent::getEloquentQuery()->with(['centers', 'user'])
            : parent::getEloquentQuery()->whereRaw('1 = 0');
    }

    /** @return array<int, string> */
    public static function centerOptions(): array
    {
        return Center::query()->orderBy('order')->get()
            ->mapWithKeys(fn (Center $center): array => [$center->id => $center->name])
            ->all();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('reason')
                ->label(__('general.center_closures.reason'))
                ->placeholder(__('general.center_closures.reason_placeholder'))
                ->required()
                ->maxLength(255),
            Select::make('center_ids')
                ->label(__('general.center_closures.centers'))
                ->helperText(__('general.center_closures.centers_help'))
                ->options(fn (): array => static::centerOptions())
                ->multiple()
                ->searchable()
                ->preload()
                ->required()
                ->exists('centers', 'id'),
            DatePicker::make('starts_on')
                ->label(__('general.center_closures.starts_on'))
                ->required(),
            DatePicker::make('ends_on')
                ->label(__('general.center_closures.ends_on'))
                ->helperText(__('general.center_closures.ends_on_help'))
                ->afterOrEqual('starts_on')
                ->required(),
        ])->columns(1);
    }

    /**
     * Run a change; a refused one is shown as a notification and keeps the
     * modal open.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    public static function reportingErrors(callable $change): mixed
    {
        abort_unless(static::canViewAny(), 403);

        try {
            return $change();
        } catch (ValidationException $exception) {
            Notification::make()
                ->danger()
                ->title(__('general.center_closures.not_saved'))
                ->body(collect($exception->errors())->flatten()->first())
                ->send();

            throw new Halt;
        }
    }

    public static function table(Table $table): Table
    {
        return $table
            ->description(__('general.center_closures.help'))
            ->pluralModelLabel(__('general.center_closures.plural'))
            ->defaultSort('starts_on', 'desc')
            ->columns([
                TextColumn::make('reason')
                    ->label(__('general.center_closures.reason'))
                    ->wrap()
                    ->searchable(),
                TextColumn::make('centers.name')
                    ->label(__('general.center_closures.centers'))
                    ->badge(),
                TextColumn::make('starts_on')
                    ->label(__('general.center_closures.starts_on'))
                    ->date('Y-m-d')
                    ->sortable(),
                TextColumn::make('ends_on')
                    ->label(__('general.center_closures.ends_on'))
                    ->date('Y-m-d')
                    ->sortable(),
                TextColumn::make('days')
                    ->label(__('general.center_closures.days'))
                    ->state(fn (CenterClosure $record): int => $record->days()),
                TextColumn::make('user.name')
                    ->label(__('general.center_closures.recorded_by'))
                    ->placeholder('-')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('center')
                    ->label(__('general.center_closures.center'))
                    ->options(fn (): array => static::centerOptions())
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->whereHas('centers', fn (Builder $query) => $query->whereKey((int) $data['value']))),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalDescription(__('general.center_closures.help'))
                    ->fillForm(fn (CenterClosure $record): array => [
                        'reason' => $record->reason,
                        'center_ids' => $record->centers->modelKeys(),
                        'starts_on' => $record->starts_on->toDateString(),
                        'ends_on' => $record->ends_on->toDateString(),
                    ])
                    ->using(function (CenterClosure $record, array $data): CenterClosure {
                        static::reportingErrors(fn () => $record->change($data));

                        return $record;
                    }),
                DeleteAction::make()
                    ->modalDescription(__('general.center_closures.delete_help'))
                    ->using(function (CenterClosure $record): bool {
                        static::reportingErrors(fn () => $record->remove());

                        return true;
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCenterClosures::route('/'),
        ];
    }
}
