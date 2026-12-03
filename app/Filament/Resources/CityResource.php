<?php

namespace App\Filament\Resources;

use App\Enums\UserPermission;
use App\Filament\Concerns\AuthorizesWithPermissions;
use App\Filament\Forms\Components\TranslatableFields;
use App\Filament\Resources\CityResource\Pages\ListCities;
use App\Models\City;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CityResource extends Resource
{
    use AuthorizesWithPermissions;

    protected static ?string $model = City::class;

    protected static ?int $navigationSort = 2;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    public static function getNavigationLabel(): string
    {
        return __('general.labels.cities');
    }

    public static function getModelLabel(): string
    {
        return __('general.labels.city_singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('general.labels.cities');
    }

    protected static function permissionMap(): array
    {
        return [
            'view' => UserPermission::ViewCities,
            'create' => UserPermission::CreateCity,
            'edit' => UserPermission::EditCity,
            'delete' => UserPermission::DeleteCity,
        ];
    }

    protected static function scopeForUser(Builder $query): Builder
    {
        return static::scopeToUserCity($query, 'id');
    }

    public static function form(Schema $schema): Schema
    {
        $links = fn (string $field): TextInput => TextInput::make($field)
            ->label(__("general.labels.{$field}_url"))
            ->url()
            ->disabled(fn (): bool => ! auth()->user()->hasPermission(UserPermission::ManageCityLinks));

        return $schema->components([
            TranslatableFields::make(TextInput::make('name')->required()),
            TextInput::make('code')->required(),
            $links('facebook'), $links('instagram'), $links('whatsapp'), $links('telegram'), $links('website'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('name')->sortable()->searchable(), TextColumn::make('code')->sortable()])
            ->recordActions([ViewAction::make(), EditAction::make(), Action::make('Manage Social Links')->label(__('general.labels.social_links'))->icon('heroicon-o-link')->url(fn ($record) => route('info.show', ['city' => $record->code]))->visible(fn ($record): bool => auth()->user()->hasPermission(UserPermission::ManageCityLinks) && static::recordInScope($record))->color('info')])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCities::route('/'),
        ];
    }
}
