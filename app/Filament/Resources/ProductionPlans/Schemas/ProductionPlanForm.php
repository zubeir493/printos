<?php

namespace App\Filament\Resources\ProductionPlans\Schemas;

use App\Filament\Support\PanelAccess;
use App\Models\JobOrder;
use App\Models\JobOrderComponent;
use App\Models\Machine;
use App\Models\ProductionPlanItem;
use App\Services\Production\ProductionTimeCalculator;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class ProductionPlanForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Repeater::make('machines')
                    ->label('Machine Assignments')
                    ->relationship()
                    ->schema([
                        Select::make('machine_id')
                            ->label('Machine')
                            ->relationship('machine', 'name', modifyQueryUsing: fn ($query) => $query->where('is_active', true)->orderBy('name'))
                            ->getOptionLabelFromRecordUsing(function (Machine $record): string {
                                $details = array_filter([
                                    $record->color_units ? $record->color_units.'C' : null,
                                    $record->max_sheet_width_mm && $record->max_sheet_height_mm
                                        ? ((int) $record->max_sheet_width_mm).'×'.((int) $record->max_sheet_height_mm).'mm'
                                        : null,
                                ]);

                                return $record->name.($details !== [] ? ' ('.implode(' · ', $details).')' : '');
                            })
                            ->searchable()
                            ->preload()
                            ->distinct()
                            ->live()
                            ->afterStateUpdated(fn (Get $get, Set $set, mixed $state) => self::recalculateMachineItems($get, $set, $state))
                            ->required()
                            ->columnSpanFull(),
                        Repeater::make('items')
                            ->label('Scheduled jobs & components')
                            ->relationship()
                            ->schema([
                                Select::make('job_order_id')
                                    ->label('Job Ticket')
                                    ->relationship(
                                        'jobOrder',
                                        'name',
                                        modifyQueryUsing: fn ($query) => $query
                                            ->whereNotIn('status', ['draft', 'completed', 'cancelled'])
                                            ->with(['partner:id,name', 'components.inventoryItem']),
                                    )
                                    ->getOptionLabelFromRecordUsing(fn (JobOrder $record): string => $record->job_order_number.' · '.$record->name.' - '.($record->partner?->name ?? 'Internal'))
                                    ->searchable()
                                    ->preload()
                                    ->live()
                                    ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                                        $job = $state ? JobOrder::query()->with('components')->find($state) : null;
                                        if ($job && $job->components->count() === 1) {
                                            $set('job_order_component_id', $job->components->first()->id);
                                        } else {
                                            $set('job_order_component_id', null);
                                        }

                                        if (blank($get('scheduled_date'))) {
                                            $weekStart = $get('data.week_start', isAbsolute: true);
                                            if ($weekStart) {
                                                $set('scheduled_date', $weekStart);
                                            }
                                        }

                                        self::recalculateRow($get, $set);
                                    })
                                    ->required()
                                    ->columnSpan(['default' => 4, 'lg' => 2]),
                                Select::make('job_order_component_id')
                                    ->label('Component')
                                    ->placeholder('Whole job / Assembly')
                                    ->options(fn (Get $get): array => self::componentOptions($get('job_order_id')))
                                    ->live()
                                    ->afterStateUpdated(fn (Get $get, Set $set) => self::recalculateRow($get, $set))
                                    ->columnSpan(['default' => 4, 'lg' => 2]),
                                Select::make('operation_type')
                                    ->label('Operation')
                                    ->options(ProductionPlanItem::OPERATION_TYPES)
                                    ->live()
                                    ->afterStateUpdated(fn (Get $get, Set $set) => self::recalculateRow($get, $set))
                                    ->columnSpan(['default' => 2, 'lg' => 1]),
                                DatePicker::make('scheduled_date')
                                    ->label('Scheduled date')
                                    ->default(fn (Get $get): mixed => $get('data.week_start', isAbsolute: true) ?? today()->toDateString())
                                    ->live()
                                    ->columnSpan(['default' => 2, 'lg' => 1]),
                                TextInput::make('planned_quantity')
                                    ->label('Qty / Sheets')
                                    ->numeric()
                                    ->minValue(0)
                                    ->default(0)
                                    ->required()
                                    ->columnSpan(1),
                                TextInput::make('planned_waste_sheets')
                                    ->label('Waste')
                                    ->numeric()
                                    ->minValue(0)
                                    ->default(0)
                                    ->columnSpan(1),
                                TextInput::make('planned_plates')
                                    ->label('Plates')
                                    ->integer()
                                    ->minValue(0)
                                    ->default(0)
                                    ->columnSpan(1),
                                TextInput::make('planned_rounds')
                                    ->label('Passes')
                                    ->integer()
                                    ->minValue(0)
                                    ->default(0)
                                    ->columnSpan(1),
                                TextInput::make('planned_setup_minutes')
                                    ->label('Setup (min)')
                                    ->integer()
                                    ->minValue(0)
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (Get $get, Set $set) => self::syncTotalMinutesAndCost($get, $set))
                                    ->columnSpan(1),
                                TextInput::make('planned_run_minutes')
                                    ->label('Run (min)')
                                    ->integer()
                                    ->minValue(0)
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (Get $get, Set $set) => self::syncTotalMinutesAndCost($get, $set))
                                    ->columnSpan(1),
                                TextInput::make('planned_minutes')
                                    ->label('Total (min)')
                                    ->integer()
                                    ->minValue(0)
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (Get $get, Set $set) => self::syncCostOnly($get, $set))
                                    ->columnSpan(1),
                                TextInput::make('planned_machine_cost')
                                    ->label('Est. Cost')
                                    ->numeric()
                                    ->default(0)
                                    ->suffix(fn (): string => Money::suffix())
                                    ->readOnly()
                                    ->visible(fn (): bool => PanelAccess::canSeeMoneyValues())
                                    ->columnSpan(1),
                                Placeholder::make('row_status')
                                    ->hiddenLabel()
                                    ->content(fn (Get $get): HtmlString => self::rowStatusHtml($get))
                                    ->columnSpanFull(),
                            ])
                            ->columns(4)
                            ->compact()
                            ->columnSpanFull()
                            ->defaultItems(1)
                            ->addable(false)
                            ->extraItemActions([
                                Action::make('add_task')
                                    ->label('Add Task')
                                    ->icon('heroicon-o-plus')
                                    ->action(function (Repeater $component): void {
                                        $state = $component->getState() ?? [];
                                        $state[(string) Str::uuid()] = self::emptyItem();
                                        $component->state($state);
                                    }),
                            ]),
                    ])
                    ->columnSpan(['default' => 7, 'xl' => 5])
                    ->defaultItems(1)
                    ->addable(false)
                    ->extraItemActions([
                        Action::make('add_machine')
                            ->label('Add Machine')
                            ->icon('heroicon-o-plus')
                            ->action(function (Repeater $component): void {
                                $state = $component->getState() ?? [];
                                $state[(string) Str::uuid()] = [
                                    'machine_id' => null,
                                    'items' => [
                                        (string) Str::uuid() => self::emptyItem(),
                                    ],
                                ];
                                $component->state($state);
                            }),
                    ]),
                Section::make([
                    DatePicker::make('week_start')
                        ->default(now()->startOfWeek())
                        ->live()
                        ->required(),
                    DatePicker::make('week_end')
                        ->default(now()->endOfWeek())
                        ->afterOrEqual('week_start')
                        ->required(),
                    Hidden::make('status')
                        ->default('draft'),
                    View::make('filament.resources.production-plans.capacity-summary')
                        ->viewData(fn (Get $get): array => self::capacityViewData($get))
                        ->columnSpanFull(),
                ])
                    ->extraAttributes(['class' => 'xl:sticky xl:top-20'])
                    ->columnSpan(['default' => 7, 'xl' => 2]),
            ])->columns(7);
    }

    /** @return array<string, mixed> */
    private static function emptyItem(): array
    {
        return [
            'job_order_id' => null,
            'job_order_component_id' => null,
            'operation_type' => null,
            'scheduled_date' => null,
            'planned_quantity' => 0,
            'planned_waste_sheets' => 0,
            'planned_plates' => 0,
            'planned_rounds' => 0,
            'planned_setup_minutes' => 0,
            'planned_run_minutes' => 0,
            'planned_minutes' => 0,
            'planned_machine_cost' => 0,
        ];
    }

    /** @return array<int, string> */
    private static function componentOptions(mixed $jobOrderId): array
    {
        if (blank($jobOrderId)) {
            return [];
        }

        return JobOrderComponent::query()
            ->where('job_order_id', $jobOrderId)
            ->orderBy('sort')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(function (JobOrderComponent $part): array {
                $details = array_filter([
                    $part->net_sheets > 0 ? number_format($part->net_sheets).' sh' : null,
                    ($part->colors_front + $part->colors_back) > 0 ? $part->colors_front.'/'.$part->colors_back.'C' : null,
                ]);

                return [$part->id => $part->name.($details !== [] ? ' · '.implode(' · ', $details) : '')];
            })
            ->all();
    }

    private static function recalculateMachineItems(Get $get, Set $set, mixed $machineId): void
    {
        if (blank($machineId)) {
            return;
        }

        $machine = Machine::query()->find($machineId);
        if (! $machine) {
            return;
        }

        $calculator = app(ProductionTimeCalculator::class);
        $items = $get('items') ?? [];
        if (! is_array($items)) {
            return;
        }

        foreach ($items as $key => $row) {
            if (! is_array($row) || blank($row['job_order_id'] ?? null)) {
                continue;
            }
            $job = JobOrder::query()->with(['components', 'costEstimate'])->find($row['job_order_id']);
            if (! $job) {
                continue;
            }
            $component = ! empty($row['job_order_component_id'])
                ? $job->components->firstWhere('id', (int) $row['job_order_component_id'])
                : null;
            $result = $calculator->calculate($machine, $job, $component, $row['operation_type'] ?? null);
            foreach ($result as $field => $value) {
                if ($field === 'duration_label') {
                    continue;
                }
                $set("items.{$key}.{$field}", $value);
            }
        }
    }

    private static function recalculateRow(Get $get, Set $set): void
    {
        $machineId = $get('../../machine_id');
        $jobOrderId = $get('job_order_id');
        if (blank($machineId) || blank($jobOrderId)) {
            return;
        }

        $machine = Machine::query()->find($machineId);
        $job = JobOrder::query()->with(['components', 'costEstimate'])->find($jobOrderId);
        if (! $machine || ! $job) {
            return;
        }

        $componentId = $get('job_order_component_id');
        $component = filled($componentId) ? $job->components->firstWhere('id', (int) $componentId) : null;
        $operationType = $get('operation_type') ?: null;

        $result = app(ProductionTimeCalculator::class)->calculate($machine, $job, $component, $operationType);
        foreach ($result as $field => $value) {
            if ($field === 'duration_label') {
                continue;
            }
            $set($field, $value);
        }
    }

    private static function syncTotalMinutesAndCost(Get $get, Set $set): void
    {
        $total = max(0, (int) $get('planned_setup_minutes')) + max(0, (int) $get('planned_run_minutes'));
        $set('planned_minutes', $total);
        self::syncCostOnly($get, $set);
    }

    private static function syncCostOnly(Get $get, Set $set): void
    {
        $machineId = $get('../../machine_id');
        $machine = $machineId ? Machine::query()->find($machineId) : null;
        if (! $machine) {
            return;
        }

        $minutes = max(0, (int) $get('planned_minutes'));
        $hourlyRate = max(0.0, (float) $machine->hourly_cost) + max(0.0, (float) $machine->electricity_cost);
        $set('planned_machine_cost', round(($minutes / 60) * $hourlyRate, 2));
    }

    private static function rowStatusHtml(Get $get): HtmlString
    {
        $minutes = max(0, (int) $get('planned_minutes'));
        $badges = [
            '<span class="inline-flex items-center rounded-md bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-800 dark:bg-gray-800 dark:text-gray-200">Duration: '.e(ProductionTimeCalculator::formatMinutes($minutes)).'</span>',
        ];

        $jobOrderId = $get('job_order_id');
        $machineId = $get('../../machine_id');
        $scheduledDate = $get('scheduled_date');

        if ($jobOrderId) {
            $job = JobOrder::query()->with('components.inventoryItem')->find($jobOrderId);
            if ($job) {
                $dueDate = $job->production_due_date ?? $job->due_date;
                if ($scheduledDate && $dueDate && Carbon::parse($scheduledDate)->startOfDay()->gt($dueDate->copy()->startOfDay())) {
                    $badges[] = '<span class="inline-flex items-center rounded-md bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900 dark:bg-amber-900/40 dark:text-amber-200">Late Risk · due '.e($dueDate->format('d M Y')).'</span>';
                }

                $componentId = $get('job_order_component_id');
                $component = filled($componentId) ? $job->components->firstWhere('id', (int) $componentId) : null;
                $machine = $machineId ? Machine::query()->find($machineId) : null;

                if ($machine && $component && ! app(ProductionTimeCalculator::class)->isMachineCompatible($machine, $component, $get('operation_type') ?: null)) {
                    $badges[] = '<span class="inline-flex items-center rounded-md bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-900 dark:bg-red-900/40 dark:text-red-200">Machine compatibility warning: check substrate / sheet size / operation</span>';
                }
            }
        }

        return new HtmlString('<div class="flex flex-wrap items-center gap-2 pt-1">'.implode('', $badges).'</div>');
    }

    /** @return array{summaries: list<array<string, mixed>>, totalMinutes: int, totalCost: float, showCost: bool} */
    private static function capacityViewData(Get $get): array
    {
        $rows = $get('machines') ?? [];
        if (! is_array($rows)) {
            return ['summaries' => [], 'totalMinutes' => 0, 'totalCost' => 0.0, 'showCost' => PanelAccess::canSeeMoneyValues()];
        }

        $machineIds = [];
        $flatItems = [];
        $totalMinutes = 0;
        $totalCost = 0.0;

        foreach ($rows as $machineRow) {
            if (! is_array($machineRow) || empty($machineRow['machine_id'])) {
                continue;
            }
            $machineId = (int) $machineRow['machine_id'];
            $machineIds[] = $machineId;

            foreach ($machineRow['items'] ?? [] as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $minutes = max(0, (int) ($item['planned_minutes'] ?? 0));
                $totalMinutes += $minutes;
                $totalCost += max(0.0, (float) ($item['planned_machine_cost'] ?? 0));
                $flatItems[] = [
                    'machine_id' => $machineId,
                    'planned_minutes' => $minutes,
                    'job_order_id' => $item['job_order_id'] ?? null,
                    'scheduled_date' => $item['scheduled_date'] ?? null,
                ];
            }
        }

        $machines = $machineIds === []
            ? collect()
            : Machine::query()->whereIn('id', array_values(array_unique($machineIds)))->orderBy('name')->get();

        return [
            'summaries' => app(ProductionTimeCalculator::class)->capacitySummary($machines, $flatItems),
            'totalMinutes' => $totalMinutes,
            'totalCost' => round($totalCost, 2),
            'showCost' => PanelAccess::canSeeMoneyValues(),
        ];
    }
}
