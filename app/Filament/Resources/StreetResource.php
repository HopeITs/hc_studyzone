<?php

namespace App\Filament\Resources;

use App\Enums\UserPermission;
use App\Filament\Concerns\AuthorizesWithPermissions;
use App\Filament\Forms\Components\TranslatableFields;
use App\Filament\Resources\StreetResource\Pages\ListStreets;
use App\Models\City;
use App\Models\Street;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LaraZeus\SpatieTranslatable\Resources\Concerns\Translatable;

class StreetResource extends Resource
{
    use AuthorizesWithPermissions;

    protected static ?string $model = Street::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?int $navigationSort = 3;

    use Translatable;

    public static function getNavigationLabel(): string
    {
        return __('general.labels.streets');
    }

    public static function getModelLabel(): string
    {
        return __('general.labels.street_singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('general.labels.streets');
    }

    public static function getTranslatableLocales(): array
    {
        return ['en', 'ar'];
    }

    protected static function permissionMap(): array
    {
        return [
            'view' => UserPermission::ViewStreets,
            'create' => UserPermission::CreateStreet,
            'edit' => UserPermission::EditStreet,
            'delete' => UserPermission::DeleteStreet,
        ];
    }

    protected static function scopeForUser(Builder $query): Builder
    {
        return static::scopeToUserCity($query);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('city_id')
                ->relationship('city', 'name', fn (Builder $query): Builder => static::scopeToUserCity($query, 'id'))
                ->rules(fn (): array => static::assignableCityRules())
                ->required(),
            TranslatableFields::mainLocaleRequired(TextInput::make('name')->maxLength(255)->required()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('name')->label(__('general.labels.name'))->formatStateUsing(fn (Model $record) => $record->getTranslation('name', 'ar').' - '.$record->getTranslation('name', 'en'))->sortable()->searchable(), TextColumn::make('city.name')->sortable()->searchable()])
            ->filters([
                SelectFilter::make('city_id')
                    ->label(__('general.labels.filter_by_city'))
                    ->options(fn () => static::scopeToUserCity(City::query(), 'id')->pluck('name', 'id'))
                    ->searchable(),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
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
            'index' => ListStreets::route('/'),
        ];
    }
}
