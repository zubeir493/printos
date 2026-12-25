<?php

namespace App\Filament\Resources\JobOrders\Pages;

use App\Filament\Resources\CostEstimates\CostEstimateResource;
use App\Filament\Resources\Dispatches\DispatchResource;
use App\Filament\Resources\JobOrders\Actions\JobOrderActions;
use App\Filament\Resources\JobOrders\Actions\JobOrderCostActions;
use App\Filament\Resources\JobOrders\Actions\JobOrderWorkflowActions;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\JobOrders\RelationManagers\ArtworksRelationManager;
use App\Filament\Resources\JobOrders\RelationManagers\MaterialRequestsRelationManager;
use App\Filament\Resources\JobOrders\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\JobOrders\RelationManagers\TextFilesRelationManager;
use App\Filament\Resources\JobOrders\Schemas\JobOrderWorkspace;
use App\Filament\Support\PanelAccess;
use App\Support\Permissions;
use App\UserRole;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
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
        $status = ucfirst($job->production_status);

        if ($job->production_status === 'completed' && $job->produced_quantity <= 0) {
            return $status.' · Output not recorded';
        }
        if (in_array((string) $job->status, ['production', 'completed'], true)) {
            return $status.' · '.number_format($job->produced_quantity).' of '.number_format($job->quantity).' produced';
        }

        return $status;
    }

    protected function afterActionCalled(Action $action): void
    {
        parent::afterActionCalled($action);
        $this->getRecord()->refresh();
        $this->cacheSchema('infolist');
        $this->cacheSchema('content');
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->columns(['default' => 1, 'lg' => 3])->components(JobOrderWorkspace::overview($this->getRecord()));
    }

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getRelationManagersContentComponent(): Component
    {
        return parent::getRelationManagersContentComponent()->extraAttributes(['class' => 'job-workspace-tabs']);
    }

    public function getContentTabLabel(): ?string
    {
        return 'Overview';
    }

    public function getTabComponents(): array
    {
        $job = $this->getRecord();
        $managers = $this->getCachedRelationManagers();
        $manager = fn (string $class): array => in_array($class, $managers, true) ? [
            Livewire::make($class, $this->getRelationManagerLivewireData())->key($class),
        ] : [];
        $financials = PanelAccess::canViewJobCosts() || (! $job->isInternal() && (PanelAccess::canViewJobPrices() || PanelAccess::canViewJobPayments()));

        return array_filter([
            '' => $this->getContentTabComponent(),
            'production' => Tab::make('Production')->schema(JobOrderWorkspace::production($job)),
            'materials' => Tab::make('Materials')->schema([...JobOrderWorkspace::materials($job), ...$manager(MaterialRequestsRelationManager::class)]),
            'artwork' => Tab::make('Artwork')->schema([...JobOrderWorkspace::artwork($job), ...$manager(ArtworksRelationManager::class), ...$manager(TextFilesRelationManager::class)]),
            'financials' => $financials ? Tab::make('Financials')->schema([...JobOrderWorkspace::financials($job), ...$manager(PaymentsRelationManager::class)]) : null,
            'activity' => Tab::make('Activity')->schema(JobOrderWorkspace::activity($job)),
        ]);
    }

    protected function getHeaderActions(): array
    {
        $record = $this->getRecord();
        $primary = match (true) {
            (string) $record->status === 'draft' && Gate::allows('runWorkflowAction', [$record, 'activate']) => JobOrderActions::activate(),
            (string) $record->status === 'design' && $record->productionReleaseIssues() === [] && Gate::allows('runWorkflowAction', [$record, 'send_to_production']) => JobOrderWorkflowActions::sendToProduction(),
            (string) $record->status === 'design' && filled($record->deliverables) && ! $record->isReadyForProduction() && Permissions::allows('job-orders', 'review_files', in_array(Permissions::legacyRole(), [UserRole::Admin, UserRole::Operations, UserRole::Design, UserRole::Typist], true)) => Action::make('review_files')->label('Review required files')->icon('heroicon-o-document-check')->url(JobOrderResource::getUrl('view', ['record' => $record, 'relation' => 'artwork'])),
            (string) $record->status === 'production' && ! $record->production_completed_at && (empty($record->deliverables) || $record->isReadyForProduction()) && Gate::allows('logProduction', $record) => JobOrderWorkflowActions::logProduction(),
            $record->requiresCostedStockReceipt() && $record->production_completed_at && ! $record->stock_received_at
                && (string) $record->status === 'production' && Gate::allows('reviewProductionCost', [$record, 'receive_finished_stock']) => $record->actual_production_costs
                    ? JobOrderCostActions::receive()
                    : JobOrderCostActions::worksheet(actual: true),
            Permissions::allows('job-orders', 'create_dispatch', PanelAccess::canAccessWarehouseSection()) && in_array((string) $record->status, ['production', 'completed'], true) && $record->production_mode === 'make_to_order' && $record->remaining_quantity > 0 => Action::make('create_dispatch')
                ->label('Create dispatch')->icon('heroicon-o-truck')
                ->url(DispatchResource::getUrl('create', ['job_order_id' => $record->id])),
            default => null,
        };
        $shortcuts = match ((string) $record->status) {
            'draft' => [],
            'design' => [JobOrderWorkflowActions::assignDesigner(), JobOrderWorkflowActions::assignTypist()],
            'production' => [JobOrderWorkflowActions::requestMaterials(), JobOrderActions::print()],
            'completed', 'cancelled' => [JobOrderActions::reorder()],
            default => [],
        };
        $actions = array_filter([$primary?->color('primary'), ...$shortcuts]);
        $promoted = array_map(fn (Action $action): string => $action->getName(), $actions);
        $secondary = JobOrderActions::make();
        $secondary->actions([
            ...array_filter($secondary->getActions(), fn (Action $action): bool => ! in_array($action->getName(), $promoted, true)),
            JobOrderCostActions::agreedPrice(),
            Action::make('reviewEstimate')->label('Review estimate')->icon('heroicon-o-calculator')
                ->visible(fn (): bool => in_array($record->job_type, ['packages', 'books', 'labels', 'stickers'], true) && ! $record->pricingIsLocked() && PanelAccess::canViewJobCosts() && ($record->isInternal() || (PanelAccess::canViewJobProfitability() && PanelAccess::canSetJobPrice())) && JobOrderResource::canEdit($record) && CostEstimateResource::canCreate())
                ->url(JobOrderResource::getUrl('edit', ['record' => $record, 'review' => 1])),
        ]);

        return [...$actions, $secondary];
    }
}
