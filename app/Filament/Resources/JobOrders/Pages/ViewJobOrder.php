<?php

namespace App\Filament\Resources\JobOrders\Pages;

use App\Filament\Resources\CostEstimates\CostEstimateResource;
use App\Filament\Resources\Dispatches\DispatchResource;
use App\Filament\Resources\JobOrders\Actions\JobOrderActions;
use App\Filament\Resources\JobOrders\Actions\JobOrderCostActions;
use App\Filament\Resources\JobOrders\Actions\JobOrderWorkflowActions;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Support\PanelAccess;
use App\Services\JobOrders\JobDraft;
use App\Services\JobOrders\JobSpecificationNormalizer;
use App\Support\Permissions;
use App\UserRole;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class ViewJobOrder extends ViewRecord
{
    protected static string $resource = JobOrderResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->getRecord()->job_order_number;
    }

    public function getSubheading(): string
    {
        $job = $this->getRecord();
        $status = ucfirst((string) $job->status);

        if (in_array((string) $job->status, ['production', 'completed'], true)) {
            return $status.' · '.number_format($job->produced_quantity).' of '.number_format($job->quantity).' produced';
        }

        return $status;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $filtered = Arr::only($data, [
            'name', 'production_mode', 'partner_id', 'job_type', 'quantity', 'size',
            'services', 'paper', 'deliverables', 'instructions', 'remarks',
            'submission_date', 'proof_due_date', 'production_due_date',
            ...(PanelAccess::canSeeMoneyValues() ? ['due_date', 'cost_estimate_id', 'source_estimate_id', 'subtotal', 'tax_amount', 'total'] : []),
        ]);

        if (! PanelAccess::canSeeMoneyValues() && is_array($filtered['services'] ?? null)) {
            unset($filtered['services']['commercial']);
        }

        $filtered['services'] = app(JobSpecificationNormalizer::class)->forForm(
            (string) ($filtered['job_type'] ?? 'packages'),
            is_array($filtered['services'] ?? null) ? $filtered['services'] : [],
        );

        $filtered['services'] = app(JobDraft::class)->publicServices($filtered['services']);

        return $filtered;
    }

    protected function afterActionCalled(Action $action): void
    {
        parent::afterActionCalled($action);

        if ($this->hasRecord() && in_array($action->getName(), [
            'assign_designer', 'assign_typist', 'cancel_job_order', 'link_cost_estimate', 'record_estimated_costs',
        ], true)) {
            $this->getRecord()->refresh();
            $this->refreshFormData([
                'instructions', 'remarks', 'size', 'paper', 'deliverables', 'services',
                ...(PanelAccess::canSeeMoneyValues() ? ['cost_estimate_id', 'source_estimate_id', 'subtotal', 'tax_amount', 'total'] : []),
            ]);
        }
    }

    public function getRelationManagersContentComponent(): Component
    {
        return Group::make([parent::getRelationManagersContentComponent()])
            ->id('job-order-files')->columnSpanFull();
    }

    protected function getHeaderActions(): array
    {
        $record = $this->getRecord();
        $primary = match (true) {
            (string) $record->status === 'draft' && Gate::allows('runWorkflowAction', [$record, 'activate']) => JobOrderActions::activate(),
            (string) $record->status === 'design' && $record->productionReleaseIssues() === [] && Gate::allows('runWorkflowAction', [$record, 'send_to_production']) => JobOrderWorkflowActions::sendToProduction(),
            (string) $record->status === 'design' && filled($record->deliverables) && ! $record->isReadyForProduction() && Permissions::allows('job-orders', 'review_files', in_array(Permissions::legacyRole(), [UserRole::Admin, UserRole::Operations, UserRole::Design, UserRole::Typist], true)) => Action::make('review_files')->label('Review required files')->icon('heroicon-o-document-check')->url('#job-order-files'),
            (string) $record->status === 'production' && ! $record->production_completed_at && (empty($record->deliverables) || $record->isReadyForProduction()) && Gate::allows('logProduction', $record) => JobOrderWorkflowActions::logProduction(),
            $record->requiresCostedStockReceipt() && $record->production_completed_at && ! $record->stock_received_at
                && (string) $record->status === 'production' && Gate::allows('reviewProductionCost', [$record, 'receive_finished_stock']) => $record->actual_production_costs
                    ? JobOrderCostActions::receive()
                    : JobOrderCostActions::worksheet(actual: true),
            Permissions::allows('job-orders', 'pay', PanelAccess::canAccessFinanceSection()) && $record->balance > 0 && Gate::allows('recordPayment', [$record, 'pay']) => JobOrderActions::pay(),
            Permissions::allows('job-orders', 'create_dispatch', PanelAccess::canAccessWarehouseSection()) && in_array((string) $record->status, ['production', 'completed'], true) && $record->production_mode === 'make_to_order' && $record->remaining_quantity > 0 => Action::make('create_dispatch')
                ->label('Create dispatch')->icon('heroicon-o-truck')
                ->url(DispatchResource::getUrl('create', ['job_order_id' => $record->id])),
            default => null,
        };
        $shortcuts = match ((string) $record->status) {
            'draft' => $record->job_type === 'packages' && ! $record->pricingIsLocked()
                && PanelAccess::canSeeMoneyValues() && JobOrderResource::canEdit($record)
                && CostEstimateResource::canCreate()
                ? [Action::make('review_estimate')->label('Review estimate')->color('gray')->icon('heroicon-o-calculator')
                    ->url(JobOrderResource::getUrl('edit', ['record' => $record, 'review' => 1]))] : [],
            'design' => [JobOrderWorkflowActions::assignDesigner(), JobOrderWorkflowActions::assignTypist()],
            'production' => [JobOrderWorkflowActions::requestMaterials(), JobOrderActions::print()],
            'completed', 'cancelled' => [JobOrderActions::reorder()],
            default => [],
        };
        $actions = array_filter([$primary?->color('primary'), ...$shortcuts]);
        $promoted = array_map(fn (Action $action): string => $action->getName(), $actions);
        $secondary = JobOrderActions::make();
        $secondary->actions(array_filter($secondary->getActions(), fn (Action $action): bool => ! in_array($action->getName(), $promoted, true)));

        return [...$actions, $secondary];
    }
}
