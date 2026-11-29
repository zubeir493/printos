<?php

namespace App\Filament\Resources\PayrollRuns\Pages;

use App\Filament\Resources\PayrollRuns\PayrollRunResource;
use App\Models\Bank;
use App\Models\Employee;
use App\Models\PayrollLineItem;
use App\Models\PayrollOvertimeEntry;
use App\Models\PayrollRunEmployee;
use App\Services\Hr\CalculatePayrollRun;
use App\Services\Hr\ExportPayrollBankAdvice;
use App\Services\Hr\ExportPayrollDocuments;
use App\Services\Hr\ExportPayrollRegisterCsv;
use App\Services\Hr\ManagePayrollPaymentBatch;
use App\Services\Hr\PostPayrollRun;
use App\Services\Hr\PrepareMonthlyPayrollRun;
use App\Services\Hr\RecalculatePayrollRegisterRow;
use App\Services\Hr\ReviewOvertime;
use App\Support\FiscalCalendar;
use App\Support\Money;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\WithPagination;
use Malzariey\FilamentDaterangepickerFilter\Fields\DateRangePicker;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EditPayrollRun extends EditRecord
{
    use WithPagination;

    protected static string $resource = PayrollRunResource::class;

    protected string $view = 'filament.resources.payroll-runs.pages.edit-payroll-run';

    private ?string $displayCurrency = null;

    public ?string $employeeSearch = null;

    public ?int $detailsEmployeeId = null;

    public bool $reviewingOvertime = false;

    /**
     * @var array<string, mixed>
     */
    public array $detailForm = [];

    public string $newEarningType = 'bonus';

    public string $newDeductionType = 'advance';

    public ?string $editingPayrollDetailLine = null;

    public function getTitle(): string|Htmlable
    {
        $status = e((string) $this->record->status);
        $title = e((string) $this->record->name);
        $badgeClasses = match ($this->record->status) {
            'approved' => 'border-warning-200 bg-warning-50 text-warning-700 dark:border-warning-800 dark:bg-warning-950 dark:text-warning-300',
            'paid' => 'border-success-200 bg-success-50 text-success-700 dark:border-success-800 dark:bg-success-950 dark:text-success-300',
            default => 'border-gray-200 bg-gray-50 text-gray-600 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300',
        };

        return new HtmlString(<<<HTML
            <span class="inline-flex flex-wrap items-center gap-2">
                <span>{$title}</span>
                <span class="rounded-md border px-2 py-0.5 text-xs font-medium uppercase {$badgeClasses}">{$status}</span>
            </span>
        HTML);
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->periodLabel();
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('setupPayroll')
                ->visible(fn (): bool => $this->record->status === 'draft')
                ->label('Settings')
                ->icon('heroicon-m-cog')
                ->color('gray')
                ->slideOver()
                ->modalWidth('md')
                ->fillForm(fn (): array => [
                    'period_type' => $this->record->period_type,
                    'payroll_month' => $this->record->payroll_month?->toDateString(),
                    'pay_date' => $this->record->pay_date?->toDateString(),
                    'period_start' => $this->record->period_start?->toDateString(),
                    'period_end' => $this->record->period_end?->toDateString(),
                    'period_range' => $this->record->period_start && $this->record->period_end
                        ? $this->record->period_start->toDateString().' - '.$this->record->period_end->toDateString()
                        : null,
                ])
                ->schema([
                    Select::make('period_type')
                        ->label('Frequency')
                        ->options([
                            'monthly' => 'Monthly',
                            'custom' => 'Custom date range',
                        ])
                        ->required()
                        ->live(),
                    Select::make('payroll_month')
                        ->label('Payroll month')
                        ->options(fn (): array => FiscalCalendar::payrollMonthOptions())
                        ->searchable()
                        ->required(fn (Get $get): bool => $get('period_type') === 'monthly')
                        ->visible(fn (Get $get): bool => $get('period_type') === 'monthly'),
                    Hidden::make('period_start'),
                    Hidden::make('period_end'),
                    DateRangePicker::make('period_range')
                        ->label('Period')
                        ->required()
                        ->format('Y-m-d')
                        ->disableRanges()
                        ->alwaysShowCalendar()
                        ->autoApply()
                        ->startDate(fn (Get $get) => $get('period_start') ? CarbonImmutable::parse($get('period_start')) : now()->startOfMonth())
                        ->endDate(fn (Get $get) => $get('period_end') ? CarbonImmutable::parse($get('period_end')) : now()->endOfMonth())
                        ->visible(fn (Get $get): bool => $get('period_type') === 'custom'),
                    DatePicker::make('pay_date'),
                ])
                ->action(function (array $data): void {
                    if (($data['period_type'] ?? null) === 'custom') {
                        $periodRange = PayrollRunResource::parsePeriodRange($data['period_range'] ?? null);
                        $data['period_start'] = $periodRange['start'] ?? $data['period_start'] ?? null;
                        $data['period_end'] = $periodRange['end'] ?? $data['period_end'] ?? null;
                    }

                    unset($data['period_range']);

                    DB::transaction(function () use ($data): void {
                        $this->record = $this->record->newQuery()->lockForUpdate()->findOrFail($this->record->id);
                        abort_unless($this->record->status === 'draft', 422, 'Approved payroll settings are locked.');
                        $this->record->update($data);
                        app(PrepareMonthlyPayrollRun::class)->handle($this->record);
                    });
                    $this->record->refresh();

                    Notification::make()
                        ->title('Payroll settings applied')
                        ->success()
                        ->send();
                }),
            Action::make('reviewAttendance')->label('Confirm attendance review')->visible(fn (): bool => $this->record->status === 'draft')->schema([Textarea::make('note')->required()])->action(function (array $data): void {
                Gate::authorize('update', $this->record);
                $this->record->update(['attendance_reviewed_at' => now(), 'attendance_reviewed_by' => auth()->id(), 'attendance_review_note' => $data['note']]);
            }),
            Action::make('approve')
                ->label('Approve')
                ->color('gray')
                ->visible(fn (): bool => $this->record->status === 'draft')
                ->modalDescription(fn (): string => $this->approveModalDescription())
                ->requiresConfirmation()
                ->action(function (): void {
                    $this->ensureCalculatedPayrollExists();

                    app(PostPayrollRun::class)->handle($this->record);
                    $this->record->refresh();

                    Notification::make()->title('Payroll approved and journal posted')->success()->send();
                }),
            Action::make('generatePayments')
                ->label('Prepare payment batch')
                ->color('gray')
                ->visible(fn (): bool => $this->record->status === 'approved')
                ->schema([
                    Select::make('bank_id')
                        ->label('Pay From Bank')
                        ->options(fn (): array => $this->bankOptions())->getSearchResultsUsing(fn (string $search): array => $this->bankOptions($search))->getOptionLabelUsing(fn ($value): ?string => Bank::find($value)?->name)
                        ->searchable()
                        ->preload()
                        ->live()
                        ->required(),
                    Callout::make('Insufficient bank balance')
                        ->description(fn (Get $get): string => $this->insufficientBankBalanceMessage((int) $get('bank_id')))
                        ->danger()
                        ->visible(fn (Get $get): bool => $this->selectedBankCannotCoverPayroll((int) $get('bank_id'))),
                ])
                ->requiresConfirmation()
                ->action(function (array $data): void {
                    app(ManagePayrollPaymentBatch::class)->prepare($this->record, Bank::findOrFail((int) $data['bank_id']));
                    $this->record->refresh();
                    Notification::make()->title('Payment batch prepared; no funds recorded as paid')->success()->send();
                }),
            ActionGroup::make([
                ...PayrollRunResource::batchActions($this->record),
                Action::make('reviewOvertime')
                    ->label('Review overtime')
                    ->icon('heroicon-m-clock')
                    ->color('gray')
                    ->visible(fn (): bool => $this->overtimeReviewEntries()->isNotEmpty())
                    ->action(fn (): bool => $this->reviewingOvertime = true),
                Action::make('addEmployee')
                    ->label('Add employee')
                    ->color('gray')
                    ->modalSubmitActionLabel('Add employee')
                    ->modalWidth('md')
                    ->visible(fn (): bool => $this->record->status === 'draft')
                    ->schema([
                        Select::make('employee_ids')
                            ->label('Employees')
                            ->getSearchResultsUsing(fn (string $search): array => $this->addableEmployeeOptions($search))->getOptionLabelsUsing(fn (array $values): array => Employee::query()->whereKey($values)->get()->mapWithKeys(fn (Employee $employee): array => [$employee->id => $employee->full_name])->all())
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->required(),
                    ])
                    ->action(function (array $data): void {
                        $this->addPayrollEmployees($data['employee_ids'] ?? []);
                    }),
                Action::make('downloadBankAdvice')
                    ->label('Bank advice')
                    ->color('gray')
                    ->visible(fn (): bool => $this->record->employees()->where('net_pay', '>', 0)->exists())
                    ->schema([
                        Select::make('bank_id')
                            ->label('Bank format')
                            ->options(fn (): array => $this->bankOptions())->getSearchResultsUsing(fn (string $search): array => $this->bankOptions($search))->getOptionLabelUsing(fn ($value): ?string => Bank::find($value)?->name)
                            ->searchable()
                            ->preload()
                            ->required(),
                    ])
                    ->action(fn (array $data) => app(ExportPayrollBankAdvice::class)->download(
                        $this->record,
                        Bank::query()->findOrFail((int) $data['bank_id']),
                    )),
                Action::make('exportRegister')
                    ->label('Export CSV')
                    ->color('gray')
                    ->visible(fn (): bool => $this->record->employees()->exists())
                    ->action(fn () => app(ExportPayrollRegisterCsv::class)->download($this->record)),
            ]),
        ];
    }

    protected function afterSave(): void
    {
        if ($this->record->status !== 'draft') {
            return;
        }

        app(PrepareMonthlyPayrollRun::class)->handle($this->record);
        $this->record->refresh();
        $this->fillForm();

        Notification::make()
            ->title('Payroll refreshed')
            ->success()
            ->send();
    }

    private function ensureCalculatedPayrollExists(): void
    {
        if (! $this->record->employees()->exists() || (float) $this->record->employees()->sum('gross_earning') <= 0) {
            throw new RuntimeException('Calculate payroll and review employee salary rows before approval.');
        }
    }

    /**
     * @return array<int, string>
     */
    public function updatedEmployeeSearch(): void
    {
        $this->resetPage('payrollPage');
    }

    private function bankOptions(?string $search = null): array
    {
        return Bank::query()
            ->where('status', 'active')->when($search, fn ($query) => $query->where('name', 'like', '%'.$search.'%'))
            ->orderBy('bank_name')
            ->orderBy('name')
            ->limit(50)->get()
            ->mapWithKeys(fn (Bank $bank): array => [
                $bank->id => $bank->name.' (available: '.Money::abbreviate($bank->current_balance, 2).')',
            ])
            ->all();
    }

    private function selectedBankCannotCoverPayroll(int $bankId): bool
    {
        if (! $bankId) {
            return false;
        }

        $bankBalance = (float) Bank::query()->whereKey($bankId)->value('current_balance');

        return $bankBalance < $this->remainingPayrollPaymentTotal();
    }

    private function insufficientBankBalanceMessage(int $bankId): string
    {
        $bankBalance = (float) Bank::query()->whereKey($bankId)->value('current_balance');
        $required = $this->remainingPayrollPaymentTotal();

        return 'Available balance is '.Money::abbreviate($bankBalance, 2).', but this payroll needs '.Money::abbreviate($required, 2).'. Select another bank or fund this account first.';
    }

    private function remainingPayrollPaymentTotal(): float
    {
        return (float) $this->record
            ->employees()
            ->whereNull('payment_id')
            ->sum('net_pay');
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $totals = $this->record->employees()->selectRaw("COUNT(*) AS employee_count, COALESCE(SUM(gross_earning + employer_pension_contribution), 0) AS payroll_cost, COALESCE(SUM(employer_pension_contribution), 0) AS employer_pension, COALESCE(SUM(net_pay), 0) AS net_pay, COALESCE(SUM(income_tax), 0) AS taxes, COALESCE(SUM(total_deduction), 0) AS deductions, COALESCE(SUM(bonus), 0) AS bonuses, COALESCE(SUM(transport_allowance), 0) AS benefits, COALESCE(MAX(CAST(JSON_EXTRACT(calculation_snapshot, '$.base_days') AS DECIMAL(10,2))), 0) AS base_days")->first()->getAttributes();

        return [...$totals, 'employee_count' => (int) $totals['employee_count'], 'base_days' => (int) $totals['base_days'], 'period' => $this->periodLabel(), 'pay_day' => $this->payDateLabel()];
    }

    /**
     * @return array<int, int>
     */
    private function selectedEmployeeIds(): array
    {
        return collect($this->record->selected_employee_ids ?? [])
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function payrollRows(): LengthAwarePaginator
    {
        return $this->record
            ->employees()
            ->with('employee')
            ->when($this->employeeSearch, function ($query): void {
                $search = '%'.str($this->employeeSearch)->lower()->value().'%';

                $query->whereHas('employee', function ($query) use ($search): void {
                    $query
                        ->whereRaw('LOWER(first_name) LIKE ?', [$search])
                        ->orWhereRaw('LOWER(last_name) LIKE ?', [$search])
                        ->orWhereRaw('LOWER(employee_id) LIKE ?', [$search]);
                });
            })
            ->orderByDesc('net_pay')
            ->paginate(25, pageName: 'payrollPage');
    }

    public function payrollDetail(): ?PayrollRunEmployee
    {
        if (! $this->detailsEmployeeId) {
            return null;
        }

        return PayrollRunEmployee::query()
            ->with(['employee', 'lineItems'])
            ->whereBelongsTo($this->record)
            ->find($this->detailsEmployeeId);
    }

    public function showPayrollDetails(int $payrollRunEmployeeId): void
    {
        $this->detailsEmployeeId = $payrollRunEmployeeId;
        $this->fillPayrollDetailForm();
    }

    public function downloadPayslip(int $rowId): StreamedResponse
    {
        abort_unless(Permissions::allows('payroll-runs', 'payslip'), 403);

        return app(ExportPayrollDocuments::class)->payslip($this->record->employees()->findOrFail($rowId));
    }

    public function closePayrollDetails(): void
    {
        $this->detailsEmployeeId = null;
        $this->detailForm = [];
        $this->editingPayrollDetailLine = null;
        $this->resetNewLineItemInputs();
    }

    public function closeOvertimeReview(): void
    {
        $this->reviewingOvertime = false;
    }

    public function approveOvertimeEntry(int $entryId): void
    {
        abort_unless(Permissions::allows('payroll-runs', 'approveOvertimeEntry'), 403);

        $this->setOvertimeEntryStatus($entryId, PayrollOvertimeEntry::STATUS_APPROVED);
    }

    public function rejectOvertimeEntry(int $entryId): void
    {
        abort_unless(Permissions::allows('payroll-runs', 'rejectOvertimeEntry'), 403);

        $this->setOvertimeEntryStatus($entryId, PayrollOvertimeEntry::STATUS_REJECTED);
    }

    public function addPayrollDetailLineItem(string $type, ?string $selectedCode = null): void
    {
        abort_unless(Permissions::allows('payroll-runs', 'editPayrollDetails'), 403);

        $isEarning = $type === 'earning';
        $code = $selectedCode ?: ($isEarning ? $this->newEarningType : $this->newDeductionType);

        if (! array_key_exists($code, $isEarning ? $this->allEarningTypeOptions() : $this->allDeductionTypeOptions())) {
            return;
        }

        if ($this->isBuiltInAdjustment($code)) {
            $this->detailForm[$code] = '0';
            $this->editingPayrollDetailLine = $type.':'.$code;
        } else {
            $key = $isEarning ? 'manual_earnings' : 'manual_deductions';
            $this->detailForm[$key] ??= [];
            $this->detailForm[$key][] = [
                'code' => $code,
                'description' => $this->lineItemLabel($code),
                'amount' => 0.0,
            ];
            $this->editingPayrollDetailLine = $type.':'.$code.':'.array_key_last($this->detailForm[$key]);
        }

        $this->resetNewLineItemInputs();
    }

    public function editPayrollDetailLine(string $type, string $code, ?int $index = null): void
    {
        abort_unless(Permissions::allows('payroll-runs', 'editPayrollDetails'), 403);

        $this->editingPayrollDetailLine = $type.':'.$code.($index === null ? '' : ':'.$index);
    }

    public function removePayrollDetailLineItem(string $type, string $code, ?int $index = null): void
    {
        abort_unless(Permissions::allows('payroll-runs', 'editPayrollDetails'), 403);

        if ($this->isBuiltInAdjustment($code)) {
            $this->detailForm[$code] = '0';
        } else {
            $key = $type === 'earning' ? 'manual_earnings' : 'manual_deductions';
            $items = $this->detailForm[$key] ?? [];

            if ($index !== null) {
                unset($items[$index]);
            }

            $this->detailForm[$key] = array_values($items);
        }

        $this->editingPayrollDetailLine = null;
        $this->savePayrollDetails(false);
    }

    public function updatePayrollDetailLine(): void
    {
        abort_unless(Permissions::allows('payroll-runs', 'editPayrollDetails'), 403);

        $this->editingPayrollDetailLine = null;
        $this->savePayrollDetails(false);
    }

    public function removePayrollEmployee(int $payrollRunEmployeeId): void
    {
        abort_unless(Permissions::allows('payroll-runs', 'removePayrollEmployee'), 403);

        DB::transaction(function () use ($payrollRunEmployeeId): void {
            $this->record = $this->record->newQuery()->lockForUpdate()->findOrFail($this->record->id);
            Gate::authorize('update', $this->record);
            $detail = PayrollRunEmployee::query()
                ->whereBelongsTo($this->record)
                ->find($payrollRunEmployeeId);

            if (! $detail || $this->record->status !== 'draft') {
                return;
            }

            $employeeIds = collect($this->rosterEmployeeIds())
                ->reject(fn (int $employeeId): bool => $employeeId === (int) $detail->employee_id)
                ->values()
                ->all();

            if ($employeeIds !== []) {
                $this->record->forceFill([
                    'selected_employee_ids' => $employeeIds,
                    'excluded_employee_ids' => [],
                ])->save();
                app(CalculatePayrollRun::class)->handle($this->record->refresh(), $employeeIds);
                $this->record->forceFill(['prepared_at' => now()])->save();
            } else {
                $this->record->forceFill([
                    'selected_employee_ids' => [],
                    'excluded_employee_ids' => [],
                ])->save();
                $detail->delete();
            }

            $this->record->refresh();

            if ($this->detailsEmployeeId === $payrollRunEmployeeId) {
                $this->closePayrollDetails();
            }

        }, 3);
    }

    /**
     * @return array<int, int>
     */
    private function rosterEmployeeIds(): array
    {
        $selectedEmployeeIds = $this->selectedEmployeeIds();

        if ($selectedEmployeeIds !== []) {
            return $selectedEmployeeIds;
        }

        return $this->record
            ->employees()
            ->pluck('employee_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int|string>  $employeeIds
     */
    public function addPayrollEmployees(array $employeeIds): void
    {
        abort_unless(Permissions::allows('payroll-runs', 'addEmployee'), 403);

        DB::transaction(function () use ($employeeIds): void {
            $this->record = $this->record->newQuery()->lockForUpdate()->findOrFail($this->record->id);
            Gate::authorize('update', $this->record);
            if ($this->record->status !== 'draft') {
                return;
            }

            $employeeIds = collect($this->rosterEmployeeIds())
                ->merge($employeeIds)
                ->map(fn ($id): int => (int) $id)
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($employeeIds === []) {
                return;
            }

            $this->record->forceFill([
                'selected_employee_ids' => $employeeIds,
                'excluded_employee_ids' => [],
            ])->save();

            app(CalculatePayrollRun::class)->handle($this->record->refresh(), $employeeIds);
            $this->record->forceFill(['prepared_at' => now()])->save();
            $this->record->refresh();

        }, 3);
    }

    public function savePayrollDetails(bool $notify = true): void
    {
        abort_unless(Permissions::allows('payroll-runs', 'editPayrollDetails'), 403);

        DB::transaction(function () use ($notify): void {
            $this->record = $this->record->newQuery()->lockForUpdate()->findOrFail($this->record->id);
            Gate::authorize('update', $this->record);
            $detail = $this->payrollDetail();

            if (! $detail || $this->record->status !== 'draft') {
                return;
            }

            $this->validate([
                'detailForm.bonus' => ['nullable', 'numeric', 'min:0'],
                'detailForm.manual_earnings.*.code' => ['required', Rule::in(['commission', 'reimbursement'])],
                'detailForm.manual_deductions.*.code' => ['required', Rule::in(array_keys($this->allDeductionTypeOptions()))],
                'detailForm.manual_earnings.*.amount' => ['required', 'numeric', 'min:0'],
                'detailForm.manual_deductions.*.amount' => ['required', 'numeric', 'min:0'],
            ]);
            $snapshot = is_array($detail->calculation_snapshot) ? $detail->calculation_snapshot : [];
            unset($snapshot['overrides']);
            $snapshot['manual_earnings'] = $this->normalizedManualItems($this->detailForm['manual_earnings'] ?? []);
            $snapshot['manual_deductions'] = $this->normalizedManualItems($this->detailForm['manual_deductions'] ?? []);

            $detail->forceFill([
                'bonus' => max(0, (float) ($this->detailForm['bonus'] ?? 0)),
                'calculation_snapshot' => $snapshot,
            ]);

            app(RecalculatePayrollRegisterRow::class)->forModel($detail, $this->record);
            $detail->save();
            $this->syncPayrollDetailLineItems($detail->refresh());
            $this->record->refresh();
            $this->fillPayrollDetailForm();

            if ($notify) {
                Notification::make()->title('Payroll detail updated')->success()->send();
            }

        }, 3);
    }

    public function money(float|int|string|null $amount, int $precision = 2): string
    {
        return Money::format((float) $amount, $precision, $this->displayCurrency ??= Money::currencyCode());
    }

    /**
     * @return Collection<int, PayrollOvertimeEntry>
     */
    public function overtimeReviewEntries(): Collection
    {
        return PayrollOvertimeEntry::query()
            ->whereIn('employee_id', $this->record->employees()->pluck('employee_id'))
            ->whereNotNull('pay_policy_id')
            ->whereDate('date', '>=', $this->record->period_start)
            ->whereDate('date', '<=', $this->record->period_end)
            ->with(['employee', 'payPolicy'])
            ->orderByRaw("CASE status WHEN 'pending' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END")
            ->orderBy('date')
            ->orderBy('id')
            ->get();
    }

    public function pendingOvertimeApprovalCount(): int
    {
        return $this->overtimeReviewEntries()->where('status', PayrollOvertimeEntry::STATUS_PENDING)->count();
    }

    public function approveModalDescription(): string
    {
        return $this->pendingOvertimeApprovalCount() > 0
            ? 'Review all '.$this->pendingOvertimeApprovalCount().' pending overtime candidates, then recalculate payroll before approval.'
            : 'Approve this payroll and post its journal entry.';
    }

    /** @return list<string> */
    #[Computed]
    public function attendanceIssues(): array
    {
        return $this->record->employees()->with('employee')->get()->flatMap(fn ($row) => collect($row->calculation_snapshot['attendance_issues'] ?? [])->map(fn (string $issue): string => ($row->employee?->full_name ?? 'Employee').': '.$issue))->take(20)->values()->all();
    }

    public function overtimeStatusColor(string $status): string
    {
        return match ($status) {
            PayrollOvertimeEntry::STATUS_APPROVED => 'success',
            PayrollOvertimeEntry::STATUS_REJECTED => 'danger',
            default => 'warning',
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function earningBreakdown(PayrollRunEmployee $detail): array
    {
        $form = $this->detailsEmployeeId === $detail->id ? $this->detailForm : [];
        $manualItems = $form['manual_earnings'] ?? $detail->calculation_snapshot['manual_earnings'] ?? [];

        $manual = collect($manualItems)
            ->map(fn (array $item, int $index): array => [
                'label' => $item['description'] ?? $this->lineItemLabel($item['code'] ?? 'other_earning'),
                'amount' => (float) ($item['amount'] ?? 0),
                'code' => $item['code'] ?? 'other_earning',
                'removable' => true,
                'editable' => true,
                'index' => $index,
            ]);

        $fixed = collect([
            ['label' => 'Basic', 'amount' => (float) ($form['basic_salary'] ?? $detail->basic_salary), 'code' => 'basic_salary', 'removable' => false, 'editable' => false],
        ]);

        $adjustments = collect([
            ['label' => 'Bonus', 'amount' => (float) ($form['bonus'] ?? $detail->bonus), 'code' => 'bonus', 'removable' => true, 'editable' => true, 'field' => 'bonus'],
            ['label' => 'Allowance', 'amount' => (float) $detail->transport_allowance, 'code' => 'transport_allowance', 'removable' => false, 'editable' => false],
            ['label' => 'Approved overtime', 'amount' => (float) $detail->overtime_amount, 'code' => 'overtime_amount', 'removable' => false, 'editable' => false],
        ]);

        return $fixed
            ->merge($adjustments)
            ->merge($manual)
            ->filter(fn (array $item): bool => (float) $item['amount'] !== 0.0 || ! $item['removable'] || $this->isEditingLine('earning', $item))
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function deductionBreakdown(PayrollRunEmployee $detail): array
    {
        $form = $this->detailsEmployeeId === $detail->id ? $this->detailForm : [];
        $manualItems = $form['manual_deductions'] ?? $detail->calculation_snapshot['manual_deductions'] ?? [];

        $manual = collect($manualItems)
            ->map(fn (array $item, int $index): array => [
                'label' => $item['description'] ?? $this->lineItemLabel($item['code'] ?? 'other_deduction'),
                'amount' => (float) ($item['amount'] ?? 0),
                'code' => $item['code'] ?? 'other_deduction',
                'removable' => true,
                'editable' => true,
                'index' => $index,
            ]);

        $fixed = collect([
            ['label' => 'Income tax', 'amount' => (float) $detail->income_tax, 'code' => 'income_tax', 'removable' => false, 'editable' => false],
            ['label' => 'Pension', 'amount' => (float) $detail->pension_contribution, 'code' => 'pension', 'removable' => false, 'editable' => false],
            ['label' => 'Workers union', 'amount' => (float) $detail->workers_union, 'code' => 'workers_union', 'removable' => false, 'editable' => false],
        ]);

        $adjustments = collect([
            ['label' => 'Scheduled loan repayment', 'amount' => (float) $detail->loan, 'code' => 'loan', 'removable' => false, 'editable' => false],
        ]);

        return $fixed
            ->merge($adjustments)
            ->merge($manual)
            ->filter(fn (array $item): bool => (float) $item['amount'] !== 0.0 || ! $item['removable'] || $this->isEditingLine('deduction', $item))
            ->values()
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function earningTypeOptions(): array
    {
        return $this->availableLineItemOptions($this->allEarningTypeOptions(), 'earning');
    }

    /**
     * @return array<string, string>
     */
    public function deductionTypeOptions(): array
    {
        return $this->availableLineItemOptions($this->allDeductionTypeOptions(), 'deduction');
    }

    public function periodLabel(): string
    {
        return FiscalCalendar::payrollPeriodLabel($this->record->period_type, $this->record->payroll_month, $this->record->period_start, $this->record->period_end);
    }

    public function payDateLabel(): string
    {
        if (! $this->record->pay_date) {
            return '-';
        }

        if ($this->record->period_type === 'monthly') {
            return FiscalCalendar::payrollMonthLabel($this->record->pay_date) ?? $this->record->pay_date->format('M j, Y');
        }

        return $this->record->pay_date->format('M j, Y');
    }

    /**
     * @return array<int, string>
     */
    public function addableEmployeeOptions(?string $search = null): array
    {
        if ($search !== null && blank(trim($search))) {
            return [];
        }

        $currentEmployeeIds = $this->rosterEmployeeIds();

        return Employee::query()
            ->whereNotIn('id', $currentEmployeeIds)
            ->whereRaw('LOWER(status) = ?', ['active'])
            ->when($search, function ($query, string $search): void {
                $search = '%'.str($search)->lower()->value().'%';

                $query->where(function ($query) use ($search): void {
                    $query
                        ->whereRaw('LOWER(first_name) LIKE ?', [$search])
                        ->orWhereRaw('LOWER(last_name) LIKE ?', [$search])
                        ->orWhereRaw('LOWER(employee_id) LIKE ?', [$search]);
                });
            })
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit(8)
            ->get()
            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => $employee->full_name])
            ->all();
    }

    private function fillPayrollDetailForm(): void
    {
        $detail = $this->payrollDetail();

        if (! $detail) {
            return;
        }

        $snapshot = is_array($detail->calculation_snapshot) ? $detail->calculation_snapshot : [];

        $this->detailForm = [
            'basic_salary' => (string) $detail->basic_salary,
            'bonus' => (string) $detail->bonus,
            'transport_allowance' => (string) $detail->transport_allowance,
            'overtime_amount' => (string) $detail->overtime_amount,
            'penalty_hours' => (string) $detail->penalty_hours,
            'loan' => (string) $detail->loan,
            'manual_earnings' => $this->normalizedManualItems($snapshot['manual_earnings'] ?? []),
            'manual_deductions' => $this->normalizedManualItems($snapshot['manual_deductions'] ?? []),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array{code: string, description: string, amount: float}>
     */
    private function normalizedManualItems(array $items): array
    {
        return collect($items)
            ->map(fn (array $item): array => [
                'code' => (string) ($item['code'] ?? 'other'),
                'description' => (string) ($item['description'] ?? $this->lineItemLabel($item['code'] ?? 'other')),
                'amount' => round(max(0, (float) ($item['amount'] ?? 0)), 2),
            ])
            ->filter(fn (array $item): bool => $item['amount'] > 0)
            ->values()
            ->all();
    }

    private function resetNewLineItemInputs(): void
    {
        $this->newEarningType = (string) array_key_first($this->earningTypeOptions());
        $this->newDeductionType = (string) array_key_first($this->deductionTypeOptions());
    }

    private function lineItemLabel(string $code): string
    {
        return $this->allEarningTypeOptions()[$code]
            ?? $this->allDeductionTypeOptions()[$code]
            ?? str((string) $code)->replace('_', ' ')->title()->value();
    }

    /**
     * @return array<string, string>
     */
    private function allEarningTypeOptions(): array
    {
        return [
            'bonus' => 'Bonus',
            'commission' => 'Commission',
            'reimbursement' => 'Reimbursement',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function allDeductionTypeOptions(): array
    {
        return [
            'advance' => 'Salary advance',
            'damage' => 'Damage deduction',
            'fine' => 'Fine',
            'other_deduction' => 'Other deduction',
        ];
    }

    /**
     * @param  array<string, string>  $options
     * @return array<string, string>
     */
    private function availableLineItemOptions(array $options, string $type): array
    {
        $detail = $this->payrollDetail();

        if (! $detail) {
            return $options;
        }

        $existing = collect($type === 'earning' ? $this->earningBreakdown($detail) : $this->deductionBreakdown($detail))
            ->pluck('code')
            ->all();

        return collect($options)
            ->reject(fn (string $label, string $code): bool => in_array($code, $existing, true))
            ->all();
    }

    /**
     * @param  array<string, mixed>  $item
     */
    public function isEditingLine(string $type, array $item): bool
    {
        return $this->editingPayrollDetailLine === $type.':'.$item['code']
            || (isset($item['index']) && $this->editingPayrollDetailLine === $type.':'.$item['code'].':'.$item['index']);
    }

    private function isBuiltInAdjustment(string $code): bool
    {
        return $code === 'bonus';
    }

    private function syncPayrollDetailLineItems(PayrollRunEmployee $detail): void
    {
        $detail->lineItems()->delete();

        foreach ($this->earningBreakdown($detail) as $item) {
            if ((float) $item['amount'] === 0.0) {
                continue;
            }

            $this->createPayrollLineItem($detail, 'earning', $item);
        }

        foreach ($this->deductionBreakdown($detail) as $item) {
            if ((float) $item['amount'] === 0.0) {
                continue;
            }

            $this->createPayrollLineItem($detail, 'deduction', $item);
        }
        if ((float) $detail->employer_pension_contribution > 0) {
            $this->createPayrollLineItem($detail, 'employer_cost', ['code' => 'employer_pension', 'label' => 'Employer pension contribution', 'amount' => $detail->employer_pension_contribution]);
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function createPayrollLineItem(PayrollRunEmployee $detail, string $type, array $item): void
    {
        PayrollLineItem::query()->create([
            'payroll_run_employee_id' => $detail->id,
            'type' => $type,
            'code' => $item['code'],
            'description' => $item['label'],
            'amount' => $item['amount'],
        ]);
    }

    private function setOvertimeEntryStatus(int $entryId, string $status): void
    {
        DB::transaction(function () use ($entryId, $status): void {
            $this->record = $this->record->newQuery()->lockForUpdate()->findOrFail($this->record->id);
            Gate::authorize('update', $this->record);
            if ($this->record->status !== 'draft') {
                return;
            }

            $entry = PayrollOvertimeEntry::query()
                ->whereIn('employee_id', $this->record->employees()->pluck('employee_id'))
                ->whereDate('date', '>=', $this->record->period_start)
                ->whereDate('date', '<=', $this->record->period_end)
                ->find($entryId);

            if (! $entry) {
                return;
            }

            app(ReviewOvertime::class)->handle($entry, $status === 'approved', 'Reviewed in payroll #'.$this->record->id);

            $detail = PayrollRunEmployee::query()
                ->whereBelongsTo($this->record)
                ->where('employee_id', $entry->employee_id)
                ->first();

            if ($detail) {
                app(CalculatePayrollRun::class)->handle($this->record, $this->rosterEmployeeIds());
                $this->fillPayrollDetailForm();
            }

            $this->record->refresh();

        }, 3);
    }
}
