<?php

namespace App\Filament\Resources\JobOrders\Pages;

use App\Filament\Resources\JobOrders\Actions\JobOrderActions;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Support\PanelAccess;
use App\Services\JobOrders\JobDraft;
use App\Services\JobOrders\JobProductionCosting;
use App\Services\JobOrders\JobSpecificationNormalizer;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class EditJobOrder extends EditRecord
{
    use ReviewsJobEstimate;

    protected static string $resource = JobOrderResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        if (request()->boolean('review')) {
            $this->reviewEstimate();
        }
    }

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

        $data['services'] = app(JobDraft::class)->publicServices($data['services']);

        if (PanelAccess::canSetJobPrice() && ! $this->record->isInternal() && ! $this->record->pricingIsLocked()) {
            $commercial = $rawServices['commercial'] ?? [];
            $data['unit_price'] = $commercial['agreed_unit_price'] ?? (isset($commercial['agreed_net_total']) ? (float) $commercial['agreed_net_total'] / max(1, $this->record->quantity) : (($rawServices['costing_version'] ?? null) !== 'sheetfed-v2' && $this->record->subtotal > 0 ? (float) $this->record->subtotal / max(1, $this->record->quantity) : null));
        }

        return Arr::only($data, [
            'name', 'production_mode', 'partner_id', 'job_type', 'quantity', 'size', 'services', 'paper',
            'deliverables', 'instructions', 'remarks', 'submission_date', 'proof_due_date', 'production_due_date',
            ...(PanelAccess::canSetJobPrice() ? ['unit_price', 'due_date'] : []),
            ...(PanelAccess::canViewJobCosts() && PanelAccess::canViewJobPrices() ? ['cost_estimate_id', 'source_estimate_id'] : []),
        ]);
    }

    protected function afterSave(): void
    {
        $this->reviewedServices = [];
        $this->record->refresh();
        $this->fillForm();
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): Model {
            $locked = $record->newQuery()->lockForUpdate()->findOrFail($record->getKey());
            Gate::authorize('update', $locked);
            $data = app(JobDraft::class)->attributes($data, $locked, $this->reviewedServices);
            $changeEstimate = array_key_exists('cost_estimate_id', $data) && (int) $data['cost_estimate_id'] !== (int) $locked->cost_estimate_id;
            if ($changeEstimate && blank($data['cost_estimate_id']) && $locked->cost_estimate_id) {
                $data['source_estimate_id'] = $locked->cost_estimate_id;
                $locked->cost_estimate_id = null;
                $locked->estimated_production_costs = null;
                $locked->cost_reviewed_at = $locked->cost_reviewed_by = null;
                $changeEstimate = false;
            }
            $estimateId = Arr::pull($data, 'cost_estimate_id');
            if ($locked->cost_reviewed_at && array_key_exists('estimated_production_costs', $data)
                && ($data['estimated_production_costs'] != $locked->estimated_production_costs || $locked->subtotal != ($data['subtotal'] ?? $locked->subtotal))) {
                $locked->cost_reviewed_at = $locked->cost_reviewed_by = null;
            }
            $locked->update($data);
            if ($changeEstimate) {
                app(JobProductionCosting::class)->useEstimate($locked, filled($estimateId) ? (int) $estimateId : null);
            }

            return $locked;
        }, attempts: 3);
    }

    protected function getHeaderActions(): array
    {
        return $this->jobBrief !== null ? [] : [
            ActionGroup::make($this->commercialActions())->label('More actions')->icon('heroicon-o-ellipsis-horizontal')->color('gray')->button(),
            JobOrderActions::make(includeDelete: true),
        ];
    }
}
