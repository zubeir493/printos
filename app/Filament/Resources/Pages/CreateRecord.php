<?php

namespace App\Filament\Resources\Pages;

use Filament\Resources\Pages\CreateRecord as BaseCreateRecord;

abstract class CreateRecord extends BaseCreateRecord
{
    protected static bool $canCreateAnother = false;

    protected function getRedirectUrl(): string
    {
        $redirect = parent::getRedirectUrl();

        if (! static::getResource()::canViewAny() && $redirect === $this->getResourceUrl(parameters: $this->getRedirectUrlParameters())) {
            return route('filament.admin.pages.dashboard');
        }

        return $redirect;
    }
}
