<?php

use App\Filament\Imports\GoodsReceiptImporter;
use App\Filament\Imports\InventoryItemImporter;
use App\Filament\Resources\InventoryItems\Pages\ListInventoryItems;
use App\Models\GoodsReceipt;
use App\Models\InventoryBalance;
use App\Models\InventoryItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\InventoryItemMedia;
use App\UserRole;
use Filament\Actions\Imports\ImportDispatcher;
use Filament\Actions\Imports\Jobs\ImportCsv;
use Filament\Actions\Imports\Models\Import;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use League\Csv\Reader;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Notification::fake();
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
});

function makeValidPngBytes(): string
{
    $image = imagecreatetruecolor(8, 8);
    ob_start();
    imagepng($image);
    $bytes = (string) ob_get_clean();
    imagedestroy($image);

    return $bytes;
}

it('shows thumbnail image urls and svg placeholder in inventory items table', function (): void {
    Storage::fake('local');
    config()->set('filesystems.private_disk', 'local');

    $withImage = InventoryItem::factory()->create([
        'name' => 'Motor Belt',
        'sku' => 'MSP-IMG',
        'type' => 'spare_parts',
        'image' => InventoryItemMedia::store('MSP-IMG', makeValidPngBytes(), 'png'),
    ]);

    $withoutImage = InventoryItem::factory()->create([
        'name' => 'Plain Nut',
        'sku' => 'MSP-NOIMG',
        'type' => 'spare_parts',
        'image' => null,
    ]);

    $page = Livewire::test(ListInventoryItems::class)
        ->loadTable()
        ->assertSuccessful()
        ->assertSeeHtml('data:image/svg+xml;base64,')
        ->assertSeeHtml('/private-storage/local/inventory/items/')
        ->searchTable('MSP-IMG')
        ->assertCanSeeTableRecords([$withImage])
        ->assertCanNotSeeTableRecords([$withoutImage]);

    $signedUrl = InventoryItemMedia::thumbnailUrl($withImage);
    expect($signedUrl)->not->toBeNull();

    $this->get($signedUrl)
        ->assertSuccessful()
        ->assertHeader('Content-Type', 'image/png');
});

it('imports inventory items with images extracted from an uploaded zip archive and cleans up temp zip', function (): void {
    Storage::fake('local');
    config()->set('filesystems.private_disk', 'local');

    $existing = InventoryItem::factory()->create([
        'name' => 'Old Spare Part',
        'sku' => 'MSP-100',
        'type' => 'spare_parts',
        'unit' => 'piece',
        'average_cost' => 42.50,
    ]);

    $zipRelative = 'imports/item-images/test-images.zip';
    $zipFull = Storage::disk('local')->path($zipRelative);
    @mkdir(dirname($zipFull), 0777, true);
    $zip = new ZipArchive;
    $zip->open($zipFull, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('photos/part-100.png', makeValidPngBytes());
    $zip->addFromString('photos/part-101.png', makeValidPngBytes());
    $zip->addFromString('photos/not-an-image.txt', 'not an image');
    $zip->close();

    $import = Import::create([
        'user_id' => auth()->id(),
        'file_name' => 'items.csv',
        'file_path' => 'items.csv',
        'importer' => InventoryItemImporter::class,
        'total_rows' => 4,
    ]);

    $columnMap = [
        'name' => 'name',
        'image' => 'image',
        'sku' => 'sku',
        'unit' => 'unit',
        'average_cost' => 'average_cost',
        'type' => 'type',
        'is_sellable' => 'is_sellable',
    ];

    app(ImportDispatcher::class)->dispatch(
        import: $import,
        importChunks: [[
            [
                'name' => 'Updated Spare Part 100',
                'image' => 'photos/part-100.png',
                'sku' => 'MSP-100',
                'unit' => 'piece',
                'average_cost' => '',
                'type' => 'spare_parts',
                'is_sellable' => '0',
            ],
            [
                'name' => 'New Spare Part 101',
                'image' => 'part-101.png',
                'sku' => 'MSP-101',
                'unit' => 'piece',
                'average_cost' => '12.50',
                'type' => 'spare_parts',
                'is_sellable' => '0',
            ],
            [
                'name' => 'Invalid Image File',
                'image' => 'photos/not-an-image.txt',
                'sku' => 'MSP-BAD-IMG',
                'unit' => 'piece',
                'average_cost' => '0',
                'type' => 'spare_parts',
                'is_sellable' => '0',
            ],
            [
                'name' => 'Missing Image Entry',
                'image' => 'photos/missing.png',
                'sku' => 'MSP-MISSING-IMG',
                'unit' => 'piece',
                'average_cost' => '0',
                'type' => 'spare_parts',
                'is_sellable' => '0',
            ],
        ]],
        columnMap: $columnMap,
        options: ['images_archive' => $zipRelative],
        job: ImportCsv::class,
        authGuard: 'web',
    );

    expect($import->fresh()->failedRows()->pluck('validation_error')->all())->toHaveCount(2)
        ->and($import->fresh()->successful_rows)->toBe(2)
        ->and(Storage::disk('local')->exists($zipRelative))->toBeFalse();

    $existing->refresh();
    $created = InventoryItem::where('sku', 'MSP-101')->firstOrFail();

    expect($existing->name)->toBe('Updated Spare Part 100')
        ->and((float) $existing->average_cost)->toBe(42.5)
        ->and($existing->image)->toStartWith('inventory/items/')
        ->and(Storage::disk('local')->exists($existing->image))->toBeTrue()
        ->and($created->image)->toStartWith('inventory/items/')
        ->and(Storage::disk('local')->exists($created->image))->toBeTrue()
        ->and(InventoryItem::where('sku', 'MSP-BAD-IMG')->exists())->toBeFalse()
        ->and(InventoryItem::where('sku', 'MSP-MISSING-IMG')->exists())->toBeFalse();
});

it('imports items and images zip via the livewire list page import action modal', function (): void {
    Storage::fake('local');
    config()->set('filesystems.private_disk', 'local');

    $tmpZipPath = tempnam(sys_get_temp_dir(), 'inv_zip_');
    $zip = new ZipArchive;
    $zip->open($tmpZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('photos/modal-item.png', makeValidPngBytes());
    $zip->close();

    $csvUpload = UploadedFile::fake()->createWithContent(
        'items.csv',
        "name,image,sku,unit,average_cost,type,is_sellable\n\"Modal Spare\",photos/modal-item.png,MSP-MODAL,piece,0,spare_parts,0\n"
    );
    $zipUpload = UploadedFile::fake()->createWithContent('images.zip', (string) file_get_contents($tmpZipPath));

    Livewire::test(ListInventoryItems::class)
        ->callAction('import', [
            'file' => $csvUpload,
            'images_archive' => $zipUpload,
            'columnMap' => [
                'name' => 'name',
                'image' => 'image',
                'sku' => 'sku',
                'unit' => 'unit',
                'average_cost' => 'average_cost',
                'type' => 'type',
                'is_sellable' => 'is_sellable',
            ],
        ])
        ->assertHasNoActionErrors();

    @unlink($tmpZipPath);

    $item = InventoryItem::where('sku', 'MSP-MODAL')->firstOrFail();
    expect($item->image)->toStartWith('inventory/items/')
        ->and(Storage::disk('local')->exists($item->image))->toBeTrue();
});

it('verifies the generated miller spare parts bundle end to end with all 71 items images and stock', function (): void {
    $bundleDir = storage_path('app/miller-spare-parts-import');
    $itemsCsv = $bundleDir.'/miller-spare-parts-items.csv';
    $receiptCsv = $bundleDir.'/miller-spare-parts-goods-receipt.csv';
    $imagesZip = $bundleDir.'/miller-spare-parts-images.zip';

    expect(is_file($itemsCsv))->toBeTrue()
        ->and(is_file($receiptCsv))->toBeTrue()
        ->and(is_file($imagesZip))->toBeTrue();

    Storage::fake('local');
    config()->set('filesystems.private_disk', 'local');

    $zipRelative = 'imports/item-images/bundle-copy.zip';
    $zipFull = Storage::disk('local')->path($zipRelative);
    @mkdir(dirname($zipFull), 0777, true);
    copy($imagesZip, $zipFull);

    $itemsReader = Reader::from($itemsCsv);
    $itemsReader->setHeaderOffset(0);
    $itemRows = array_values(iterator_to_array($itemsReader->getRecords()));
    expect($itemRows)->toHaveCount(71);

    $itemImport = Import::create([
        'user_id' => auth()->id(),
        'file_name' => 'miller-spare-parts-items.csv',
        'file_path' => $itemsCsv,
        'importer' => InventoryItemImporter::class,
        'total_rows' => count($itemRows),
    ]);

    app(ImportDispatcher::class)->dispatch(
        import: $itemImport,
        importChunks: [$itemRows],
        columnMap: [
            'name' => 'name',
            'image' => 'image',
            'sku' => 'sku',
            'unit' => 'unit',
            'average_cost' => 'average_cost',
            'type' => 'type',
            'is_sellable' => 'is_sellable',
        ],
        options: ['images_archive' => $zipRelative],
        job: ImportCsv::class,
        authGuard: 'web',
    );

    expect($itemImport->fresh()->failedRows()->pluck('validation_error')->all())->toBe([])
        ->and(InventoryItem::where('type', 'spare_parts')->count())->toBe(71)
        ->and(InventoryItem::where('type', 'spare_parts')->whereNotNull('image')->count())->toBe(71);

    $warehouse = Warehouse::factory()->create(['name' => 'VPS Main', 'is_default' => true]);

    $receiptReader = Reader::from($receiptCsv);
    $receiptReader->setHeaderOffset(0);
    $receiptRows = iterator_to_array($receiptReader->getRecords());
    expect($receiptRows)->toHaveCount(71);

    $receiptImport = Import::create([
        'user_id' => auth()->id(),
        'file_name' => 'miller-spare-parts-goods-receipt.csv',
        'file_path' => $receiptCsv,
        'importer' => GoodsReceiptImporter::class,
        'total_rows' => count($receiptRows),
    ]);

    app(ImportDispatcher::class)->dispatch(
        import: $receiptImport,
        importChunks: [$receiptRows],
        columnMap: [
            'source' => 'source',
            'source_reference' => 'source_reference',
            'supplier' => 'supplier',
            'warehouse' => 'warehouse',
            'receipt_date' => 'receipt_date',
            'item_sku' => 'item_sku',
            'quantity_received' => 'quantity_received',
        ],
        options: [
            'warehouse_id' => $warehouse->id,
            'source' => 'opening_stock',
            'post_receipts' => true,
        ],
        job: ImportCsv::class,
        authGuard: 'web',
    );

    expect($receiptImport->fresh()->getFailedRowsCount())->toBe(0)
        ->and(GoodsReceipt::count())->toBe(1)
        ->and(GoodsReceipt::firstOrFail()->status)->toBe('posted')
        ->and(GoodsReceipt::firstOrFail()->items()->count())->toBe(71)
        ->and((float) InventoryBalance::sum('quantity_on_hand'))->toBe(121.0)
        ->and((float) InventoryBalance::whereHas('inventoryItem', fn ($q) => $q->where('sku', 'MSP-0002'))->value('quantity_on_hand'))->toBe(5.0)
        ->and((float) InventoryBalance::whereHas('inventoryItem', fn ($q) => $q->where('sku', 'MSP-0069'))->value('quantity_on_hand'))->toBe(8.0);
});
