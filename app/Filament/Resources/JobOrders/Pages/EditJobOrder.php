<?php

namespace App\Filament\Resources\JobOrders\Pages;

use App\Filament\Resources\JobOrders\Actions\JobOrderActions;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Services\JobOrders\JobProductionCosting;
use App\Services\JobOrders\JobSpecificationNormalizer;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class EditJobOrder extends EditRecord
{
    protected static string $resource = JobOrderResource::class;

    public function getTitle(): string|Htmlable
    {
        return 'Edit '.$this->getRecord()->job_order_number;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $jobType = (string) ($data['job_type'] ?? 'packages');
        $rawServices = is_array($data['services'] ?? null) ? $data['services'] : [];
        $data['services'] = app(JobSpecificationNormalizer::class)->forForm($jobType, $rawServices);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $normalizer = app(JobSpecificationNormalizer::class);
        $jobType = (string) ($data['job_type'] ?? $this->getRecord()->job_type ?? 'packages');
        $rawServices = is_array($data['services'] ?? null) ? $data['services'] : [];

        $errors = $normalizer->validate($jobType, $rawServices);
        if ($errors !== []) {
            $prefixed = [];
            foreach ($errors as $field => $message) {
                $prefixed["data.{$field}"] = $message;
            }
            throw ValidationException::withMessages($prefixed);
        }

        $existing = is_array($this->getRecord()->services) ? $this->getRecord()->services : null;
        $data['services'] = $normalizer->sanitizeForSave($jobType, $rawServices, $existing);

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): Model {
            $locked = $record->newQuery()->lockForUpdate()->findOrFail($record->getKey());
            Gate::authorize('update', $locked);
            $changeEstimate = array_key_exists('cost_estimate_id', $data);
            $estimateId = Arr::pull($data, 'cost_estimate_id');
            $locked->update($data);
            if ($changeEstimate) {
                app(JobProductionCosting::class)->useEstimate($locked, filled($estimateId) ? (int) $estimateId : null);
            }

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
