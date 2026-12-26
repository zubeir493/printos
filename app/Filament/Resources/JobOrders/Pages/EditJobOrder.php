<?php

namespace App\Filament\Resources\JobOrders\Pages;

use App\Filament\Resources\JobOrders\Actions\JobOrderActions;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Models\JobOrder;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class EditJobOrder extends EditRecord
{
    protected ?bool $hasDatabaseTransactions = true;

    protected static string $resource = JobOrderResource::class;

    public function getTitle(): string|Htmlable
    {
        return 'Edit '.$this->getRecord()->job_order_number;
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return Arr::only($data, (new JobOrder)->getFillable());
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): Model {
            $locked = $record->newQuery()->lockForUpdate()->findOrFail($record->getKey());
            Gate::authorize('update', $locked);
            if (($locked->sales_order_item_id || (string) $locked->status !== 'draft') && array_key_exists('quantity', $data) && (int) $data['quantity'] !== $locked->quantity) {
                throw ValidationException::withMessages(['quantity' => 'Quantity is locked to the original specification.']);
            }
            $locked->update($data);

            return $locked;
        }, attempts: 3);
    }

    protected function getHeaderActions(): array
    {
        return [
            JobOrderActions::make(includeDelete: true),
        ];
    }
}
