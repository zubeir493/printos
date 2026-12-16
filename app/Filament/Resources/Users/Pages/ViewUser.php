<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Support\Permissions;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            UserResource::editPermissionsAction(),
            UserResource::saveAsBlueprintAction(
                afterSaved: fn () => $this->redirect(UserResource::getUrl('view', ['record' => $this->getRecord()]), navigate: true),
            )->visible(function (): bool {
                /** @var User $record */
                $record = $this->getRecord();

                return UserResource::canManageBlueprints()
                    && ! Permissions::isAdmin($record)
                    && $record->overrideSummary()['total'] > 0;
            }),
            EditAction::make(),
        ];
    }
}
