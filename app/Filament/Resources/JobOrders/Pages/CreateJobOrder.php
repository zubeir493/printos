<?php

namespace App\Filament\Resources\JobOrders\Pages;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\Pages\CreateRecord;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;

class CreateJobOrder extends CreateRecord
{
    protected static string $resource = JobOrderResource::class;

    public function getTitle(): string
    {
        return 'New Job Ticket';
    }

    protected ?bool $hasDatabaseTransactions = true;

    protected static bool $canCreateAnother = false;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return [...$data, 'status' => 'draft', 'uses_production_ticket' => true];
    }

    protected function handleRecordCreation(array $data): Model
    {
        $job = parent::handleRecordCreation($data);
        if (filled($this->data['components'] ?? [])) {
            $job->components()->delete();
        }

        return $job;
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Save draft');
    }
}
