<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Enums\UserPermission;
use App\Filament\Resources\UserResource;
use Filament\Resources\Pages\CreateRecord;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return UserResource::enforceScope($data, editing: false);
    }

    /** A new account opens on its permissions tab, so they can be set right away. */
    protected function getRedirectUrl(): string
    {
        return UserPermission::supportsOverrides((int) $this->getRecord()->role)
            ? UserResource::getUrl('permissions', ['record' => $this->getRecord()])
            : UserResource::getUrl('index');
    }
}
