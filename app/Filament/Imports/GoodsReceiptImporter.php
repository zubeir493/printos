<?php

namespace App\Filament\Imports;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\InventoryItem;
use App\Models\Partner;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PostDirectGoodsReceipt;
use App\Support\Permissions;
use App\Support\WarehouseAccess;
use App\UserRole;
use Carbon\CarbonImmutable;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Throwable;

class GoodsReceiptImporter extends Importer
{
    protected static ?string $model = GoodsReceiptItem::class;

    /** @var array<string, array<string, int>> */
    private static array $stagedByImport = [];

    /** @var array<string, array<int, string>> */
    private static array $postedByImport = [];

    /** @var array<string, string> */
    private static array $finalFailureByImport = [];

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('source')
                ->label('Source')
                ->guess(['source', 'receipt_source', 'receipt source'])
                ->example('opening_stock')
                ->fillRecordUsing(fn (): null => null)
                ->rules(['nullable', 'string', 'max:60']),
            ImportColumn::make('source_reference')
                ->label('Reference')
                ->guess(['source_reference', 'reference', 'stock_count_reference', 'delivery_note'])
                ->example('OPENING-2026-12-15')
                ->fillRecordUsing(fn (): null => null)
                ->rules(['nullable', 'string', 'max:120']),
            ImportColumn::make('supplier')
                ->label('Supplier')
                ->guess(['supplier', 'supplier_name', 'vendor'])
                ->fillRecordUsing(fn (): null => null)
                ->rules(['nullable', 'string', 'max:255']),
            ImportColumn::make('warehouse')
                ->label('Warehouse')
                ->guess(['warehouse', 'warehouse_code', 'warehouse_name'])
                ->example('MAIN')
                ->fillRecordUsing(fn (): null => null)
                ->rules(['nullable', 'string', 'max:255']),
            ImportColumn::make('receipt_date')
                ->label('Receipt Date')
                ->guess(['receipt_date', 'date'])
                ->example(today()->toDateString())
                ->fillRecordUsing(fn (): null => null)
                ->rules(['nullable', 'string', 'max:40']),
            ImportColumn::make('item_sku')
                ->label('Item SKU')
                ->guess(['item_sku', 'sku', 'item', 'item_name'])
                ->example('MSP-0001')
                ->requiredMapping()
                ->fillRecordUsing(fn (): null => null)
                ->rules(['required', 'string', 'max:255']),
            ImportColumn::make('quantity_received')
                ->label('Quantity Received')
                ->guess(['quantity_received', 'quantity', 'qty'])
                ->example('1')
                ->requiredMapping()
                ->numeric()
                ->rules(['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999999999.99']),
        ];
    }

    public static function getOptionsFormComponents(): array
    {
        return [
            Select::make('warehouse_id')
                ->label('Default warehouse')
                ->helperText('Used for rows where the Warehouse column is blank or omitted.')
                ->options(fn (): array => WarehouseAccess::warehouses()->orderBy('name')->pluck('name', 'id')->all())
                ->default(fn (): ?int => WarehouseAccess::defaultId())
                ->searchable()
                ->nullable(),
            Select::make('source')
                ->label('Default receipt source')
                ->options([
                    'opening_stock' => 'Opening stock',
                    'supplier' => 'Supplier delivery',
                ])
                ->default('opening_stock')
                ->required(),
            TextInput::make('source_reference')
                ->label('Default reference')
                ->helperText('Used when the Reference column is blank or omitted.')
                ->maxLength(120)
                ->nullable(),
            DatePicker::make('receipt_date')
                ->label('Default receipt date')
                ->default(today())
                ->maxDate(today())
                ->nullable(),
            Toggle::make('post_receipts')
                ->label('Post receipts immediately to update stock balances')
                ->default(true),
        ];
    }

    public function resolveRecord(): GoodsReceiptItem
    {
        return new GoodsReceiptItem;
    }

    protected function beforeSave(): void
    {
        $actor = $this->import->user instanceof User ? $this->import->user : auth()->user();

        if (! $actor instanceof User || ! self::allowsImport($actor)) {
            throw new AuthorizationException('You are not authorized to import goods receipts.');
        }

        $source = $this->resolveSource();
        $reference = $this->resolveReference();
        $warehouse = $this->resolveWarehouse($actor);
        $supplier = $this->resolveSupplier($source);
        $receiptDate = $this->resolveReceiptDate();
        $item = $this->resolveInventoryItem();

        $directKey = self::directReferenceKey($warehouse->id, $supplier?->id, $reference);
        $receipt = $this->resolveOrCreateStagedReceipt($directKey, $warehouse, $supplier, $reference, $receiptDate);

        if (GoodsReceiptItem::query()->where('goods_receipt_id', $receipt->id)->where('inventory_item_id', $item->id)->exists()) {
            throw new RowImportFailedException("Item '{$item->sku}' appears more than once in receipt '{$reference}'.");
        }

        $this->record->goods_receipt_id = $receipt->id;
        $this->record->purchase_order_item_id = null;
        $this->record->inventory_item_id = $item->id;
        $this->record->unit_cost = null;
    }

    /** @param array<string, mixed> $options */
    public static function finalize(Import $import, array $options = []): void
    {
        $importKey = self::importCacheKey($import);
        $stagedMap = self::$stagedByImport[$importKey] ?? Cache::pull("goods_receipt_import:{$importKey}", []);
        unset(self::$stagedByImport[$importKey]);

        $receiptIds = array_values(array_unique(array_map('intval', $stagedMap)));

        if ($receiptIds === []) {
            return;
        }

        $shouldPost = (bool) ($options['post_receipts'] ?? true);

        if (! $shouldPost) {
            return;
        }

        $import->refresh();

        if ($import->getFailedRowsCount() > 0) {
            self::discardIncompleteDrafts($receiptIds);
            self::$finalFailureByImport[$importKey] = 'No goods receipts were posted because some rows failed validation. Fix the failed rows CSV and re-import.';

            return;
        }

        DB::transaction(function () use ($receiptIds, $importKey): void {
            $receipts = GoodsReceipt::query()
                ->whereKey($receiptIds)
                ->where('status', 'draft')
                ->whereNull('posted_at')
                ->orderBy('id')
                ->get();

            $postedNumbers = [];

            foreach ($receipts as $receipt) {
                if (! $receipt->items()->exists()) {
                    $receipt->delete();

                    continue;
                }

                $receipt->update(['status' => 'posted']);
                $postedNumbers[] = $receipt->receipt_number;
            }

            if ($postedNumbers !== []) {
                self::$postedByImport[$importKey] = $postedNumbers;
            }
        }, 3);
    }

    public static function allowsImport(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        $legacy = in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations, UserRole::Warehouse], true);

        return Permissions::allows('goods-receipts', 'import', $legacy, $user)
            && PostDirectGoodsReceipt::allows($user);
    }

    public function getJobConnection(): ?string
    {
        return 'sync';
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $importKey = self::importCacheKey($import);
        $postedNumbers = self::$postedByImport[$importKey] ?? [];
        $failureNote = self::$finalFailureByImport[$importKey] ?? null;
        unset(self::$postedByImport[$importKey], self::$finalFailureByImport[$importKey]);

        $body = 'Your goods receipt import has completed and '.Number::format($import->successful_rows).' '.str('item line')->plural($import->successful_rows).' processed.';

        if ($postedNumbers !== []) {
            $body .= ' Posted: '.implode(', ', $postedNumbers).'.';
        }

        if ($failureNote !== null) {
            $body .= ' '.$failureNote;
        }

        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= ' '.Number::format($failedRowsCount).' '.str('row')->plural($failedRowsCount).' failed to import.';
        }

        return $body;
    }

    public static function modifyCompletedNotification(Notification $notification, Import $import): Notification
    {
        $importKey = self::importCacheKey($import);

        if (isset(self::$finalFailureByImport[$importKey]) || $import->getFailedRowsCount() > 0) {
            return $notification->warning();
        }

        return $notification;
    }

    private function resolveSource(): string
    {
        $raw = trim((string) ($this->data['source'] ?? ''));

        if ($raw === '') {
            $raw = trim((string) ($this->options['source'] ?? 'opening_stock'));
        }

        $normalized = str_replace(['-', ' '], '_', strtolower($raw));

        return match ($normalized) {
            'opening', 'opening_stock', 'initial', 'initial_stock' => 'opening_stock',
            'supplier', 'supplier_delivery', 'direct_supplier_receipt', 'delivery' => 'supplier',
            default => throw new RowImportFailedException("Unsupported receipt source '{$raw}'. Use opening_stock or supplier."),
        };
    }

    private function resolveReference(): string
    {
        $reference = trim((string) ($this->data['source_reference'] ?? ''));

        if ($reference === '') {
            $reference = trim((string) ($this->options['source_reference'] ?? ''));
        }

        if ($reference === '') {
            throw new RowImportFailedException('A receipt reference is required either in the CSV or the Default reference option.');
        }

        if (mb_strlen($reference) > 120) {
            throw new RowImportFailedException('The receipt reference may not exceed 120 characters.');
        }

        return $reference;
    }

    private function resolveWarehouse(User $actor): Warehouse
    {
        $raw = trim((string) ($this->data['warehouse'] ?? ''));

        if ($raw === '' || strtoupper($raw) === 'DEFAULT') {
            $fallbackId = $this->options['warehouse_id'] ?? WarehouseAccess::defaultId();

            $warehouse = $fallbackId ? Warehouse::query()->find($fallbackId) : null;
        } else {
            $lower = Str::lower($raw);
            $warehouse = Warehouse::query()
                ->whereRaw('LOWER(code) = ?', [$lower])
                ->orWhereRaw('LOWER(name) = ?', [$lower])
                ->when(is_numeric($raw), fn ($q) => $q->orWhere('id', (int) $raw))
                ->first();
        }

        if (! $warehouse) {
            throw new RowImportFailedException($raw !== '' ? "Warehouse '{$raw}' was not found." : 'Select a default warehouse or provide one in the CSV.');
        }

        if (! WarehouseAccess::allows((int) $warehouse->id, $actor)) {
            throw new RowImportFailedException("You are not assigned to warehouse '{$warehouse->name}'.");
        }

        return $warehouse;
    }

    private function resolveSupplier(string $source): ?Partner
    {
        if ($source !== 'supplier') {
            return null;
        }

        $raw = trim((string) ($this->data['supplier'] ?? ''));

        if ($raw === '') {
            throw new RowImportFailedException('Supplier is required when source is supplier.');
        }

        $supplier = Partner::query()
            ->where('is_supplier', true)
            ->where(function ($query) use ($raw): void {
                $query->whereRaw('LOWER(name) = ?', [Str::lower($raw)]);

                if (is_numeric($raw)) {
                    $query->orWhere('id', (int) $raw);
                }
            })
            ->first();

        if (! $supplier) {
            throw new RowImportFailedException("Active supplier '{$raw}' was not found.");
        }

        return $supplier;
    }

    private function resolveReceiptDate(): string
    {
        $raw = trim((string) ($this->data['receipt_date'] ?? ''));

        if ($raw === '') {
            $optionDate = $this->options['receipt_date'] ?? null;
            $raw = filled($optionDate) ? (string) $optionDate : today()->toDateString();
        }

        try {
            $date = CarbonImmutable::parse($raw)->startOfDay();
        } catch (Throwable) {
            throw new RowImportFailedException("Invalid receipt date '{$raw}'.");
        }

        if ($date->isAfter(today()->endOfDay())) {
            throw new RowImportFailedException("Receipt date '{$date->toDateString()}' cannot be in the future.");
        }

        return $date->toDateString();
    }

    private function resolveInventoryItem(): InventoryItem
    {
        $lookup = trim((string) ($this->data['item_sku'] ?? ''));

        if ($lookup === '') {
            throw new RowImportFailedException('Item SKU is required.');
        }

        $lower = Str::lower($lookup);

        $item = InventoryItem::query()
            ->whereRaw('LOWER(sku) = ?', [$lower])
            ->first();

        if (! $item) {
            $item = InventoryItem::query()
                ->whereRaw('LOWER(name) = ?', [$lower])
                ->first();
        }

        if (! $item) {
            throw new RowImportFailedException("Inventory item '{$lookup}' was not found.");
        }

        return $item;
    }

    private function resolveOrCreateStagedReceipt(
        string $directKey,
        Warehouse $warehouse,
        ?Partner $supplier,
        string $reference,
        string $receiptDate,
    ): GoodsReceipt {
        $importKey = self::importCacheKey($this->import);
        $stagedMap = self::$stagedByImport[$importKey] ?? Cache::get("goods_receipt_import:{$importKey}", []);

        if (isset($stagedMap[$directKey])) {
            $existingDraft = GoodsReceipt::query()->find($stagedMap[$directKey]);

            if ($existingDraft) {
                return $existingDraft;
            }
        }

        $alreadyExists = GoodsReceipt::query()
            ->where('direct_reference_key', $directKey)
            ->exists()
            || GoodsReceipt::query()
                ->whereNull('purchase_order_id')
                ->whereNull('reversed_at')
                ->where('warehouse_id', $warehouse->id)
                ->where('supplier_id', $supplier?->id)
                ->whereRaw('LOWER(TRIM(source_reference)) = ?', [Str::lower($reference)])
                ->exists();

        if ($alreadyExists) {
            throw new RowImportFailedException("Reference '{$reference}' has already been received for {$warehouse->name}.");
        }

        $receipt = GoodsReceipt::create([
            'purchase_order_id' => null,
            'supplier_id' => $supplier?->id,
            'source_reference' => $reference,
            'direct_reference_key' => $directKey,
            'warehouse_id' => $warehouse->id,
            'receipt_date' => $receiptDate,
            'status' => 'draft',
        ]);

        $stagedMap[$directKey] = $receipt->id;
        self::$stagedByImport[$importKey] = $stagedMap;

        if ($this->import->getKey() !== null) {
            Cache::put("goods_receipt_import:{$importKey}", $stagedMap, now()->addHour());
        }

        return $receipt;
    }

    /** @param array<int, int> $receiptIds */
    private static function discardIncompleteDrafts(array $receiptIds): void
    {
        DB::transaction(function () use ($receiptIds): void {
            $drafts = GoodsReceipt::query()
                ->whereKey($receiptIds)
                ->where('status', 'draft')
                ->whereNull('posted_at')
                ->get();

            foreach ($drafts as $draft) {
                $draft->items()->delete();
                $draft->delete();
            }
        }, 3);
    }

    private static function directReferenceKey(int $warehouseId, ?int $supplierId, string $reference): string
    {
        return hash('sha256', implode('|', [$warehouseId, $supplierId ?? 'opening', Str::lower(trim($reference))]));
    }

    private static function importCacheKey(Import $import): string
    {
        return $import->getKey() !== null
            ? 'id:'.$import->getKey()
            : 'obj:'.spl_object_id($import);
    }
}
