<?php

namespace App\Filament\Resources\JobOrders\Pages;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\Pages\CreateRecord;
use App\Models\DielineImposition;
use App\Services\JobOrders\JobOrderCalculationService;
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

    public function mount(): void
    {
        parent::mount();

        $impositionId = request()->integer('dieline_imposition_id');
        if ($impositionId > 0) {
            $imposition = DielineImposition::query()->with('dieline')->find($impositionId);
            if ($imposition) {
                $defaults = app(JobOrderCalculationService::class)->defaultsFromImposition($imposition);
                if ($partnerId = request()->integer('partner_id')) {
                    $defaults['partner_id'] = $partnerId;
                }
                if ($qty = request()->integer('quantity')) {
                    $defaults['quantity'] = $qty;
                }
                $this->form->fill([...($this->data ?? []), ...$defaults]);
            }
        }
    }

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

        $sanitizedServices = $normalizer->sanitizeForSave($jobType, $rawServices);
        $extra = [];
        if (($sanitizedServices['costing_version'] ?? null) === 'sheetfed-v2'
            && empty($data['cost_estimate_id'])
            && ($data['production_mode'] ?? 'make_to_order') === 'make_to_order') {
            $preview = app(JobOrderCalculationService::class)->preview([
                ...$data,
                'services' => $sanitizedServices,
            ]);
            $extra['machine_plan'] = $preview['machine_plan'];
            $extra['calculation_snapshot'] = $preview['calculation_snapshot'];
            if ($preview['is_complete']) {
                $extra['estimated_production_costs'] = $preview['estimated_production_costs'];
            }
        }

        return [
            ...$data,
            ...$extra,
            'source_estimate_id' => $data['source_estimate_id'] ?? $data['cost_estimate_id'] ?? null,
            'services' => $sanitizedServices,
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
