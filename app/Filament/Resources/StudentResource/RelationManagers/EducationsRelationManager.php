<?php

namespace App\Filament\Resources\StudentResource\RelationManagers;

use App\Enums\UserPermission;
use App\Models\Education;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class EducationsRelationManager extends RelationManager
{
    protected static string $relationship = 'studentEducations';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return self::allows(UserPermission::ViewStudentEducations);
    }

    private static function allows(UserPermission $permission): bool
    {
        return (bool) auth()->user()?->hasPermission($permission)
            && auth()->user()->hasPermission(UserPermission::ViewStudentEducations);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('education_id')
                ->label(__('general.labels.educations'))
                ->options(Education::all()->pluck('name', 'id'))
                ->preload()
                ->searchable()
                ->required(),

            Select::make('level')->label(__('general.labels.education_level'))->options(__('general.edu-levels'))->required(),

            Select::make('type')->label(__('general.labels.education_type'))->options(__('general.edu-types'))->required(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('education.name')->label(__('general.labels.education'))->sortable(),

                TextColumn::make('education.degree')
                    ->label(__('general.labels.degree'))
                    ->formatStateUsing(function ($state, $record) {
                        $degree = $record->education->degree ?? null;

                        return $degree ? __('general.edu-degrees.'.$degree->value) : '-';
                    })
                    ->sortable(),

                TextColumn::make('level')->label(__('general.labels.level'))->formatStateUsing(fn (string $state): string => __("general.edu-levels.{$state}"))->sortable(),

                TextColumn::make('type')->label(__('general.labels.type'))->formatStateUsing(fn (string $state): string => __("general.edu-types.{$state}"))->sortable(),
            ])
            ->headerActions([CreateAction::make()->authorize(fn (): bool => self::allows(UserPermission::AddStudentEducation))])
            ->recordActions([
                EditAction::make()->authorize(fn (): bool => self::allows(UserPermission::EditStudentEducation)),
                DeleteAction::make()->authorize(fn (): bool => self::allows(UserPermission::DeleteStudentEducation)),
            ]);
    }
}
