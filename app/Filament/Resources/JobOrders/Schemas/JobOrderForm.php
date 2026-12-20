<?php

namespace App\Filament\Resources\JobOrders\Schemas;

use App\Filament\Forms\Components\MinimalRepeater;
use App\Filament\Resources\Dielines\DielineResource;
use App\Filament\Support\PanelAccess;
use App\Models\CostEstimate;
use App\Models\Dieline;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\Setting;
use App\Services\Costing\EstimatorRecipe;
use App\Services\Costing\EstimatorRequestContext;
use App\Services\JobOrders\JobOrderCalculationService;
use App\Services\JobOrders\JobProductionCosting;
use App\Services\JobOrders\JobSpecificationNormalizer;
use App\Support\Money;
use App\Support\PrivateStorage;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn as EntryColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get as UtilitiesGet;
use Filament\Schemas\Components\Utilities\Set as UtilitiesSet;
use Filament\Schemas\Schema;
use Filament\Support\Enums\GridDirection;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Number;

class JobOrderForm
{
    public static function configure(Schema $schema): Schema
    {
        $viewing = $schema->getOperation() === 'view';
        $showCosting = ! $viewing || PanelAccess::canSeeMoneyValues();

        return $schema->components([
            Group::make()->schema([
                Section::make('Job details')->icon(Heroicon::OutlinedBriefcase)->compact()->columns(2)->schema([
                    TextInput::make('name')->label('Job name')->required()->maxLength(255)
                        ->disabled(fn (?JobOrder $record): bool => self::pricingLocked($record))->columnSpanFull(),
                    Select::make('production_mode')
                        ->label('Job source')
                        ->options([
                            'make_to_order' => 'Client job',
                            'make_to_stock' => 'Internal job',
                        ])
                        ->default('make_to_order')
                        ->live()
                        ->afterStateUpdated(fn (UtilitiesSet $set) => $set('cost_estimate_id', null))
                        ->disabled(fn (?JobOrder $record): bool => self::pricingLocked($record))
                        ->required(),
                    Select::make('partner_id')
                        ->label('Customer')
                        ->relationship('partner', 'name', modifyQueryUsing: fn ($query) => $query->where('is_customer', true))
                        ->createOptionForm([
                            TextInput::make('name')
                                ->required(),
                            TextInput::make('phone')
                                ->required(),
                            TextInput::make('email')
                                ->email(),
                            TextInput::make('address'),
                            Hidden::make('is_customer')->default(true),
                        ])
                        ->searchable()
                        ->live()
                        ->afterStateUpdated(fn (UtilitiesSet $set) => $set('cost_estimate_id', null))
                        ->disabled(fn (?JobOrder $record): bool => self::pricingLocked($record))
                        ->required(fn (UtilitiesGet $get) => $get('production_mode') !== 'make_to_stock')
                        ->hidden(fn (UtilitiesGet $get) => $get('production_mode') === 'make_to_stock')
                        ->dehydratedWhenHidden()
                        ->dehydrateStateUsing(fn (mixed $state, UtilitiesGet $get): mixed => $get('production_mode') === 'make_to_stock' ? null : $state),
                    ToggleButtons::make('job_type')
                        ->label('Product family')
                        ->options([
                            'books' => 'Books',
                            'packages' => 'Packages',
                            'vouchers' => 'Vouchers',
                            'labels' => 'Labels',
                        ])
                        ->icons([
                            'books' => Heroicon::OutlinedBookOpen,
                            'packages' => Heroicon::OutlinedCube,
                            'vouchers' => Heroicon::OutlinedTicket,
                            'labels' => Heroicon::OutlinedTag,
                        ])
                        ->columns(['default' => 2, 'md' => 4])
                        ->fullWidth()
                        ->columnSpanFull()
                        ->live()
                        ->afterStateUpdated(fn (UtilitiesSet $set) => $set('cost_estimate_id', null))
                        ->default('packages')
                        ->disabled(fn (?JobOrder $record): bool => self::pricingLocked($record))
                        ->required(),
                    ...($viewing ? self::productionDetails() : []),
                ]),
                Section::make('Specifications')->icon(Heroicon::OutlinedAdjustmentsHorizontal)->compact()->columns(2)->schema([
                    TextInput::make('quantity')->label('Run quantity')->integer()->minValue(1)->maxValue(4294967295)->required()->default(1)
                        ->disabled(fn (?JobOrder $record): bool => self::pricingLocked($record))
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (UtilitiesGet $get, UtilitiesSet $set): void {
                            if (filled($get('cost_estimate_id')) && blank($get('source_estimate_id'))) {
                                $set('source_estimate_id', $get('cost_estimate_id'));
                            }
                            self::updatePricing($get, $set);
                            if (! self::hasCartonCostingInputs($get)) {
                                $set('cost_estimate_id', null);
                            }
                        }),
                    TextInput::make('size')->label('Finished size')->placeholder('e.g. 210 x 297 mm')->maxLength(255),
                    self::bookSpecifications(),
                    self::printSpecifications(),
                    self::cartonCalculationSection($viewing),
                ]),
                Section::make('Materials and files')->icon(Heroicon::OutlinedPaperClip)->compact()->schema([
                    MinimalRepeater::make('paper')->label('Materials')
                        ->table([
                            TableColumn::make('Material')->alignLeft(),
                            TableColumn::make('Required quantity')->alignLeft(),
                            TableColumn::make('Reserve quantity')->alignLeft(),
                        ])
                        ->compact()
                        ->schema([
                            Select::make('inventory_item_id')->label('Material')
                                ->searchable()
                                ->getSearchResultsUsing(fn (string $search): array => InventoryItem::query()->rawMaterials()->where('name', 'like', "%{$search}%")->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                                ->getOptionLabelUsing(fn ($value): ?string => InventoryItem::query()->rawMaterials()->find($value)?->name)
                                ->exists('inventory_items', 'id', modifyRuleUsing: fn ($rule) => $rule->where('type', 'raw_material'))
                                ->required(fn (UtilitiesGet $get): bool => (float) $get('required_quantity') !== 0.0 || (float) $get('reserve_quantity') !== 0.0),
                            TextInput::make('required_quantity')->numeric()->minValue(0)->required()->default(0),
                            TextInput::make('reserve_quantity')->numeric()->minValue(0)->default(0),
                        ])
                        ->defaultItems(1)->columnSpanFull()->reorderable(false)
                        ->mutateDehydratedStateUsing(fn (?array $state): array => array_values(array_filter($state ?? [], fn (array $row): bool => filled($row['inventory_item_id'] ?? null))))
                        ->inlineAdd('Add material', 'add_paper'),
                    MinimalRepeater::make('deliverables')->label('Required files')
                        ->table([
                            TableColumn::make('Deliverable')->alignLeft(),
                            TableColumn::make('File type')->alignLeft(),
                        ])
                        ->compact()
                        ->schema([
                            TextInput::make('label')->label('Deliverable')->maxLength(255)
                                ->required(fn (UtilitiesGet $get): bool => $get('type') === 'text_file'),
                            Select::make('type')->options([
                                'artwork' => 'Artwork',
                                'text_file' => 'Text file',
                                'dieline' => 'Dieline',
                            ])->default('artwork')->required(),
                        ])
                        ->defaultItems(1)->columnSpanFull()->reorderable(false)
                        ->mutateDehydratedStateUsing(fn (?array $state): array => array_values(array_filter($state ?? [], fn (array $row): bool => filled($row['label'] ?? null))))
                        ->inlineAdd('Add deliverable', 'add_deliverable'),
                    ...($viewing ? [self::materialAvailability()] : []),
                ]),
                Section::make('Notes')->icon(Heroicon::OutlinedPencilSquare)->compact()->columns(2)->schema([
                    Textarea::make('instructions')->label('Production instructions')->rows(3),
                    Textarea::make('remarks')->rows(3),
                ]),
                ...($viewing && $showCosting ? [self::productionCosting()] : []),
            ])->columnSpan(['default' => 1, 'xl' => 2]),
            Section::make('Dates and costing')->icon(Heroicon::OutlinedCalendarDays)->schema([
                Grid::make(['default' => 1, 'sm' => 2, 'xl' => 1])->schema([
                    DatePicker::make('submission_date')->label('Job received')->default(now())->required(),
                    DatePicker::make('proof_due_date')->label('Proof due date')->beforeOrEqual('production_due_date'),
                    DatePicker::make('production_due_date')
                        ->label('Production due date')
                        ->default(fn () => today()->addWeek())
                        ->required(fn (?JobOrder $record): bool => ! $record || $record->uses_production_ticket),
                    DatePicker::make('due_date')
                        ->label('Payment due date')
                        ->hidden(fn (UtilitiesGet $get): bool => ! $showCosting || $get('production_mode') === 'make_to_stock')
                        ->dehydratedWhenHidden()
                        ->dehydrateStateUsing(fn (mixed $state, UtilitiesGet $get): mixed => $get('production_mode') === 'make_to_stock' ? null : $state),
                ]),
                Hidden::make('source_estimate_id'),
                Select::make('cost_estimate_id')
                    ->label('Cost estimate')
                    ->placeholder($viewing ? 'No estimate linked' : 'Select a finalized estimate')
                    ->options(function (UtilitiesGet $get, ?JobOrder $record) use ($viewing, $showCosting): array {
                        if ($viewing) {
                            return $showCosting && $record?->costEstimate
                                ? [$record->cost_estimate_id => $record->costEstimate->estimate_number]
                                : [];
                        }

                        return app(JobProductionCosting::class)
                            ->eligibleEstimates((string) $get('job_type'), (int) $get('quantity'), $get('production_mode') === 'make_to_stock' ? null : ($get('partner_id') ?: null))
                            ->pluck('estimate_number', 'id')->all();
                    })
                    ->searchable()
                    ->live()
                    ->afterStateUpdated(function (mixed $state, UtilitiesGet $get, UtilitiesSet $set): void {
                        if (blank($state)) {
                            return;
                        }
                        $estimate = CostEstimate::query()->with('lines')->find((int) $state);
                        if (! $estimate) {
                            return;
                        }
                        $set('source_estimate_id', $estimate->id);
                        if ($estimate->formula_version === 'sheetfed-v2' && empty(array_filter($get('paper') ?? [], fn ($r): bool => is_array($r) && filled($r['inventory_item_id'] ?? null)))) {
                            $projected = app(JobOrderCalculationService::class)->projectEstimate($estimate);
                            if (! empty($projected['paper'])) {
                                $set('paper', $projected['paper']);
                            }
                            if (filled($projected['size']) && blank($get('size'))) {
                                $set('size', $projected['size']);
                            }
                            if ($get('production_mode') === 'make_to_order' && $projected['subtotal'] > 0) {
                                $qty = max(1, (int) $get('quantity'));
                                $set('unit_price', round($projected['subtotal'] / $qty, 6));
                                $set('subtotal', $projected['subtotal']);
                                $set('tax_amount', $projected['tax_amount']);
                                $set('total', $projected['total']);
                            }
                        }
                    })
                    ->visible(fn (?JobOrder $record): bool => $showCosting && (! $record || $record->uses_production_ticket))
                    ->disabled(fn (?JobOrder $record): bool => filled($record?->proforma_task_id) || ($record && ! in_array((string) $record->status, ['draft', 'design'], true))),
                Select::make('services.commercial.pricing_mode')
                    ->label('Pricing mode')
                    ->options([
                        'margin' => 'Target margin',
                        'markup' => 'Markup',
                        'agreed' => 'Agreed unit price',
                    ])
                    ->default('agreed')
                    ->live()
                    ->visible(fn (UtilitiesGet $get): bool => PanelAccess::canSeeMoneyValues() && $get('production_mode') === 'make_to_order' && self::hasCartonCostingInputs($get))
                    ->afterStateUpdated(fn (UtilitiesGet $get, UtilitiesSet $set) => self::updatePricing($get, $set)),
                TextInput::make('services.commercial.profit_percent')
                    ->label(fn (UtilitiesGet $get): string => $get('services.commercial.pricing_mode') === 'markup' ? 'Markup (%)' : 'Target margin (%)')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(99.99)
                    ->default(20)
                    ->suffix('%')
                    ->live(onBlur: true)
                    ->visible(fn (UtilitiesGet $get): bool => PanelAccess::canSeeMoneyValues()
                        && $get('production_mode') === 'make_to_order'
                        && self::hasCartonCostingInputs($get)
                        && in_array($get('services.commercial.pricing_mode') ?? 'margin', ['margin', 'markup'], true))
                    ->afterStateUpdated(fn (UtilitiesGet $get, UtilitiesSet $set) => self::updatePricing($get, $set)),
                TextInput::make('unit_price')->label('Customer unit price')->numeric()->minValue(0)
                    ->suffix(fn (): string => Money::suffix())
                    ->formatStateUsing(fn (mixed $state, ?JobOrder $record): ?float => $showCosting
                        ? (float) ($state ?? (($record?->subtotal ?? 0) / max(1, (int) $record?->quantity)))
                        : null)
                    ->live(onBlur: true)
                    ->dehydrated(false)
                    ->disabled(fn (?JobOrder $record): bool => $record?->pricingIsLocked() ?? false)
                    ->afterStateUpdated(fn (UtilitiesGet $get, UtilitiesSet $set) => self::updatePricing($get, $set))
                    ->visible(fn (UtilitiesGet $get): bool => PanelAccess::canSeeMoneyValues() && $get('production_mode') === 'make_to_order'),

                Hidden::make('subtotal')
                    ->default(0)
                    ->dehydrated(fn (?JobOrder $record): bool => ! $record?->pricingIsLocked())
                    ->dehydrateStateUsing(fn (UtilitiesGet $get): float => self::subtotalFromUnitPrice($get)),
                Hidden::make('tax_amount')
                    ->default(0)
                    ->dehydrated(fn (?JobOrder $record): bool => ! $record?->pricingIsLocked())
                    ->dehydrateStateUsing(fn (UtilitiesGet $get): float => self::pricing($get)['tax_amount']),
                Hidden::make('total')
                    ->default(0)
                    ->dehydrated(fn (?JobOrder $record): bool => ! $record?->pricingIsLocked())
                    ->dehydrateStateUsing(fn (UtilitiesGet $get): float => self::pricing($get)['total']),
                Placeholder::make('live_carton_diagnostics')
                    ->hiddenLabel()
                    ->visible(fn (UtilitiesGet $get): bool => PanelAccess::canSeeMoneyValues() && $get('production_mode') === 'make_to_order' && self::hasCartonCostingInputs($get))
                    ->content(fn (UtilitiesGet $get): HtmlString => self::liveCartonSummaryHtml($get)),
                Group::make([
                    Placeholder::make('summary_subtotal')
                        ->label('Subtotal')
                        ->content(fn (UtilitiesGet $get): HtmlString => self::summaryValue($get('subtotal')))
                        ->extraAttributes(['class' => 'cost-summary-metric']),
                    Placeholder::make('summary_tax_amount')
                        ->label('Tax (VAT)')
                        ->content(fn (UtilitiesGet $get): HtmlString => self::summaryValue($get('tax_amount')))
                        ->extraAttributes(['class' => 'cost-summary-metric']),
                    Placeholder::make('summary_total')
                        ->label('Total')
                        ->content(fn (UtilitiesGet $get): HtmlString => self::summaryValue($get('total'), isPrimary: true))
                        ->extraAttributes(['class' => 'cost-summary-metric cost-summary-total']),
                    Placeholder::make('summary_paid')->label('Paid')->visibleOn('view')
                        ->content(fn (JobOrder $record): HtmlString => self::summaryValue($record->paid_amount))
                        ->extraAttributes(['class' => 'cost-summary-metric']),
                    Placeholder::make('summary_balance')->label('Balance')->visibleOn('view')
                        ->content(fn (JobOrder $record): HtmlString => self::summaryValue($record->balance, isPrimary: true))
                        ->extraAttributes(['class' => 'cost-summary-metric cost-summary-total']),
                ])->extraAttributes(['class' => 'orderSummary'])
                    ->visible(fn (UtilitiesGet $get): bool => PanelAccess::canSeeMoneyValues() && $get('production_mode') === 'make_to_order'),
            ])->compact(),
        ])->columns(['default' => 1, 'xl' => 3]);
    }

    /** @return list<TextEntry> */
    private static function productionDetails(): array
    {
        return [
            TextEntry::make('designer_name')->label('Designer')
                ->state(fn (JobOrder $record): ?string => $record->designer?->name)->placeholder('Unassigned'),
            TextEntry::make('typist_name')->label('Typist')
                ->visible(fn (JobOrder $record): bool => $record->job_type === 'books')
                ->state(fn (JobOrder $record): ?string => $record->typist?->name)->placeholder('Unassigned'),
            TextEntry::make('quotation')->label('Approved quotation')
                ->visible(fn (JobOrder $record): bool => filled($record->proforma_id))
                ->state(fn (JobOrder $record): ?string => $record->proforma?->proforma_number),
            TextEntry::make('finished_product')->visible(fn (JobOrder $record): bool => $record->isInternal())
                ->state(fn (JobOrder $record): ?string => $record->outputInventoryItem?->name)->placeholder('Pending'),
            TextEntry::make('warehouse')->label('Finished-goods warehouse')
                ->visible(fn (JobOrder $record): bool => $record->isInternal() && filled($record->stock_received_at))
                ->state(fn (JobOrder $record): ?string => $record->productionWarehouse?->name),
            TextEntry::make('release_issues')->label('Production readiness')->columnSpanFull()
                ->visible(fn (JobOrder $record): bool => in_array((string) $record->status, ['draft', 'design'], true))
                ->state(fn (JobOrder $record): array => $record->productionReleaseIssues())
                ->listWithLineBreaks()->bulleted()->placeholder('Ready for release'),
        ];
    }

    private static function materialAvailability(): Section
    {
        return Section::make('Material availability')->compact()->collapsed()->columnSpanFull()
            ->visible(fn (JobOrder $record): bool => filled($record->paper))
            ->schema([
                RepeatableEntry::make('availability')->hiddenLabel()
                    ->state(fn (JobOrder $record): array => $record->materials_summary)
                    ->table([
                        EntryColumn::make('Material'), EntryColumn::make('Unit'), EntryColumn::make('Issued'),
                        EntryColumn::make('Available stock'), EntryColumn::make('Short incl. reserve'),
                    ])->schema([
                        TextEntry::make('material_name'),
                        TextEntry::make('unit'),
                        TextEntry::make('issued')->numeric(maxDecimalPlaces: 4),
                        TextEntry::make('available')->numeric(maxDecimalPlaces: 4),
                        TextEntry::make('shortage')->numeric(maxDecimalPlaces: 4)->badge()
                            ->color(fn (float $state): string => $state > 0 ? 'danger' : 'success'),
                    ]),
            ]);
    }

    private static function productionCosting(): Section
    {
        return Section::make('Production costing')->icon(Heroicon::OutlinedCalculator)->compact()->collapsed()
            ->visible(fn (JobOrder $record): bool => $record->uses_production_ticket)->columns(2)->schema([
                TextEntry::make('cost_calc_file')->label('Cost calculation file')->state(fn (JobOrder $record): ?string => $record->cost_calc_file)->formatStateUsing(fn (): string => 'Download document')
                    ->url(fn (JobOrder $record): ?string => filled($record->cost_calc_file) ? PrivateStorage::downloadUrl($record->cost_calc_file) : null)
                    ->visible(fn (JobOrder $record): bool => filled($record->cost_calc_file) && $record->cost_calc_file !== 'legacy-cost-calculation'),
                TextEntry::make('cost_reviewed_at')->label('Cost reviewed')
                    ->state(fn (JobOrder $record): ?CarbonInterface => $record->cost_reviewed_at)->dateTime()->placeholder('Pending'),
                RepeatableEntry::make('worksheet')->hiddenLabel()->columnSpanFull()
                    ->table([EntryColumn::make('Production cost'), EntryColumn::make('Estimated'), EntryColumn::make('Actual')])->state(fn (JobOrder $record): array => self::worksheet($record))
                    ->schema([
                        TextEntry::make('category')->label('Production cost'),
                        TextEntry::make('estimated')->formatStateUsing(fn ($state): string => Money::format((float) $state))->placeholder('—'),
                        TextEntry::make('actual')->formatStateUsing(fn ($state): string => Money::format((float) $state))->placeholder('—'),
                    ]),
            ]);
    }

    /** @return list<array{category: string, estimated: ?float, actual: ?float}> */
    private static function worksheet(JobOrder $job): array
    {
        $actual = $job->actual_production_costs ?? [];
        if (! $job->stock_received_at && in_array((string) $job->status, ['production', 'completed'], true)) {
            $actual['materials'] = app(JobProductionCosting::class)->issuedMaterialCost($job);
        }
        $rows = [];
        foreach (JobProductionCosting::CATEGORIES as $key => $label) {
            $rows[] = [
                'category' => $label, 'estimated' => $job->estimated_production_costs[$key] ?? null,
                'actual' => $actual[$key] ?? null,
            ];
        }
        $rows[] = [
            'category' => 'Total', 'estimated' => $job->estimated_production_costs === null ? null : array_sum($job->estimated_production_costs),
            'actual' => $actual === [] ? null : array_sum($actual),
        ];

        return $rows;
    }

    private static function bookSpecifications(): Group
    {
        return Group::make([
            TextInput::make('services.page_no')->label('Page count')->integer()->minValue(1),
            Select::make('services.binding_type')
                ->label('Binding type')
                ->options([
                    'saddle' => 'Saddle stitch',
                    'perfect' => 'Perfect binding',
                    'hardcover' => 'Hardcover',
                ]),
            TextInput::make('services.edition')->label('Edition')->maxLength(100),
            TextInput::make('services.books_per_package')->label('Books per package'),
            Grid::make(3)->columnSpanFull()->schema([
                TextInput::make('services.text_color_no')->label('Text colors'),
                TextInput::make('services.cover_color_no')->label('Cover colors'),
                TextInput::make('services.cover_ups')->label('Cover ups'),
            ]),
            Group::make([
                Checkbox::make('services.typing')->label('Typing'),
                Checkbox::make('services.layout_design')->label('Layout design'),
                Checkbox::make('services.cover_design')->label('Cover design'),
                Checkbox::make('services.selling_price')->label('Selling price on cover'),
                Checkbox::make('services.spine_has_text')->label('Spine has text'),
                Checkbox::make('services.cover_inner_printing')->label('Cover inner printing'),
                Checkbox::make('services.dont_insert_printer_name')->label('Omit printer name'),
                Checkbox::make('services.cover_proof')->label('Cover proof'),
                Checkbox::make('services.lamination')->label('Lamination'),
            ])->columns(['sm' => 2, 'lg' => 3])->columnSpanFull(),
        ])->visible(fn (UtilitiesGet $get): bool => $get('job_type') === 'books')
            ->columns(2)->columnSpanFull();
    }

    private static function printSpecifications(): Group
    {
        return Group::make([
            Placeholder::make('legacy_spec_review')
                ->hiddenLabel()
                ->columnSpanFull()
                ->visible(function (?JobOrder $record, UtilitiesGet $get): bool {
                    $jobType = (string) ($get('job_type') ?? '');
                    $flags = $record ? app(JobSpecificationNormalizer::class)->reviewFlagsFor($jobType, is_array($record->services) ? $record->services : []) : [];

                    return $flags !== [];
                })
                ->content(function (?JobOrder $record, UtilitiesGet $get): HtmlString {
                    $jobType = (string) ($get('job_type') ?? '');
                    $flags = $record ? app(JobSpecificationNormalizer::class)->reviewFlagsFor($jobType, is_array($record->services) ? $record->services : []) : [];
                    $items = implode('', array_map(fn (string $flag): string => '<li>'.e($flag).'</li>', $flags));

                    return new HtmlString('<div class="spec-alert"><strong>Specification review needed</strong><ul>'.$items.'</ul></div>');
                }),

            Grid::make(['default' => 1, 'md' => 2])
                ->columnSpanFull()
                ->extraAttributes(['class' => 'spec-split-grid'])
                ->schema([
                    Group::make([
                        ToggleButtons::make('services.product.artwork_source')
                            ->label('Artwork')
                            ->options([
                                'print_ready' => 'Print-ready',
                                'new_design' => 'New design',
                            ])
                            ->default('print_ready')
                            ->columns(['default' => 2])
                            ->gridDirection(GridDirection::Row)
                            ->fullWidth()
                            ->live()
                            ->required(fn (UtilitiesGet $get): bool => in_array($get('job_type'), JobSpecificationNormalizer::PRINT_JOB_TYPES, true))
                            ->columnSpanFull(),
                        Textarea::make('services.product.design_brief')
                            ->label('Design brief')
                            ->placeholder('Style, copy, colors, and reference notes')
                            ->rows(2)
                            ->columnSpanFull()
                            ->visible(fn (UtilitiesGet $get): bool => $get('services.product.artwork_source') === 'new_design'),
                    ])->extraAttributes(['class' => 'spec-subcard'])
                        ->columnSpan(fn (UtilitiesGet $get): array => in_array($get('job_type'), JobSpecificationNormalizer::DIELINE_JOB_TYPES, true)
                            ? ['default' => 1]
                            : ['default' => 1, 'md' => 2]),

                    Group::make([
                        ToggleButtons::make('services.product.dieline_source')
                            ->label('Dieline')
                            ->options([
                                'existing' => 'Existing',
                                'new' => 'New',
                            ])
                            ->columns(['default' => 2])
                            ->gridDirection(GridDirection::Row)
                            ->fullWidth()
                            ->live()
                            ->columnSpanFull(),
                        Select::make('services.product.dieline_id')
                            ->label('Existing dieline')
                            ->placeholder('Search saved dielines')
                            ->searchable()
                            ->live()
                            ->visible(fn (UtilitiesGet $get): bool => $get('services.product.dieline_source') === 'existing')
                            ->getSearchResultsUsing(fn (string $search): array => Dieline::query()
                                ->where('name', 'like', "%{$search}%")
                                ->latest('id')
                                ->limit(25)
                                ->pluck('name', 'id')
                                ->all())
                            ->getOptionLabelUsing(fn ($value): ?string => Dieline::query()->find($value)?->name)
                            ->afterStateUpdated(function (mixed $state, UtilitiesSet $set): void {
                                if (blank($state)) {
                                    return;
                                }
                                $dieline = Dieline::query()->find((int) $state);
                                if (! $dieline || ! is_array($dieline->dimensions)) {
                                    return;
                                }
                                $dims = $dieline->dimensions;
                                if (isset($dims['l'], $dims['w'], $dims['h'])) {
                                    $set('size', "{$dims['l']} x {$dims['w']} x {$dims['h']} mm");
                                } elseif (isset($dims['width'], $dims['height'])) {
                                    $set('size', "{$dims['width']} x {$dims['height']} mm");
                                }
                                self::revokeCartonLayoutConfirmation($set);
                            })
                            ->columnSpanFull(),
                        Grid::make(['default' => 2])
                            ->columnSpanFull()
                            ->visible(fn (UtilitiesGet $get): bool => $get('services.product.dieline_source') === 'new')
                            ->schema([
                                TextInput::make('services.product.measured_blank_width_mm')
                                    ->label('Blank width (mm)')
                                    ->numeric()
                                    ->minValue(1)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (UtilitiesSet $set) => self::revokeCartonLayoutConfirmation($set)),
                                TextInput::make('services.product.measured_blank_height_mm')
                                    ->label('Blank height (mm)')
                                    ->numeric()
                                    ->minValue(1)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (UtilitiesSet $set) => self::revokeCartonLayoutConfirmation($set)),
                                Checkbox::make('services.product.blank_dimensions_confirmed')
                                    ->label('Measured blank confirmed')
                                    ->columnSpanFull()
                                    ->inline(),
                            ]),
                    ])->extraAttributes(['class' => 'spec-subcard'])
                        ->visible(fn (UtilitiesGet $get): bool => in_array($get('job_type'), JobSpecificationNormalizer::DIELINE_JOB_TYPES, true))
                        ->columnSpan(['default' => 1]),
                ]),

            Group::make([
                ToggleButtons::make('services.components.0.print_sides')
                    ->label('Print sides')
                    ->options([
                        'one' => 'One side',
                        'both' => 'Both sides',
                        'unprinted' => 'Unprinted',
                    ])
                    ->default('one')
                    ->columns(['default' => 1, 'sm' => 3])
                    ->gridDirection(GridDirection::Row)
                    ->fullWidth()
                    ->live()
                    ->required(fn (UtilitiesGet $get): bool => in_array($get('job_type'), JobSpecificationNormalizer::PRINT_JOB_TYPES, true))
                    ->columnSpanFull(),

                Group::make([
                    ToggleButtons::make('services.components.0.front.types')
                        ->label('Front inks')
                        ->options([
                            'cmyk' => 'CMYK',
                            'spot' => 'Pantone',
                        ])
                        ->multiple()
                        ->default(['cmyk'])
                        ->columns(['default' => 2])
                        ->gridDirection(GridDirection::Row)
                        ->fullWidth()
                        ->live()
                        ->afterStateUpdated(function (mixed $state, UtilitiesGet $get, UtilitiesSet $set): void {
                            $types = is_array($state) ? $state : [];
                            if (in_array('cmyk', $types, true) && empty($get('services.components.0.front.process'))) {
                                $set('services.components.0.front.process', JobSpecificationNormalizer::PROCESS_INKS);
                            }
                        })
                        ->columnSpanFull(),
                    CheckboxList::make('services.components.0.front.process')
                        ->label('Front CMYK channels')
                        ->options(['C' => 'C (Cyan)', 'M' => 'M (Magenta)', 'Y' => 'Y (Yellow)', 'K' => 'K (Black)'])
                        ->default(JobSpecificationNormalizer::PROCESS_INKS)
                        ->columns(['default' => 2, 'sm' => 4])
                        ->gridDirection(GridDirection::Row)
                        ->live()
                        ->visible(fn (UtilitiesGet $get): bool => in_array('cmyk', (array) ($get('services.components.0.front.types') ?? []), true))
                        ->columnSpanFull(),
                    TagsInput::make('services.components.0.front.spots')
                        ->label('Front Pantone codes')
                        ->placeholder('e.g. 186 C, 123 U (comma or Enter)')
                        ->splitKeys([',', ';', 'Tab'])
                        ->trim()
                        ->extraFieldWrapperAttributes(['class' => 'spec-tags-input'])
                        ->live(onBlur: true)
                        ->visible(fn (UtilitiesGet $get): bool => in_array('spot', (array) ($get('services.components.0.front.types') ?? []), true))
                        ->required(fn (UtilitiesGet $get): bool => ($get('services.components.0.print_sides') ?? 'one') !== 'unprinted'
                            && in_array('spot', (array) ($get('services.components.0.front.types') ?? []), true))
                        ->columnSpanFull(),
                ])->visible(fn (UtilitiesGet $get): bool => ($get('services.components.0.print_sides') ?? 'one') !== 'unprinted')
                    ->columnSpanFull(),

                Group::make([
                    Grid::make(['default' => 1, 'sm' => 2])
                        ->columnSpanFull()
                        ->schema([
                            ToggleButtons::make('services.components.0.back_same_as_front')
                                ->label('Back inks')
                                ->options([
                                    'same' => 'Same as front',
                                    'different' => 'Different',
                                ])
                                ->default('same')
                                ->columns(['default' => 2])
                                ->gridDirection(GridDirection::Row)
                                ->fullWidth()
                                ->dehydrateStateUsing(fn (mixed $state): bool => ! in_array($state, [false, 0, '0', 'different'], true))
                                ->live(),
                            Select::make('services.components.0.printing_method')
                                ->label('Printing method')
                                ->options([
                                    'sheetwise' => 'Sheetwise',
                                    'work_and_turn' => 'Work-and-turn (review required)',
                                ])
                                ->default('sheetwise')
                                ->live(),
                        ]),
                    Group::make([
                        ToggleButtons::make('services.components.0.back.types')
                            ->label('Back ink types')
                            ->options([
                                'cmyk' => 'CMYK',
                                'spot' => 'Pantone',
                            ])
                            ->multiple()
                            ->default(['cmyk'])
                            ->columns(['default' => 2])
                            ->gridDirection(GridDirection::Row)
                            ->fullWidth()
                            ->live()
                            ->afterStateUpdated(function (mixed $state, UtilitiesGet $get, UtilitiesSet $set): void {
                                $types = is_array($state) ? $state : [];
                                if (in_array('cmyk', $types, true) && empty($get('services.components.0.back.process'))) {
                                    $set('services.components.0.back.process', JobSpecificationNormalizer::PROCESS_INKS);
                                }
                            })
                            ->columnSpanFull(),
                        CheckboxList::make('services.components.0.back.process')
                            ->label('Back CMYK channels')
                            ->options(['C' => 'C (Cyan)', 'M' => 'M (Magenta)', 'Y' => 'Y (Yellow)', 'K' => 'K (Black)'])
                            ->default(JobSpecificationNormalizer::PROCESS_INKS)
                            ->columns(['default' => 2, 'sm' => 4])
                            ->gridDirection(GridDirection::Row)
                            ->live()
                            ->visible(fn (UtilitiesGet $get): bool => in_array('cmyk', (array) ($get('services.components.0.back.types') ?? []), true))
                            ->columnSpanFull(),
                        TagsInput::make('services.components.0.back.spots')
                            ->label('Back Pantone codes')
                            ->placeholder('e.g. 186 C, 123 U (comma or Enter)')
                            ->splitKeys([',', ';', 'Tab'])
                            ->trim()
                            ->extraFieldWrapperAttributes(['class' => 'spec-tags-input'])
                            ->live(onBlur: true)
                            ->visible(fn (UtilitiesGet $get): bool => in_array('spot', (array) ($get('services.components.0.back.types') ?? []), true))
                            ->required(fn (UtilitiesGet $get): bool => $get('services.components.0.print_sides') === 'both'
                                && in_array($get('services.components.0.back_same_as_front'), [false, 0, '0', 'different'], true)
                                && in_array('spot', (array) ($get('services.components.0.back.types') ?? []), true))
                            ->columnSpanFull(),
                    ])->visible(fn (UtilitiesGet $get): bool => in_array($get('services.components.0.back_same_as_front'), [false, 0, '0', 'different'], true))
                        ->columnSpanFull(),
                ])->extraAttributes(['class' => 'spec-divider-top'])
                    ->visible(fn (UtilitiesGet $get): bool => $get('services.components.0.print_sides') === 'both')
                    ->columnSpanFull(),
            ])->extraAttributes(['class' => 'spec-panel'])
                ->columnSpanFull(),

            Grid::make(['default' => 1, 'sm' => 3])
                ->columnSpanFull()
                ->schema([
                    TextInput::make('services.printing_ups')
                        ->label('Printing ups')
                        ->live(onBlur: true),
                    TextInput::make('services.diecutting_ups')
                        ->label('Die-cutting ups')
                        ->live(onBlur: true)
                        ->visible(fn (UtilitiesGet $get): bool => $get('job_type') !== 'vouchers'),
                    TextInput::make('services.numbering_ups')
                        ->label('Numbering ups')
                        ->live(onBlur: true)
                        ->visible(fn (UtilitiesGet $get): bool => $get('job_type') === 'vouchers'),
                    TextInput::make('services.pieces_per_sheet')
                        ->label('Pieces per sheet')
                        ->live(onBlur: true),
                ]),
        ])->visible(fn (UtilitiesGet $get): bool => in_array($get('job_type'), JobSpecificationNormalizer::PRINT_JOB_TYPES, true))
            ->columns(1)->columnSpanFull();
    }

    private static function cartonCalculationSection(bool $viewing): Section
    {
        return Section::make('Carton layout & costing')
            ->compact()
            ->collapsed()
            ->columnSpanFull()
            ->visible(fn (UtilitiesGet $get): bool => $get('job_type') === 'packages')
            ->headerActions([
                Action::make('create_dieline_link')
                    ->label('Open dieline generator')
                    ->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->color('gray')
                    ->size('xs')
                    ->url(fn (?JobOrder $record): string => DielineResource::getUrl('index', $record ? ['job_order_id' => $record->id] : []))
                    ->openUrlInNewTab(),
                Action::make('use_calculated_values')
                    ->label('Use calculated values')
                    ->icon(Heroicon::OutlinedCalculator)
                    ->color('primary')
                    ->size('xs')
                    ->visible(fn (UtilitiesGet $get): bool => ! $viewing && self::hasCartonCostingInputs($get))
                    ->action(function (UtilitiesGet $get, UtilitiesSet $set): void {
                        $preview = self::cartonPreview($get);
                        if (! $preview) {
                            return;
                        }
                        if (! empty($preview['paper'])) {
                            $set('paper', $preview['paper']);
                        }
                        if (filled($preview['size']) && blank($get('size'))) {
                            $set('size', $preview['size']);
                        }
                        if (PanelAccess::canSeeMoneyValues() && $get('production_mode') === 'make_to_order' && $preview['is_complete']) {
                            $qty = max(1, (int) $get('quantity'));
                            $set('unit_price', round((float) $preview['subtotal'] / $qty, 6));
                            $set('subtotal', $preview['subtotal']);
                            $set('tax_amount', $preview['tax_amount']);
                            $set('total', $preview['total']);
                        }
                    }),
            ])
            ->columns(['default' => 1, 'sm' => 2])
            ->schema([
                Select::make('services.components.0.material_id')
                    ->label('Board stock')
                    ->placeholder('Select board from inventory')
                    ->searchable()
                    ->live()
                    ->options(fn (): array => app(EstimatorRequestContext::class)->materialOptions(['board', 'paper']))
                    ->afterStateUpdated(function (mixed $state, UtilitiesGet $get, UtilitiesSet $set): void {
                        self::revokeCartonLayoutConfirmation($set);
                        $set('services.costing_version', 'sheetfed-v2');
                        if (blank($get('services.components.0.machine_id')) && filled($state)) {
                            $service = app(JobOrderCalculationService::class);
                            $normalized = $service->normalizeForCalculator(self::draftDataFromGet($get));
                            $prepared = app(EstimatorRecipe::class)->prepareComponent(
                                $normalized['services']['components'][0] ?? [],
                                $normalized['services']['product'] ?? [],
                                'packages',
                            );
                            if (filled($prepared['machine_id'] ?? null)) {
                                $set('services.components.0.machine_id', $prepared['machine_id']);
                            }
                        }
                    }),
                Select::make('services.components.0.machine_id')
                    ->label('Printing press / machine')
                    ->placeholder('Auto-selected when unique')
                    ->searchable()
                    ->live()
                    ->options(fn (): array => app(EstimatorRequestContext::class)->machineOptions(['printing', 'cutting']))
                    ->afterStateUpdated(fn (UtilitiesSet $set) => self::revokeCartonLayoutConfirmation($set)),
                Select::make('services.components.0.dieline_imposition_id')
                    ->label('Completed dieline layout')
                    ->placeholder('Optional completed imposition')
                    ->searchable()
                    ->live()
                    ->options(fn (): array => app(EstimatorRequestContext::class)->impositionOptions())
                    ->afterStateUpdated(function (mixed $state, UtilitiesSet $set): void {
                        self::revokeCartonLayoutConfirmation($set);
                        $set('services.costing_version', 'sheetfed-v2');
                        if (filled($state)) {
                            $set('services.product.dieline_imposition_id', (int) $state);
                        }
                    })
                    ->columnSpanFull(),
                TextInput::make('services.components.0.bleed_mm')->label('Bleed (mm)')->numeric()->minValue(0)->default(3)->live(onBlur: true)
                    ->afterStateUpdated(fn (UtilitiesSet $set) => self::revokeCartonLayoutConfirmation($set)),
                TextInput::make('services.components.0.gap_mm')->label('Gap between blanks (mm)')->numeric()->minValue(0)->default(2)->live(onBlur: true)
                    ->afterStateUpdated(fn (UtilitiesSet $set) => self::revokeCartonLayoutConfirmation($set)),
                Select::make('services.components.0.grain_axis')->label('Grain alignment')->options([
                    'any' => 'Any orientation',
                    'width' => 'Grain along width',
                    'height' => 'Grain along height',
                ])->default('any')->live()->afterStateUpdated(fn (UtilitiesSet $set) => self::revokeCartonLayoutConfirmation($set)),
                Toggle::make('services.product.requires_gluing')->label('Requires folder-gluer')->default(true)->live()->inline(false),
                Select::make('services.components.0.plate_item_id')->label('Printing plate')->searchable()->live()
                    ->options(fn (): array => app(EstimatorRequestContext::class)->materialOptions(['plate'])),
                Select::make('services.components.0.ink_item_id')->label('Ink item')->searchable()->live()
                    ->options(fn (): array => app(EstimatorRequestContext::class)->materialOptions(['ink'])),
                TextInput::make('services.components.0.ink_coverage_percent')->label('Ink coverage (%)')->numeric()->minValue(0)->maxValue(100)->live(onBlur: true),
                Select::make('services.components.0.precut_machine_id')->label('Parent-sheet cutter')->searchable()->live()
                    ->options(fn (): array => app(EstimatorRequestContext::class)->machineOptions(['cutting'])),
                Toggle::make('services.components.0.layout_confirmed')->label('Confirm sheet layout')->default(false)->live(),
                Toggle::make('services.product.consumables_confirmed')->label('Confirm consumables & tooling')->default(false)->live(),
                Placeholder::make('carton_layout_preview')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->visible(fn (UtilitiesGet $get): bool => self::hasCartonCostingInputs($get))
                    ->content(fn (UtilitiesGet $get): HtmlString => self::cartonLayoutPreviewHtml($get)),
            ]);
    }

    private static function revokeCartonLayoutConfirmation(UtilitiesSet $set): void
    {
        $set('services.components.0.layout_confirmed', false);
        $set('services.components.0.layout_key', null);
    }

    private static function hasCartonCostingInputs(UtilitiesGet $get): bool
    {
        if ($get('job_type') !== 'packages') {
            return false;
        }

        return ($get('services.costing_version') ?? null) === 'sheetfed-v2'
            || filled($get('services.components.0.material_id'))
            || filled($get('services.components.0.machine_id'))
            || filled($get('services.components.0.dieline_imposition_id'));
    }

    /** @return array<string, mixed> */
    private static function draftDataFromGet(UtilitiesGet $get): array
    {
        return [
            'job_type' => $get('job_type') ?? 'packages',
            'quantity' => (int) ($get('quantity') ?? 1),
            'production_mode' => $get('production_mode') ?? 'make_to_order',
            'services' => is_array($get('services')) ? $get('services') : [],
        ];
    }

    /** @return array<string, mixed>|null */
    private static function cartonPreview(UtilitiesGet $get): ?array
    {
        if (! self::hasCartonCostingInputs($get)) {
            return null;
        }

        $data = self::draftDataFromGet($get);
        $mode = $data['services']['commercial']['pricing_mode'] ?? 'agreed';
        if ($mode === 'agreed') {
            $data['services']['commercial']['agreed_unit_price'] = (float) ($get('unit_price') ?? 0);
        }

        return app(JobOrderCalculationService::class)->preview($data);
    }

    private static function cartonLayoutPreviewHtml(UtilitiesGet $get): HtmlString
    {
        $preview = self::cartonPreview($get);
        if (! $preview) {
            return new HtmlString('');
        }

        $layout = $preview['layouts'][0] ?? null;
        if (! $layout) {
            $firstIssue = $preview['diagnostics'][0] ?? 'Select board, press, and blank dimensions or a completed dieline to preview layout.';

            return new HtmlString('<div class="spec-alert"><strong>Layout pending</strong><ul><li>'.e($firstIssue).'</li></ul></div>');
        }

        $sheetW = max(1, (float) $layout['sheet_width_mm']);
        $sheetH = max(1, (float) $layout['sheet_height_mm']);
        $svgW = 240;
        $svgH = (int) max(90, min(180, round($svgW * ($sheetH / $sheetW))));
        $scaleX = $svgW / $sheetW;
        $scaleY = $svgH / $sheetH;
        $rects = '';
        for ($row = 0; $row < (int) $layout['down']; $row++) {
            for ($col = 0; $col < (int) $layout['across']; $col++) {
                $x = ((float) $layout['left_mm'] + $col * ((float) $layout['cell_width_mm'] + (float) $layout['gap_mm'])) * $scaleX;
                $y = ((float) $layout['top_mm'] + $row * ((float) $layout['cell_height_mm'] + (float) $layout['gap_mm'])) * $scaleY;
                $w = (float) $layout['cell_width_mm'] * $scaleX;
                $h = (float) $layout['cell_height_mm'] * $scaleY;
                $rects .= sprintf('<rect x="%.1f" y="%.1f" width="%.1f" height="%.1f" rx="1.5" class="carton-cell" />', $x, $y, $w, $h);
            }
        }
        $svg = '<svg viewBox="0 0 '.$svgW.' '.$svgH.'" class="carton-sheet-svg" role="img" aria-label="Press sheet layout">'
            .'<rect x="0.5" y="0.5" width="'.($svgW - 1).'" height="'.($svgH - 1).'" rx="2" class="carton-sheet-bg" />'
            .$rects.'</svg>';

        $metrics = sprintf(
            '<dl class="estimator-layout-metrics">'
            .'<div><dt>Parent sheet</dt><dd>%s × %s mm</dd></div>'
            .'<div><dt>Press sheet</dt><dd>%s × %s mm</dd></div>'
            .'<div><dt>Yield</dt><dd>%d / sheet (%d / parent)</dd></div>'
            .'<div><dt>Gross press sheets</dt><dd>%s</dd></div>'
            .'<div><dt>Parent sheets required</dt><dd>%s</dd></div>'
            .'</dl>',
            e((string) $layout['parent_width_mm']),
            e((string) $layout['parent_height_mm']),
            e((string) $layout['sheet_width_mm']),
            e((string) $layout['sheet_height_mm']),
            (int) $layout['ups'],
            (int) $layout['cuts_per_parent'],
            e(number_format((int) $layout['gross_press_sheets'])),
            e(number_format((int) $layout['parent_sheets'])),
        );

        return new HtmlString('<div class="carton-layout-card">'.$svg.$metrics.'</div>');
    }

    private static function liveCartonSummaryHtml(UtilitiesGet $get): HtmlString
    {
        $preview = self::cartonPreview($get);
        if (! $preview) {
            return new HtmlString('');
        }

        $commercial = $preview['commercial'] ?? [];
        $fullCost = (float) ($commercial['production_cost'] ?? 0);
        $marginPending = (bool) ($commercial['margin_pending'] ?? false);
        $margin = $marginPending ? 'Pending' : number_format((float) ($commercial['margin_percent'] ?? 0), 2).'%';
        $negative = (bool) ($commercial['negative_margin'] ?? false);
        $shortages = collect($preview['availability'] ?? [])->where('shortage', '>', 0)->count();

        $html = '<div class="carton-live-summary">';
        $html .= '<div class="cost-summary-list-row"><span>Full cost</span><strong>'.e(Money::format($fullCost)).'</strong></div>';
        $html .= '<div class="cost-summary-list-row"><span>Margin</span><strong class="'.($negative ? 'text-danger-600 dark:text-danger-400' : '').'">'.e($margin).'</strong></div>';
        if ($shortages > 0) {
            $html .= '<div class="cost-summary-list-row"><span>Stock alert</span><strong class="text-warning-700 dark:text-warning-400">'.e("{$shortages} short").'</strong></div>';
        }
        if ($negative) {
            $html .= '<div class="carton-live-note carton-live-danger">Negative margin — cost review required.</div>';
        }
        if (! empty($preview['diagnostics'])) {
            $items = implode('', array_map(fn (string $d): string => '<li>'.e($d).'</li>', array_slice($preview['diagnostics'], 0, 4)));
            $html .= '<div class="carton-live-note"><strong>Pending inputs</strong><ul>'.$items.'</ul></div>';
        }
        $html .= '</div>';

        return new HtmlString($html);
    }

    private static function pricingLocked(?JobOrder $record): bool
    {
        return $record && (filled($record->proforma_task_id) || (string) $record->status !== 'draft');
    }

    private static function subtotalFromUnitPrice(UtilitiesGet $get): float
    {
        if ($get('production_mode') === 'make_to_stock') {
            return 0.0;
        }

        if (self::hasCartonCostingInputs($get)) {
            $mode = $get('services.commercial.pricing_mode') ?? 'agreed';
            if (in_array($mode, ['margin', 'markup'], true)) {
                $preview = self::cartonPreview($get);
                if ($preview && $preview['is_complete']) {
                    return (float) $preview['subtotal'];
                }
            }
        }

        return round((float) $get('quantity') * (float) $get('unit_price'), 2);
    }

    /** @return array{subtotal: float, tax_amount: float, total: float} */
    private static function pricing(UtilitiesGet $get): array
    {
        $subtotal = self::subtotalFromUnitPrice($get);
        $settings = Setting::getSettings();
        $tax = round($subtotal * ($settings->vat_enabled ? (float) $settings->vat_rate / 100 : 0), 2);

        return ['subtotal' => $subtotal, 'tax_amount' => $tax, 'total' => round($subtotal + $tax, 2)];
    }

    private static function updatePricing(UtilitiesGet $get, UtilitiesSet $set): void
    {
        foreach (self::pricing($get) as $field => $value) {
            $set($field, $value);
        }
    }

    private static function summaryValue(mixed $amount, bool $isPrimary = false): HtmlString
    {
        return new HtmlString(sprintf(
            '<span class="cost-summary-value%s">%s %s</span>',
            $isPrimary ? ' cost-summary-value-primary' : '',
            e(Number::format((float) ($amount ?? 0), precision: 2)),
            e(Money::suffix()),
        ));
    }
}
