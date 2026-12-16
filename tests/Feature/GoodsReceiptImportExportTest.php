<?php

use App\Filament\Exports\GoodsReceiptExporter;
use App\Filament\Imports\GoodsReceiptImporter;
use App\Filament\Resources\GoodsReceipts\Pages\ListGoodsReceipts;
use App\Models\GoodsReceipt;
use App\Models\InventoryBalance;
use App\Models\InventoryItem;
use App\Models\Partner;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\UserRole;
use Filament\Actions\Exports\Models\Export;
use Filament\Actions\Imports\ImportDispatcher;
use Filament\Actions\Imports\Jobs\ImportCsv;
use Filament\Actions\Imports\Models\Import;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Notification::fake();
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
});

it('registers header import and export actions on goods receipts without changing row actions', function (): void {
    $listSource = file_get_contents(app_path('Filament/Resources/GoodsReceipts/Pages/ListGoodsReceipts.php'));

    expect($listSource)
        ->toContain("Action::make('directReceipt')")
        ->toContain('ActionGroup::make([')
        ->toContain('ImportAction::make()')
        ->toContain('GoodsReceiptImporter::class')
        ->toContain('ExportAction::make()')
        ->toContain('GoodsReceiptExporter::class');

    expect(strpos($listSource, "Action::make('directReceipt')"))
        ->toBeLessThan(strpos($listSource, 'ActionGroup::make(['));

    Livewire::test(ListGoodsReceipts::class)
        ->assertActionVisible('directReceipt')
        ->assertActionVisible('import')
        ->assertActionVisible('export');
});

it('restricts goods receipt import and export actions according to role permissions', function (): void {
    $sales = User::factory()->create(['role' => UserRole::Sales]);
    $this->actingAs($sales);
    expect(GoodsReceiptImporter::allowsImport($sales))->toBeFalse();

    $warehouse = Warehouse::factory()->create();
    $warehouseUser = User::factory()->create(['role' => UserRole::Warehouse]);
    $warehouseUser->warehouses()->attach($warehouse);
    $this->actingAs($warehouseUser);
    expect(GoodsReceiptImporter::allowsImport($warehouseUser))->toBeTrue();

    Livewire::test(ListGoodsReceipts::class)
        ->assertActionVisible('import')
        ->assertActionVisible('export');
});

it('exports goods receipt summary columns cleanly', function (): void {
    $warehouse = Warehouse::factory()->create(['name' => 'Central Store']);
    $supplier = Partner::factory()->create(['name' => 'Apex Parts Ltd', 'is_supplier' => true]);
    $item = InventoryItem::factory()->create(['average_cost' => 15]);

    $receipt = GoodsReceipt::create([
        'supplier_id' => $supplier->id,
        'source_reference' => 'DN-900',
        'warehouse_id' => $warehouse->id,
        'receipt_date' => '2026-12-10',
        'status' => 'draft',
    ]);
    $receipt->items()->create(['inventory_item_id' => $item->id, 'quantity_received' => 4]);
    $receipt->update(['status' => 'posted']);

    $columns = collect(GoodsReceiptExporter::getColumns())
        ->mapWithKeys(fn ($col): array => [$col->getName() => $col->getLabel()])
        ->all();

    $values = (new GoodsReceiptExporter(new Export, $columns, []))($receipt->fresh());
    $mapped = array_combine(array_keys($columns), $values);

    expect($mapped['receipt_number'])->toBe($receipt->receipt_number)
        ->and($mapped['source'])->toBe('Direct supplier receipt')
        ->and($mapped['supplier.name'])->toBe('Apex Parts Ltd')
        ->and($mapped['source_reference'])->toBe('DN-900')
        ->and($mapped['warehouse.name'])->toBe('Central Store')
        ->and($mapped['status'])->toBe('Posted')
        ->and((int) $mapped['items_count'])->toBe(1)
        ->and($mapped['total_quantity'])->toBe('4.00');
});

it('groups csv lines into one posted direct goods receipt and rejects duplicates and unauthorized warehouses', function (): void {
    $assigned = Warehouse::factory()->create(['name' => 'Main Warehouse', 'code' => 'MAIN', 'is_default' => true]);
    $other = Warehouse::factory()->create(['name' => 'Branch Warehouse', 'code' => 'BR01']);
    $user = User::factory()->create(['role' => UserRole::Warehouse]);
    $user->warehouses()->attach($assigned);
    $this->actingAs($user);

    $partA = InventoryItem::factory()->create(['sku' => 'MSP-0001', 'type' => 'spare_parts', 'average_cost' => 0]);
    $partB = InventoryItem::factory()->create(['sku' => 'MSP-0002', 'type' => 'spare_parts', 'average_cost' => 25]);

    $import = Import::create([
        'user_id' => $user->id,
        'file_name' => 'opening.csv',
        'file_path' => 'opening.csv',
        'importer' => GoodsReceiptImporter::class,
        'total_rows' => 2,
    ]);

    $columnMap = [
        'source' => 'source',
        'source_reference' => 'source_reference',
        'warehouse' => 'warehouse',
        'receipt_date' => 'receipt_date',
        'item_sku' => 'item_sku',
        'quantity_received' => 'quantity_received',
    ];

    app(ImportDispatcher::class)->dispatch(
        import: $import,
        importChunks: [[
            [
                'source' => 'opening_stock',
                'source_reference' => 'OPENING-TEST-01',
                'warehouse' => '',
                'receipt_date' => '2026-12-15',
                'item_sku' => 'MSP-0001',
                'quantity_received' => '3',
            ],
            [
                'source' => '',
                'source_reference' => 'OPENING-TEST-01',
                'warehouse' => 'MAIN',
                'receipt_date' => '2026-12-15',
                'item_sku' => 'MSP-0002',
                'quantity_received' => '5',
            ],
        ]],
        columnMap: $columnMap,
        options: [
            'warehouse_id' => $assigned->id,
            'source' => 'opening_stock',
            'post_receipts' => true,
        ],
        job: ImportCsv::class,
        authGuard: 'web',
    );

    expect($import->fresh()->successful_rows)->toBe(2)
        ->and($import->fresh()->getFailedRowsCount())->toBe(0)
        ->and(GoodsReceipt::count())->toBe(1);

    $receipt = GoodsReceipt::query()->sole();
    expect($receipt->status)->toBe('posted')
        ->and($receipt->posted_at)->not->toBeNull()
        ->and($receipt->warehouse_id)->toBe($assigned->id)
        ->and($receipt->source_reference)->toBe('OPENING-TEST-01')
        ->and($receipt->items()->count())->toBe(2)
        ->and((float) InventoryBalance::where('inventory_item_id', $partA->id)->value('quantity_on_hand'))->toBe(3.0)
        ->and((float) InventoryBalance::where('inventory_item_id', $partB->id)->value('quantity_on_hand'))->toBe(5.0)
        ->and((float) $partB->refresh()->average_cost)->toBe(25.0)
        ->and(StockMovement::where('type', GoodsReceipt::DIRECT_MOVEMENT)->count())->toBe(2);

    // Re-importing same reference must fail cleanly without adding stock twice,
    // and unassigned warehouse must also be rejected without leaving draft receipts.
    $csv = implode("\n", [
        'source,source_reference,warehouse,receipt_date,item_sku,quantity_received',
        'opening_stock,OPENING-TEST-01,MAIN,2026-12-15,MSP-0001,2',
        'opening_stock,OPENING-BR01,BR01,2026-12-15,MSP-0001,2',
    ]);
    $upload = UploadedFile::fake()->createWithContent('retry.csv', $csv);

    Livewire::test(ListGoodsReceipts::class)
        ->callAction('import', [
            'file' => $upload,
            'columnMap' => $columnMap,
            'warehouse_id' => $assigned->id,
            'source' => 'opening_stock',
            'post_receipts' => true,
        ])
        ->assertHasNoActionErrors();

    expect(GoodsReceipt::count())->toBe(1)
        ->and((float) InventoryBalance::where('inventory_item_id', $partA->id)->value('quantity_on_hand'))->toBe(3.0);
});

it('discards incomplete staged draft receipts when any csv row fails validation', function (): void {
    $warehouse = Warehouse::factory()->create(['is_default' => true]);
    InventoryItem::factory()->create(['sku' => 'MSP-VALID']);

    $import = Import::create([
        'user_id' => auth()->id(),
        'file_name' => 'partial-bad.csv',
        'file_path' => 'partial-bad.csv',
        'importer' => GoodsReceiptImporter::class,
        'total_rows' => 2,
    ]);

    app(ImportDispatcher::class)->dispatch(
        import: $import,
        importChunks: [[
            [
                'source_reference' => 'PARTIAL-FAIL-01',
                'item_sku' => 'MSP-VALID',
                'quantity_received' => '4',
            ],
            [
                'source_reference' => 'PARTIAL-FAIL-01',
                'item_sku' => 'NON-EXISTENT-SKU',
                'quantity_received' => '2',
            ],
        ]],
        columnMap: [
            'source_reference' => 'source_reference',
            'item_sku' => 'item_sku',
            'quantity_received' => 'quantity_received',
        ],
        options: [
            'warehouse_id' => $warehouse->id,
            'source' => 'opening_stock',
            'receipt_date' => today()->toDateString(),
            'post_receipts' => true,
        ],
        job: ImportCsv::class,
        authGuard: 'web',
    );

    expect($import->fresh()->getFailedRowsCount())->toBe(1)
        ->and(GoodsReceipt::count())->toBe(0)
        ->and(StockMovement::count())->toBe(0)
        ->and(InventoryBalance::count())->toBe(0);
});
