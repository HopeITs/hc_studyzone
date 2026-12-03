<?php

namespace App\Filament\Resources;

use App\Enums\UserPermission;
use App\Filament\Concerns\AuthorizesWithPermissions;
use App\Filament\Forms\Components\TranslatableFields;
use App\Filament\Resources\EducationResource\Pages\ListEducation;
use App\Models\Education;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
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
use LaraZeus\SpatieTranslatable\Resources\Concerns\Translatable;

class EducationResource extends Resource
{
    use AuthorizesWithPermissions;
    use Translatable;

    protected static ?string $model = Education::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-academic-cap';

    protected static ?int $navigationSort = 5;

    public static function getNavigationLabel(): string
    {
        return __('general.labels.education_plural');
    }

    public static function getModelLabel(): string
    {
        return __('general.labels.education_singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('general.labels.education_plural');
    }

    protected static function permissionMap(): array
    {
        return [
            'view' => UserPermission::ViewEducations,
            'create' => UserPermission::CreateEducation,
            'edit' => UserPermission::EditEducation,
            'delete' => UserPermission::DeleteEducation,
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([TranslatableFields::make(TextInput::make('name')->required()), Select::make('degree')->options(__('general.edu-degrees'))->required()]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('name')->sortable()->searchable(), TextColumn::make('degree')->formatStateUsing(fn ($state): string => __('general.edu-degrees.'.(is_string($state) ? $state : $state->value)))->sortable()])
            ->filters([SelectFilter::make('degree')->label(__('general.labels.filter_by_degree'))->options(__('general.edu-degrees'))->searchable()])
            ->recordActions([ViewAction::make(), EditAction::make(), DeleteAction::make()])
            ->toolbarActions([BulkActionGroup::make([DeleteBulkAction::make()])]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEducation::route('/'),
        ];
    }
}
