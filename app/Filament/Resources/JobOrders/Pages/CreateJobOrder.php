<?php

namespace App\Filament\Resources\JobOrders\Pages;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\Pages\CreateRecord;
use App\Filament\Support\PanelAccess;
use App\Models\DielineImposition;
use App\Services\JobOrders\DuplicateJobOrder;
use App\Services\JobOrders\JobDraft;
use App\Services\JobOrders\JobOrderCalculationService;
use App\Services\JobOrders\JobProductionCosting;
use App\Support\Permissions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class CreateJobOrder extends CreateRecord
{
    use ReviewsJobEstimate;

    protected static string $resource = JobOrderResource::class;

    protected static bool $canCreateAnother = false;

    #[Locked]
    public ?int $reorderId = null;

    #[Locked]
    public ?string $sourceNumber = null;

    #[Locked]
    public ?float $oldPrice = null;

    public function getTitle(): string
    {
        return $this->sourceNumber ? 'Reorder '.$this->sourceNumber : 'New job';
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make($this->commercialActions())->label('More actions')->icon('heroicon-o-ellipsis-horizontal')->color('gray')->button(),
            Action::make('history')->label('Customer history')->icon('heroicon-o-clock')->color('gray')
                ->visible(fn (): bool => $this->jobBrief === null && filled($this->data['partner_id'] ?? null)
                    && ($this->data['production_mode'] ?? null) === 'make_to_order'
                    && Permissions::allows('job-orders', 'reorder') && JobOrderResource::canViewAny())
                ->modalHeading('Repeat a previous job')->modalSubmitActionLabel('Start reorder')
                ->schema([
                    Select::make('job')->label('Search jobs for this customer')->searchable()->required()
                        ->getSearchResultsUsing(fn (string $search): array => JobOrderResource::getEloquentQuery()
                            ->repeatable()
                            ->where('partner_id', $this->data['partner_id'])
                            ->where(fn ($query) => $query->where('name', 'like', "%{$search}%")->orWhere('job_order_number', 'like', "%{$search}%")
                                ->orWhereHas('partner', fn ($partners) => $partners->where('name', 'like', "%{$search}%")))
                            ->latest('id')->limit(25)->get()->filter(fn ($job): bool => JobOrderResource::canView($job))
                            ->mapWithKeys(fn ($job): array => [$job->id => implode(' · ', [$job->partner?->name ?? 'Internal', $job->name, $job->job_order_number, number_format($job->quantity)])])->all())
                        ->getOptionLabelUsing(function ($value): ?string {
                            $job = JobOrderResource::getEloquentQuery()->repeatable()
                                ->where('partner_id', $this->data['partner_id'] ?? null)->find($value);

                            return $job && JobOrderResource::canView($job) ? $job->job_order_number.' · '.$job->name : null;
                        }),
                ])->action(function (array $data): void {
                    abort_unless(filled($this->data['partner_id'] ?? null), 403);
                    $job = JobOrderResource::getEloquentQuery()->repeatable()
                        ->where('partner_id', $this->data['partner_id'])->findOrFail($data['job']);
                    abort_unless(JobOrderResource::canView($job), 403);
                    $this->redirect(JobOrderResource::getUrl('create', ['reorder' => $job->id]));
                }),
        ];
    }

    public function mount(): void
    {
        parent::mount();

        if ($id = request()->integer('reorder')) {
            $source = JobOrderResource::getEloquentQuery()->findOrFail($id);
            $draft = app(DuplicateJobOrder::class)->handle($source);
            $this->reorderId = $source->id;
            $this->sourceNumber = $source->job_order_number;
            if (PanelAccess::canSetJobPrice() && ! $source->isInternal() && $source->quantity > 0 && ($source->subtotal > 0 || isset($source->services['commercial']['agreed_unit_price']))) {
                $this->oldPrice = (float) ($source->services['commercial']['agreed_net_total'] ?? $source->subtotal) / $source->quantity;
            }
            $this->reviewedServices = $draft->services;
            $this->form->fill([...$this->data, ...$draft->toArray(), 'production_due_date' => null, 'unit_price' => null]);

            return;
        }
        $impositionId = request()->integer('dieline_imposition_id');
        if ($impositionId > 0) {
            $imposition = DielineImposition::query()->with('dieline')->where('status', 'completed')->find($impositionId);
            if ($imposition) {
                $defaults = app(JobOrderCalculationService::class)->defaultsFromImposition($imposition);
                if ($partnerId = request()->integer('partner_id')) {
                    $defaults['partner_id'] = $partnerId;
                }
                if ($qty = request()->integer('quantity')) {
                    $defaults['quantity'] = $qty;
                }
                $this->reviewedServices = $defaults['services'];
                $this->form->fill([...($this->data ?? []), ...$defaults]);
            }
        }
    }

    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): Model {
            $data = app(JobDraft::class)->attributes($data, null, $this->reviewedServices);
            if ($this->selectedRevision && blank($data['cost_estimate_id'] ?? null)) {
                $data['source_estimate_id'] = $this->selectedRevision;
                if (isset($data['calculation_snapshot'])) {
                    $data['calculation_snapshot']['source_estimate_id'] = $this->selectedRevision;
                }
            }
            if ($this->reorderId) {
                $source = JobOrderResource::getEloquentQuery()->findOrFail($this->reorderId);
                $draft = app(DuplicateJobOrder::class)->handle($source);
                if ($draft->production_mode !== $data['production_mode'] || $draft->partner_id != ($data['partner_id'] ?? null)) {
                    throw ValidationException::withMessages(['data.name' => 'Start a new job to change the customer or job source.']);
                }
                $data['services']['product']['repeat_of'] = $this->reorderId;
                $data['output_inventory_item_id'] = $draft->output_inventory_item_id;
            }
            $data += ['submission_date' => today(), 'status' => 'draft', 'uses_production_ticket' => true, 'paper' => [], 'deliverables' => [], 'cost_calc_file' => null];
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
