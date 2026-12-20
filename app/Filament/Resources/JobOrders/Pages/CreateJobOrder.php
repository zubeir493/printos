<?php

namespace App\Filament\Resources\JobOrders\Pages;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\Pages\CreateRecord;
use App\Services\JobOrders\JobProductionCosting;
use App\Services\JobOrders\JobSpecificationNormalizer;
use Filament\Actions\Action;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateJobOrder extends CreateRecord
{
    protected static string $resource = JobOrderResource::class;

    protected static bool $canCreateAnother = false;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $normalizer = app(JobSpecificationNormalizer::class);
        $jobType = (string) ($data['job_type'] ?? 'packages');
        $rawServices = is_array($data['services'] ?? null) ? $data['services'] : [];

        $errors = $normalizer->validate($jobType, $rawServices);
        if ($errors !== []) {
            $prefixed = [];
            foreach ($errors as $field => $message) {
                $prefixed["data.{$field}"] = $message;
            }
            throw ValidationException::withMessages($prefixed);
        }

        return [
            ...$data,
            'services' => $normalizer->sanitizeForSave($jobType, $rawServices),
            'status' => 'draft',
            'uses_production_ticket' => true,
            'cost_calc_file' => null,
        ];
    }

    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): Model {
            $estimateId = Arr::pull($data, 'cost_estimate_id');
            $job = parent::handleRecordCreation($data);
            if (filled($estimateId)) {
                app(JobProductionCosting::class)->useEstimate($job, (int) $estimateId);
            }

            return $job;
        }, attempts: 3);
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Save draft');
    }
}
