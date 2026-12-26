<?php

namespace App\Filament\Resources\JobOrders\Schemas;

use App\Filament\Forms\Components\MinimalRepeater;
use App\Models\Dieline;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Services\JobOrderPrintPdf;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn as EntryColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get as UtilitiesGet;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class JobOrderForm
{
    public static function configure(Schema $schema): Schema
    {
        $viewing = $schema->getOperation() === 'view';

        return $schema->components([
            Group::make()->schema([
                Section::make('Job details')->icon(Heroicon::OutlinedBriefcase)->compact()->columns(2)->schema([
                    TextInput::make('name')->label('Job name')->required()->maxLength(255)
                        ->disabled(fn (?JobOrder $record): bool => self::specLocked($record))->columnSpanFull(),
                    Select::make('production_mode')
                        ->label('Job source')
                        ->options([
                            'make_to_order' => 'Client job',
                            'make_to_stock' => 'Internal job',
                        ])
                        ->default('make_to_order')
                        ->live()
                        ->disabled(fn (?JobOrder $record): bool => self::specLocked($record))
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
                        ->disabled(fn (?JobOrder $record): bool => self::specLocked($record))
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
                        ->default('packages')
                        ->disabled(fn (?JobOrder $record): bool => self::specLocked($record))
                        ->required(),
                    ...($viewing ? self::productionDetails() : []),
                ]),
                Section::make('Specifications')->icon(Heroicon::OutlinedAdjustmentsHorizontal)->compact()->columns(2)->schema([
                    TextInput::make('quantity')->label('Run quantity')->integer()->minValue(1)->maxValue(4294967295)->required()->default(1)
                        ->disabled(fn (?JobOrder $record): bool => self::specLocked($record))
                        ->live(onBlur: true),
                    TextInput::make('size')->label('Finished size')->placeholder('e.g. 210 x 297 mm')->maxLength(255),
                    self::bookSpecifications(),
                    self::printSpecifications(),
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
                            Select::make('type')->options(['artwork' => 'Artwork', 'text_file' => 'Text file'])->default('artwork')->required(),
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
            ])->columnSpan(['default' => 1, 'xl' => 2]),
            Section::make('Schedule and proof')->icon(Heroicon::OutlinedCalendarDays)->schema([
                Grid::make(['default' => 1, 'sm' => 2, 'xl' => 1])->schema([
                    DatePicker::make('submission_date')->label('Job received')->default(now())->required(),
                    DatePicker::make('proof_due_date')->label('Proof due date')->beforeOrEqual('production_due_date'),
                    DatePicker::make('production_due_date')
                        ->label('Production due date')
                        ->default(fn () => today()->addWeek())
                        ->required(fn (?JobOrder $record): bool => ! $record || $record->uses_production_ticket),
                    Select::make('priority')->options(['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'])->default('normal')->required(),
                    Select::make('proof_status')->options(['not_required' => 'Not required', 'pending' => 'Pending', 'sent' => 'Sent', 'approved' => 'Approved'])->default('not_required')->required(),
                    TagsInput::make('finishing_summary')->label('Binding and assembly'),
                ]),
            ])->compact(),
            Section::make('Material and press specifications')->columnSpanFull()->compact()->schema([
                $viewing ? RepeatableEntry::make('press_components')
                    ->hiddenLabel()
                    ->state(fn (JobOrder $record): array => JobOrderPrintPdf::componentRows($record))
                    ->table([
                        EntryColumn::make('Part'), EntryColumn::make('Stock'), EntryColumn::make('Size'),
                        EntryColumn::make('Ups'), EntryColumn::make('Pages'), EntryColumn::make('Net + waste'),
                        EntryColumn::make('Colors F/B'), EntryColumn::make('Finishing'), EntryColumn::make('Plate / die'),
                    ])
                    ->schema([
                        TextEntry::make('name')->weight('bold'), TextEntry::make('stock'), TextEntry::make('size'),
                        TextEntry::make('ups'), TextEntry::make('pages'), TextEntry::make('sheets'),
                        TextEntry::make('colors'), TextEntry::make('finishing'), TextEntry::make('tooling'),
                    ])
                    : Repeater::make('components')->relationship()->orderColumn('sort')->itemLabel(fn (array $state): string => $state['name'] ?? 'Component')->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => [...$data, 'net_sheets' => $data['net_sheets'] ?? 1])
                        ->hiddenLabel()->defaultItems(1)->minItems(1)->required()->addActionLabel('Add component')
                        ->columns(6)->compact()->schema(self::componentFields()),
            ]),
        ])->columns(['default' => 1, 'xl' => 3]);
    }

    /** @return list<Component> */
    public static function componentFields(): array
    {
        return [
            TextInput::make('name')->default('Main')->required()->maxLength(80),
            Select::make('inventory_item_id')->label('Stock')->getSearchResultsUsing(fn (string $search): array => InventoryItem::query()->where('name', 'like', $search.'%')->limit(40)->pluck('name', 'id')->all())->getOptionLabelUsing(fn ($value): ?string => InventoryItem::find($value)?->name)->searchable()->columnSpan(2),
            TextInput::make('flat_width')->label('Width (mm)')->numeric()->minValue(0.01),
            TextInput::make('flat_height')->label('Height (mm)')->numeric()->minValue(0.01),
            TextInput::make('pages')->integer()->minValue(1)->maxValue(65535),
            TextInput::make('ups')->integer()->minValue(1)->default(1)->required(),
            TextInput::make('net_sheets')->integer()->minValue(1)->default(fn (UtilitiesGet $get): int => max(1, (int) $get('../../quantity')))->required(),
            TextInput::make('waste_sheets')->integer()->minValue(0)->default(0)->required(),
            TextInput::make('colors_front')->integer()->minValue(0)->maxValue(255)->default(0)->required(),
            TextInput::make('colors_back')->integer()->minValue(0)->maxValue(255)->default(0)->required(),
            TextInput::make('plate_reference')->maxLength(80),
            Select::make('dieline_id')->label('Die')->getSearchResultsUsing(fn (string $search): array => Dieline::query()->where('name', 'like', $search.'%')->limit(40)->pluck('name', 'id')->all())->getOptionLabelUsing(fn ($value): ?string => Dieline::find($value)?->name)->searchable()->columnSpan(2),
            TagsInput::make('finishing_steps')->columnSpan(4),
        ];
    }

    private static function productionDetails(): array
    {
        return [
            TextEntry::make('designer_name')->label('Designer')
                ->state(fn (JobOrder $record): ?string => $record->designer?->name)->placeholder('Unassigned'),
            TextEntry::make('typist_name')->label('Typist')
                ->visible(fn (JobOrder $record): bool => $record->job_type === 'books')
                ->state(fn (JobOrder $record): ?string => $record->typist?->name)->placeholder('Unassigned'),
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
            TextInput::make('services.amount_of_colors')->label('Number of colors'),
            TextInput::make('services.printing_ups')->label('Printing ups'),
            TextInput::make('services.diecutting_ups')->label('Die-cutting ups')
                ->visible(fn (UtilitiesGet $get): bool => $get('job_type') !== 'vouchers'),
            TextInput::make('services.numbering_ups')->label('Numbering ups')
                ->visible(fn (UtilitiesGet $get): bool => $get('job_type') === 'vouchers'),
            TextInput::make('services.pieces_per_sheet')->label('Pieces per sheet'),
            CheckboxList::make('services.colors_used')
                ->options(['C' => 'C', 'M' => 'M', 'Y' => 'Y', 'K' => 'K'])
                ->label('Process colors')->columns(['default' => 4])->columnSpanFull(),
            Grid::make(3)->columnSpanFull()->schema([
                TextInput::make('services.panton_no1')->label('Pantone 1'),
                TextInput::make('services.panton_no2')->label('Pantone 2'),
                TextInput::make('services.panton_no3')->label('Pantone 3'),
            ]),
            Group::make([
                Checkbox::make('services.new_design')->label('New design'),
                Checkbox::make('services.redesign')->label('Redesign'),
                Checkbox::make('services.new_dielines')->label('New dielines'),
                Checkbox::make('services.old_dielines')->label('Old dielines'),
                Checkbox::make('services.full_color')->label('Full color'),
                Checkbox::make('services.one_side_print')->label('One side print'),
                Checkbox::make('services.back_side_print')->label('Back side print'),
                Checkbox::make('services.work_and_turn')->label('Work and turn'),
            ])->columns(['sm' => 2, 'lg' => 3])->columnSpanFull(),
        ])->visible(fn (UtilitiesGet $get): bool => in_array($get('job_type'), ['packages', 'labels', 'vouchers'], true))
            ->columns(['sm' => 2, 'lg' => 4])->columnSpanFull();
    }

    private static function specLocked(?JobOrder $record): bool
    {
        return $record && (filled($record->sales_order_item_id) || filled($record->proforma_task_id) || (string) $record->status !== 'draft');
    }
}
