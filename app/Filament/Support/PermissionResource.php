<?php

namespace App\Filament\Support;

use App\Support\Permissions;
use BackedEnum;
use Filament\Navigation\NavigationItem;
use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

use function Filament\Support\original_request;

abstract class PermissionResource extends Resource
{
    public static function canAccess(): bool
    {
        if (static::canViewAny()) {
            return true;
        }

        $user = auth()->user();

        return $user && (
            Permissions::configured($user, static::getSlug(), 'view') === true
            || Permissions::configured($user, static::getSlug(), 'update') === true
            || Permissions::configured($user, static::getSlug(), 'create') === true
        );
    }

    public static function registerNavigationItems(): void
    {
        if (static::canViewAny() || (static::hasPage('create') && static::canCreate())) {
            parent::registerNavigationItems();
        }
    }

    public static function getNavigationItems(): array
    {
        if (static::canViewAny()) {
            return parent::getNavigationItems();
        }

        if (! static::hasPage('create') || ! static::canCreate()) {
            return [];
        }

        return [
            NavigationItem::make('New '.static::getModelLabel())
                ->key(static::class)
                ->group(static::getNavigationGroup())
                ->icon(static::getNavigationIcon())
                ->sort(static::getNavigationSort())
                ->url(static::getUrl('create'))
                ->activeWhen(fn (): bool => original_request()->routeIs(static::getRouteBaseName().'.create')),
        ];
    }

    public static function recordViewUrl(Model $record): ?string
    {
        return static::canView($record) ? static::getUrl('view', ['record' => $record]) : null;
    }

    public static function canGloballySearch(): bool
    {
        return static::canViewAny() && parent::canGloballySearch();
    }

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $ability = match (true) {
            $action instanceof BackedEnum => $action->value,
            $action instanceof UnitEnum => $action->name,
            default => $action,
        };

        if (! static::permits($ability)) {
            return Response::deny();
        }

        $response = parent::getAuthorizationResponse($action, $record);

        if ($response->denied()) {
            return $response;
        }

        $check = match ($ability) {
            'viewAny' => 'allowsViewAny',
            'view' => 'allowsView',
            'create' => 'allowsCreate',
            'update' => 'allowsEdit',
            'delete' => 'allowsDelete',
            'deleteAny' => 'allowsDeleteAny',
            default => null,
        };

        if ($check && method_exists(static::class, $check)
            && (in_array($ability, ['view', 'update', 'delete'], true) ? (! $record || ! static::{$check}($record)) : ! static::{$check}())) {
            return Response::deny();
        }

        return $response;
    }

    protected static function permits(string $ability, ?bool $legacy = null): bool
    {
        return Permissions::allows(static::getSlug(), $ability, $legacy);
    }
}
