<?php

namespace App\Filament\Resources\Pages;

use Filament\Resources\Pages\ManageRecords as BaseManageRecords;
use Filament\Support\Components\Attributes\Unexposed;

abstract class ManageRecords extends BaseManageRecords
{
    #[Unexposed]
    public static function authorizeResourceAccess(): void
    {
        static::getResource()::authorize('viewAny');
    }
}
