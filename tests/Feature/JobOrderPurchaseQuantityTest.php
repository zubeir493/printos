<?php

use App\Filament\Resources\JobOrders\Pages\ViewJobOrder;
use App\Models\InventoryBalance;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\Partner;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\UserRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
});

it('suggests only the uncovered shortage when generating a draft purchase order', function (): void {
    $warehouse = Warehouse::factory()->create(['is_default' => true]);
    $supplier = Partner::factory()->create(['is_supplier' => true]);
    $board = InventoryItem::factory()->create([
        'type' => 'raw_material',
        'category' => 'board',
        'unit' => 'sheet',
        'purchase_unit' => 'pack',
        'conversion_factor' => 100,
        'price' => 1000,
        'average_cost' => 10,
    ]);
    InventoryBalance::create([
        'inventory_item_id' => $board->id,
        'warehouse_id' => $warehouse->id,
        'quantity_on_hand' => 600,
    ]);

    $job = JobOrder::factory()->create([
        'status' => 'design',
        'uses_production_ticket' => true,
        'paper' => [[
            'inventory_item_id' => $board->id,
            'required_quantity' => 653,
            'reserve_quantity' => 0,
        ]],
    ]);

    expect($job->materials_summary[0])->toMatchArray([
        'planned' => 653.0,
        'reserved' => 0.0,
        'required' => 653.0,
        'issued' => 0.0,
        'available' => 600.0,
        'shortage' => 53.0,
    ]);

    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertActionVisible('generate_po')
        ->callAction('generate_po', ['partner_id' => $supplier->id])
        ->assertHasNoActionErrors();

    $po = PurchaseOrder::query()->with('purchaseOrderItems')->sole();
    expect($po->status)->toBe('draft')
        ->and($po->purchaseOrderItems)->toHaveCount(1)
        ->and((float) $po->purchaseOrderItems->first()->quantity)->toBe(0.53);
});

it('suggests 53 base units directly when the item has no purchase unit', function (): void {
    $warehouse = Warehouse::factory()->create(['is_default' => true]);
    $supplier = Partner::factory()->create(['is_supplier' => true]);
    $board = InventoryItem::factory()->create([
        'type' => 'raw_material',
        'category' => 'board',
        'unit' => 'sheet',
        'purchase_unit' => null,
        'conversion_factor' => null,
        'price' => 10,
        'average_cost' => 10,
    ]);
    InventoryBalance::create([
        'inventory_item_id' => $board->id,
        'warehouse_id' => $warehouse->id,
        'quantity_on_hand' => 600,
    ]);

    $job = JobOrder::factory()->create([
        'status' => 'design',
        'uses_production_ticket' => true,
        'paper' => [[
            'inventory_item_id' => $board->id,
            'required_quantity' => 653,
            'reserve_quantity' => 0,
        ]],
    ]);

    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertActionVisible('generate_po')
        ->callAction('generate_po', ['partner_id' => $supplier->id])
        ->assertHasNoActionErrors();

    $po = PurchaseOrder::query()->with('purchaseOrderItems')->sole();
    expect($po->status)->toBe('draft')
        ->and((float) $po->purchaseOrderItems->sole()->quantity)->toBe(53.0);
});

it('hides generate_po and refuses to create an empty PO when stock covers the requirement', function (float $onHand): void {
    $warehouse = Warehouse::factory()->create(['is_default' => true]);
    $board = InventoryItem::factory()->create([
        'type' => 'raw_material',
        'category' => 'board',
        'unit' => 'sheet',
        'price' => 10,
        'average_cost' => 10,
    ]);
    InventoryBalance::create([
        'inventory_item_id' => $board->id,
        'warehouse_id' => $warehouse->id,
        'quantity_on_hand' => $onHand,
    ]);

    $job = JobOrder::factory()->create([
        'status' => 'design',
        'uses_production_ticket' => true,
        'paper' => [[
            'inventory_item_id' => $board->id,
            'required_quantity' => 653,
            'reserve_quantity' => 0,
        ]],
    ]);

    expect($job->materials_summary[0]['shortage'])->toBe(0.0);

    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertActionHidden('generate_po');

    expect(PurchaseOrder::count())->toBe(0);
})->with([
    'exact cover' => 653.0,
    'surplus stock' => 900.0,
]);

it('excludes stock in unauthorized warehouses when calculating purchase shortage', function (): void {
    $authorized = Warehouse::factory()->create(['is_default' => false]);
    $unauthorized = Warehouse::factory()->create(['is_default' => true]);
    $supplier = Partner::factory()->create(['is_supplier' => true]);
    $board = InventoryItem::factory()->create([
        'type' => 'raw_material',
        'category' => 'board',
        'unit' => 'sheet',
        'purchase_unit' => null,
        'conversion_factor' => null,
        'price' => 10,
        'average_cost' => 10,
    ]);
    InventoryBalance::create([
        'inventory_item_id' => $board->id,
        'warehouse_id' => $authorized->id,
        'quantity_on_hand' => 600,
    ]);
    InventoryBalance::create([
        'inventory_item_id' => $board->id,
        'warehouse_id' => $unauthorized->id,
        'quantity_on_hand' => 1000,
    ]);

    $warehouseBuyer = User::factory()->create([
        'role' => UserRole::Warehouse,
        'permission_overrides' => [
            'job-orders' => ['viewAny' => 'allow', 'view' => 'allow', 'generate_po' => 'allow'],
            'purchase-orders' => ['create' => 'allow', 'view' => 'allow', 'update' => 'allow'],
        ],
    ]);
    $warehouseBuyer->warehouses()->attach($authorized);
    $this->actingAs($warehouseBuyer);

    $job = JobOrder::factory()->create([
        'status' => 'design',
        'uses_production_ticket' => true,
        'paper' => [[
            'inventory_item_id' => $board->id,
            'required_quantity' => 653,
            'reserve_quantity' => 0,
        ]],
    ]);

    expect($job->materials_summary[0]['available'])->toBe(600.0)
        ->and($job->materials_summary[0]['shortage'])->toBe(53.0);

    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertActionVisible('generate_po')
        ->callAction('generate_po', ['partner_id' => $supplier->id])
        ->assertHasNoActionErrors();

    $po = PurchaseOrder::query()->with('purchaseOrderItems')->sole();
    expect((float) $po->purchaseOrderItems->sole()->quantity)->toBe(53.0);
});

it('recomputes shortage inside the transaction and avoids an empty PO when stock arrives before submit', function (): void {
    $warehouse = Warehouse::factory()->create(['is_default' => true]);
    $supplier = Partner::factory()->create(['is_supplier' => true]);
    $board = InventoryItem::factory()->create([
        'type' => 'raw_material',
        'category' => 'board',
        'unit' => 'sheet',
        'price' => 10,
        'average_cost' => 10,
    ]);
    $balance = InventoryBalance::create([
        'inventory_item_id' => $board->id,
        'warehouse_id' => $warehouse->id,
        'quantity_on_hand' => 600,
    ]);

    $job = JobOrder::factory()->create([
        'status' => 'design',
        'uses_production_ticket' => true,
        'paper' => [[
            'inventory_item_id' => $board->id,
            'required_quantity' => 653,
            'reserve_quantity' => 0,
        ]],
    ]);

    $component = Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->mountAction('generate_po');

    $balance->update(['quantity_on_hand' => 700]);

    $component->setActionData(['partner_id' => $supplier->id])
        ->callMountedAction();

    expect(PurchaseOrder::count())->toBe(0)
        ->and($job->fresh()->materialsSummaryFor($warehouse->id)[0]['shortage'])->toBe(0.0);
});

it('rejects generating an empty PO when the selected supply warehouse covers the demand', function (): void {
    $shortWarehouse = Warehouse::factory()->create(['is_default' => false]);
    $fullWarehouse = Warehouse::factory()->create(['is_default' => true]);
    $supplier = Partner::factory()->create(['is_supplier' => true]);
    $board = InventoryItem::factory()->create([
        'type' => 'raw_material',
        'category' => 'board',
        'unit' => 'sheet',
        'price' => 10,
        'average_cost' => 10,
    ]);
    InventoryBalance::create([
        'inventory_item_id' => $board->id,
        'warehouse_id' => $fullWarehouse->id,
        'quantity_on_hand' => 700,
    ]);
    InventoryBalance::create([
        'inventory_item_id' => $board->id,
        'warehouse_id' => $shortWarehouse->id,
        'quantity_on_hand' => 100,
    ]);

    $job = JobOrder::factory()->create([
        'status' => 'design',
        'uses_production_ticket' => true,
        'paper' => [[
            'inventory_item_id' => $board->id,
            'required_quantity' => 653,
            'reserve_quantity' => 0,
        ]],
    ]);

    expect($job->materialsSummaryFor($shortWarehouse->id)[0]['shortage'])->toBe(553.0)
        ->and($job->materialsSummaryFor($fullWarehouse->id)[0]['shortage'])->toBe(0.0);

    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertActionHidden('generate_po');
});
