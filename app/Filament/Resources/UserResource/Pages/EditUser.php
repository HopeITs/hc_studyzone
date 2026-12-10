<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user';

    public static function getNavigationLabel(): string
    {
        return __('general.user_permissions.matrix.tabs.details');
    }

    /** Hides the details tab from anyone who may only read the account. */
    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        return $record instanceof User ? UserResource::canEdit($record) : parent::canAccess($parameters);
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return UserResource::enforceScope($data, editing: true);
    }

    protected function getRedirectUrl(): ?string
    {
        return $this->getResource()::getUrl('index');
    }
}
