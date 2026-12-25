<?php

namespace App\Filament\Resources\JobOrders\Schemas;

use App\Filament\Forms\Components\MinimalRepeater;
use App\Filament\Support\PanelAccess;
use App\Models\Dieline;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Services\Costing\EstimatorRequestContext;
use App\Services\JobOrders\JobDraft;
use App\Services\JobOrders\JobProductionCosting;
use App\Services\JobOrders\JobProductionReadiness;
use App\Services\JobOrders\JobSpecificationNormalizer;
use App\Support\Permissions;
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
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get as UtilitiesGet;
use Filament\Schemas\Components\Utilities\Set as UtilitiesSet;
use Filament\Schemas\Schema;
use Filament\Support\Enums\GridDirection;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;

class JobOrderForm
{
    public static function configure(Schema $schema): Schema
    {
        return self::quickEntry($schema);
    }

    private static function customer(): Select
    {
        return Select::make('partner_id')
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
            ->dehydrateStateUsing(fn (mixed $state, UtilitiesGet $get): mixed => $get('production_mode') === 'make_to_stock' ? null : $state);
    }

    private static function productFamily(): ToggleButtons
    {
        return ToggleButtons::make('job_type')
            ->label('Product')
            ->options([
                'books' => 'Books',
                'packages' => 'Cartons',
                'vouchers' => 'Vouchers',
                'labels' => 'Labels',
                'stickers' => 'Stickers',
            ])
            ->icons([
                'books' => Heroicon::OutlinedBookOpen,
                'packages' => Heroicon::OutlinedCube,
                'vouchers' => Heroicon::OutlinedTicket,
                'labels' => Heroicon::OutlinedTag,
                'stickers' => Heroicon::OutlinedSquare2Stack,
            ])
            ->columns(['default' => 2, 'md' => 5])
            ->gridDirection(GridDirection::Row)
            ->fullWidth()
            ->columnSpanFull()
            ->live()
            ->afterStateUpdated(fn (UtilitiesSet $set) => $set('cost_estimate_id', null))
            ->default('packages')
            ->disabled(fn (?JobOrder $record): bool => self::pricingLocked($record))
            ->required();
    }

    private static function quickEntry(Schema $schema): Schema
    {
        $page = $schema->getLivewire();
        $money = PanelAccess::canSetJobPrice();
        $canLink = PanelAccess::canViewJobCosts() && PanelAccess::canViewJobPrices();
        $isRepeat = fn (): bool => filled($page->reorderId ?? null);
        $client = fn (UtilitiesGet $get): bool => $get('production_mode') === 'make_to_order';

        return $schema->columns(['default' => 1, 'lg' => 3])->components([
            Group::make()->dense()->columnSpan(['default' => 1, 'lg' => 2])->extraAttributes(['class' => 'job-entry-fields'])->schema([
                Section::make('Job details')->icon(Heroicon::OutlinedBriefcase)->compact()->columns(['default' => 2, 'md' => 12])->schema([
                    self::productFamily()->extraAttributes(['class' => 'job-entry-products']),
                    self::customer()->placeholder('Search…')->columnSpan(['default' => 1, 'md' => 8])->disabled(fn (?JobOrder $record): bool => $isRepeat() || self::pricingLocked($record))->dehydrated(),
                    Select::make('production_mode')->label('Job source')->options(['make_to_order' => 'Client job', 'make_to_stock' => 'Internal job'])
                        ->columnSpan(fn (UtilitiesGet $get): array => ['default' => $client($get) ? 1 : 2, 'md' => $client($get) ? 4 : 12])
                        ->default('make_to_order')->live()->disabled(fn (?JobOrder $record): bool => $isRepeat() || self::pricingLocked($record))->dehydrated()
                        ->afterStateUpdated(function (UtilitiesSet $set): void {
                            $set('partner_id', null);
                            $set('unit_price', null);
                            $set('due_date', null);
                            $set('cost_estimate_id', null);
                        }),
                    TextInput::make('name')->label('Job description')->required()->maxLength(255)->disabled(fn (?JobOrder $record): bool => self::pricingLocked($record))->columnSpan(['default' => 2, 'md' => 5]),
                    TextInput::make('quantity')->label('Quantity')->required()->integer()->minValue(1)->maxValue(100000000)
                        ->columnSpan(['default' => 1, 'md' => 3])->autofocus($isRepeat)->disabled(fn (?JobOrder $record): bool => self::pricingLocked($record))
                        ->extraInputAttributes(['x-on:focus' => '$el.select()'])
                        ->live(onBlur: true),
                    DatePicker::make('production_due_date')->label('Production due')->default(fn () => today()->addWeek())->required(fn (?JobOrder $record): bool => ! $record || $record->uses_production_ticket)->native()->live()
                        ->columnSpan(['default' => 1, 'md' => 4]),
                    Textarea::make('instructions')->label('Note')->rows(1)->autosize()->maxLength(2000)
                        ->columnSpan(fn (): array => ['default' => 2, 'md' => $isRepeat() ? 8 : 12]),
                    Checkbox::make('services.product.revised_artwork')->label('Revised artwork')->extraFieldWrapperAttributes(['class' => 'job-entry-revised'])->columnSpan(['default' => 2, 'md' => 4])->visible($isRepeat)
                        ->live()->afterStateUpdated(fn (UtilitiesSet $set) => $set('services.product.consumables_confirmed', false)),
                ]),
                Section::make('Specifications')->icon(Heroicon::OutlinedAdjustmentsHorizontal)->compact()->columns(2)->schema([
                    TextInput::make('size')->label('Finished size')->maxLength(255)->live(onBlur: true)->visible(fn (UtilitiesGet $get, ?JobOrder $record): bool => $get('job_type') !== 'packages' || ($record && ($record->services['costing_version'] ?? null) !== 'sheetfed-v2')),
                    self::bookSpecifications(),
                    Grid::make(['sm' => 3])->columnSpanFull()->visible(fn (UtilitiesGet $get): bool => $get('job_type') === 'packages')->schema([
                        ...array_map(fn (string $axis): TextInput => TextInput::make('services.product.'.$axis.'_mm')->label('Finished '.$axis)->suffix('mm')
                            ->numeric()->minValue(0.01)->live(onBlur: true)
                            ->afterStateUpdated(fn (UtilitiesSet $set) => self::invalidateGeometry($set)), ['length', 'width', 'height']),
                        Select::make('services.components.0.material_id')->label('Board')->searchable()->live()
                            ->options(fn (): array => app(EstimatorRequestContext::class)->materialOptions(['board', 'paper']))
                            ->afterStateUpdated(fn (UtilitiesSet $set) => self::invalidateGeometry($set)),
                        TextInput::make('services.product.finish')->label('Finishing instructions')->placeholder('e.g. Matte lamination')->maxLength(255)->live(onBlur: true)
                            ->afterStateUpdated(fn (UtilitiesSet $set) => self::invalidateGeometry($set)),
                        TextInput::make('services.product.artwork_revision')->label('Artwork version')->placeholder('e.g. v2')->maxLength(80)->live(onBlur: true),
                    ]),
                    self::printSpecifications(),
                    Grid::make(2)->columnSpanFull()->visible(fn (UtilitiesGet $get): bool => $get('job_type') !== 'packages')->schema([
                        TextInput::make('services.product.finish')->label('Finishing instructions')->maxLength(255)->live(onBlur: true),
                        TextInput::make('services.product.artwork_revision')->label('Artwork version')->maxLength(80)->live(onBlur: true),
                    ]),
                ])->disabled(fn (?JobOrder $record): bool => filled($record?->proforma_task_id)),
                Section::make('Materials and files')->icon(Heroicon::OutlinedPaperClip)->compact()->collapsible()->collapsed(fn (?JobOrder $record): bool => ! filled($record?->paper) && ! filled($record?->deliverables))->schema([
                    MinimalRepeater::make('paper')->label('Materials')
                        ->table([
                            TableColumn::make('Material')->alignLeft(),
                            TableColumn::make('Required quantity')->alignLeft(),
                            TableColumn::make('Reserve quantity')->alignLeft(),
                        ])
                        ->compact()
                        ->schema([
                            Hidden::make('source')->default('manual')->rules(['nullable', 'in:manual,calculation']),
                            Select::make('inventory_item_id')->label('Material')
                                ->searchable()
                                ->getSearchResultsUsing(fn (string $search): array => InventoryItem::query()->rawMaterials()->where('name', 'like', "%{$search}%")->orderBy('name')->limit(50)->pluck('name', 'id')->all())
                                ->getOptionLabelUsing(fn ($value): ?string => InventoryItem::query()->rawMaterials()->find($value)?->name)
                                ->exists('inventory_items', 'id', modifyRuleUsing: fn ($rule) => $rule->where('type', 'raw_material'))
                                ->required(fn (UtilitiesGet $get): bool => (float) $get('required_quantity') !== 0.0 || (float) $get('reserve_quantity') !== 0.0),
                            TextInput::make('required_quantity')->readOnly(fn (UtilitiesGet $get): bool => $get('source') === 'calculation')->numeric()->minValue(0)->required()->default(0),
                            TextInput::make('reserve_quantity')->numeric()->minValue(0)->default(0),
                        ])
                        ->defaultItems(0)->live()->columnSpanFull()->reorderable(false)
                        ->mutateDehydratedStateUsing(fn (?array $state): array => array_values(array_filter($state ?? [], fn (array $row): bool => filled($row['inventory_item_id'] ?? null))))
                        ->inlineAdd('Add material', 'add_paper'),
                    Checkbox::make('replace_ambiguous')->label('Use calculated quantities for matching historical stock rows and keep their reserves')
                        ->visible(fn (?JobOrder $record): bool => collect($record?->paper)->contains(fn (array $row): bool => ! isset($row['source']))),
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
                        ->defaultItems(0)->live()->columnSpanFull()->reorderable(false)
                        ->mutateDehydratedStateUsing(fn (?array $state): array => array_values(array_filter($state ?? [], fn (array $row): bool => filled($row['label'] ?? null))))
                        ->inlineAdd('Add deliverable', 'add_deliverable'),
                ]),

                Section::make('Optional details')->icon(Heroicon::OutlinedCalendarDays)->compact()->collapsed()->columns(['md' => 3])->schema([
                    Grid::make(3)->columnSpanFull()->visible(fn (UtilitiesGet $get, ?JobOrder $record): bool => in_array($get('job_type'), JobSpecificationNormalizer::PRINT_JOB_TYPES, true) && ($get('job_type') !== 'packages' || ($record && ! ($record->calculation_snapshot['layout_verified'] ?? false))))->schema([
                        TextInput::make('services.printing_ups')->label('Printing ups'),
                        TextInput::make('services.diecutting_ups')->label('Die-cutting ups')->visible(fn (UtilitiesGet $get): bool => $get('job_type') !== 'vouchers'),
                        TextInput::make('services.numbering_ups')->label('Numbering ups')->visible(fn (UtilitiesGet $get): bool => $get('job_type') === 'vouchers'),
                        TextInput::make('services.pieces_per_sheet')->label('Pieces per sheet'),
                    ]),

                    DatePicker::make('submission_date')->label('Job received')->default(today())->required(),
                    DatePicker::make('proof_due_date')->label('Proof due')->beforeOrEqual('production_due_date')->live(),
                    Textarea::make('remarks')->rows(2)->columnSpanFull(),
                    ...($money ? [
                        Hidden::make('unit_price')->rules(['nullable', 'numeric', 'min:0', 'max:999999999']),
                        Hidden::make('due_date')->rules(['nullable', 'date']),
                    ] : []),
                    ...($canLink ? [Hidden::make('cost_estimate_id')] : []),
                ]),
            ]),
            Section::make('Production readiness')->icon(Heroicon::OutlinedClipboardDocumentList)
                ->extraAttributes(['class' => 'job-entry-sidebar'])->dense()->compact()->schema([
                    Placeholder::make('production_readiness')->hiddenLabel()
                        ->content(fn (UtilitiesGet $get, ?JobOrder $record): HtmlString => self::readiness($get, $record)),
                ]),
        ]);
    }

    private static function readiness(UtilitiesGet $get, ?JobOrder $record): HtmlString
    {
        $data = self::draftDataFromGet($get);
        if ($record && $record->job_type === $data['job_type'] && ($record->services['costing_version'] ?? null) === 'sheetfed-v2') {
            $data['services'] = app(JobDraft::class)->mergeCalculationInputs($data['services'], $record->services);
        }
        $data += [
            'partner_id' => $get('partner_id'),
            'size' => $get('size'),
            'name' => $get('name'),
            'production_due_date' => $get('production_due_date'),
            'paper' => array_values($get('paper') ?? []),
            'deliverables' => array_values($get('deliverables') ?? []),
        ];
        $estimate = $get('cost_estimate_id') && PanelAccess::canSeeMoneyValues() && Permissions::allows('job-orders', 'link_cost_estimate')
            ? app(JobProductionCosting::class)->eligibleEstimates($data['job_type'], $data['quantity'], $data['partner_id'])->find($get('cost_estimate_id')) : null;

        return new HtmlString(view('filament.resources.job-orders.production-readiness', app(JobProductionReadiness::class)->forDraft($data, $record, $estimate, $get('unit_price')))->render());
    }

    private static function invalidateGeometry(UtilitiesSet $set): void
    {
        self::revokeCartonLayoutConfirmation($set);
        $set('services.product.consumables_confirmed', false);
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

    private static function inkFields(string $side): array
    {
        $path = "services.components.0.$side";
        $custom = fn (UtilitiesGet $get): bool => $get("$path.mode") === 'custom';

        return [
            ToggleButtons::make("$path.mode")->label(ucfirst($side).' inks')
                ->options(['black' => 'Black', 'cmyk' => 'CMYK', 'spot' => 'Pantone', 'custom' => 'Custom'])
                ->default('cmyk')->columns(['default' => 2, 'sm' => 4])->fullWidth()->gridDirection(GridDirection::Row)->live()
                ->afterStateUpdated(function (UtilitiesSet $set, mixed $state) use ($path): void {
                    $set("$path.types", $state === 'spot' ? ['spot'] : ['cmyk']);
                    $set("$path.process", $state === 'black' ? ['K'] : JobSpecificationNormalizer::PROCESS_INKS);
                    $set("$path.spots", []);
                    $set('services.product.consumables_confirmed', false);
                })->columnSpanFull(),
            CheckboxList::make("$path.types")->label('Ink types')->options(['cmyk' => 'Process', 'spot' => 'Pantone'])
                ->default(['cmyk'])->columns(2)->visible($custom)->dehydratedWhenHidden()->live()->columnSpanFull(),
            CheckboxList::make("$path.process")->label('Process channels')
                ->options(['C' => 'Cyan', 'M' => 'Magenta', 'Y' => 'Yellow', 'K' => 'Black'])
                ->default(JobSpecificationNormalizer::PROCESS_INKS)->columns(['default' => 2, 'sm' => 4])
                ->visible(fn (UtilitiesGet $get): bool => $custom($get) && in_array('cmyk', (array) $get("$path.types"), true))
                ->dehydratedWhenHidden()->live()->columnSpanFull(),
            TagsInput::make("$path.spots")->label('Pantone codes')->placeholder('186 C, 123 U')
                ->extraFieldWrapperAttributes(['class' => 'spec-tags-input'])
                ->extraInputAttributes(['x-bind:placeholder' => "state?.length ? '' : '186 C, 123 U'"])
                ->splitKeys([',', ';', 'Tab'])->trim()->live(onBlur: true)->columnSpanFull()
                ->visible(fn (UtilitiesGet $get): bool => in_array('spot', (array) $get("$path.types"), true)),
        ];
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
                            ->afterStateUpdated(function (UtilitiesSet $set): void {
                                self::invalidateGeometry($set);
                                $set('services.product.dieline_id', null);
                                $set('services.product.dieline_imposition_id', null);
                                $set('services.components.0.dieline_imposition_id', null);
                            })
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
                                self::invalidateGeometry($set);
                                $set('services.product.dieline_imposition_id', null);
                                $set('services.components.0.dieline_imposition_id', null);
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
                                    $set('services.product.length_mm', $dims['l']);
                                    $set('services.product.width_mm', $dims['w']);
                                    $set('services.product.height_mm', $dims['h']);
                                } elseif (isset($dims['width'], $dims['height'])) {
                                    $set('size', "{$dims['width']} x {$dims['height']} mm");
                                }
                                self::revokeCartonLayoutConfirmation($set);
                            })
                            ->columnSpanFull(),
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

                    ->columnSpanFull(),

                Group::make([
                    ...self::inkFields('front'),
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
                        ...self::inkFields('back'),
                    ])->visible(fn (UtilitiesGet $get): bool => in_array($get('services.components.0.back_same_as_front'), [false, 0, '0', 'different'], true))
                        ->columnSpanFull(),
                ])->extraAttributes(['class' => 'spec-divider-top'])
                    ->visible(fn (UtilitiesGet $get): bool => $get('services.components.0.print_sides') === 'both')
                    ->columnSpanFull(),
            ])->extraAttributes(['class' => 'spec-panel'])
                ->columnSpanFull(),

        ])->visible(fn (UtilitiesGet $get): bool => in_array($get('job_type'), JobSpecificationNormalizer::PRINT_JOB_TYPES, true))
            ->columns(1)->columnSpanFull();
    }

    private static function revokeCartonLayoutConfirmation(UtilitiesSet $set): void
    {
        $set('services.components.0.layout_confirmed', false);
        $set('services.components.0.layout_key', null);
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

    private static function pricingLocked(?JobOrder $record): bool
    {
        return $record && (filled($record->proforma_task_id) || (string) $record->status !== 'draft');
    }
}
