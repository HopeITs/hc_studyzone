<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;

/**
 * Filament's table/page actions authorize through get*AuthorizationResponse()
 * (policies), not through canEdit()/canDelete(). Resources that express their
 * rules in can*() methods use this so those rules also guard the actions.
 *
 * The using class must declare canViewAny, canCreate, canEdit, canDelete and
 * canDeleteAny itself, otherwise those would loop back into these methods.
 */
trait AuthorizesThroughCanMethods
{
    public static function getViewAnyAuthorizationResponse(): Response
    {
        return static::canViewAny() ? Response::allow() : Response::deny();
    }

    public static function getViewAuthorizationResponse(Model $record): Response
    {
        return static::canViewAny() ? Response::allow() : Response::deny();
    }

    public static function getCreateAuthorizationResponse(): Response
    {
        return static::canCreate() ? Response::allow() : Response::deny();
    }

    public static function getEditAuthorizationResponse(Model $record): Response
    {
        return static::canEdit($record) ? Response::allow() : Response::deny();
    }

    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return static::canDelete($record) ? Response::allow() : Response::deny();
    }

    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return static::canDeleteAny() ? Response::allow() : Response::deny();
    }
}
