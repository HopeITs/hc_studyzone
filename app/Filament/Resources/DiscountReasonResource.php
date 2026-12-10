<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\Roles;
use App\Filament\Resources\DiscountReasonResource\Pages\ListDiscountReasons;
use App\Models\DiscountReason;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The reasons the staff pick from when they record a reduced daily entry.
 * «Other» is always offered besides them, with a note.
 */
class DiscountReasonResource extends Resource
{
    protected static ?string $model = DiscountReason::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-receipt-percent';

    public static function getNavigationLabel(): string
    {
        return __('general.discount_reasons.title');
    }

    public static function getModelLabel(): string
    {
        return __('general.discount_reasons.single');
    }

    public static function getPluralModelLabel(): string
    {
        return __('general.discount_reasons.title');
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

    /** A reason given to entries stays; it can be stopped instead. */
    public static function canDelete($record): bool
    {
        return static::canViewAny() && ! $record->entries()->exists();
    }

    public static function getEloquentQuery(): Builder
    {
        return static::canViewAny()
            ? parent::getEloquentQuery()->withCount('entries')
            : parent::getEloquentQuery()->whereRaw('1 = 0');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label(__('general.discount_reasons.name'))
                ->required()
                ->maxLength(100)
                ->unique(ignoreRecord: true),
            Toggle::make('is_active')
                ->label(__('general.discount_reasons.is_active'))
                ->helperText(__('general.discount_reasons.is_active_help'))
                ->default(true),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->description(__('general.discount_reasons.help'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->label(__('general.discount_reasons.name'))
                    ->searchable(),
                IconColumn::make('is_active')
                    ->label(__('general.discount_reasons.is_active'))
                    ->boolean(),
                TextColumn::make('entries_count')
                    ->label(__('general.discount_reasons.entries_count'))
                    ->sortable(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (DiscountReason $record): bool => static::canDelete($record)),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDiscountReasons::route('/'),
        ];
    }
}
