<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user';

    public static function getNavigationLabel(): string
    {
        return __('general.user_permissions.matrix.tabs.users');
    }

    public function getSubNavigation(): array
    {
        return UserResource::listSubNavigation($this);
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
