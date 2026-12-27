<?php

namespace App\Filament\Resources\Proformas\Pages;

use App\Filament\Resources\CostEstimates\CostEstimateResource;
use App\Filament\Resources\Pages\ListRecords;
use App\Filament\Resources\Proformas\ProformaResource;
use App\Models\CostEstimate;
use App\Models\Proforma;
use App\Services\Costing\CostEstimateService;
use App\Services\Proformas\ProformaPdfService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Facades\Gate;

class ListProformas extends ListRecords
{
    protected static string $resource = ProformaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('bundleEstimates')
                ->label('Bundle estimates')
                ->visible(fn (): bool => ProformaResource::canCreate() && CostEstimateResource::canViewAny())
                ->schema([
                    Select::make('estimate_ids')->multiple()->required()->minItems(1)
                        ->label('Customer estimates')->searchable()
                        ->options(fn (): array => CostEstimate::query()->whereIn('status', ['finalized', 'draft'])->whereNotNull('partner_id')
                            ->with('partner')->latest('id')->get()->mapWithKeys(fn ($row): array => [$row->id => $row->estimate_number.' · '.$row->partner?->name.' · '.$row->description])->all()),
                    DatePicker::make('expiry_date')->default(today()->addDays(15))->minDate(today())->required(),
                    TextInput::make('payment_terms')->required()->default('Payment due on delivery')->maxLength(255),
                ])
                ->action(function (array $data) {
                    Gate::authorize('create', Proforma::class);
                    Gate::authorize('viewAny', CostEstimate::class);
                    $quote = app(CostEstimateService::class)->bundle($data['estimate_ids'], $data);

                    return app(ProformaPdfService::class)->downloadResponse($quote);
                }),
            CreateAction::make(),
        ];
    }
}
