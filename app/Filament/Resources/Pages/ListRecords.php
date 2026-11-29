<?php

namespace App\Filament\Resources\Pages;

use Filament\Resources\Pages\ListRecords as BaseListRecords;
use Filament\Support\Components\Attributes\Unexposed;

abstract class ListRecords extends BaseListRecords
{
    #[Unexposed]
    public static function authorizeResourceAccess(): void
    {
        static::getResource()::authorize('viewAny');
    }
}
