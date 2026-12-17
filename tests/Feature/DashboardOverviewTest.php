<?php

use App\Filament\Design\Widgets\DesignSLAStats;
use App\Filament\Finance\Widgets\FinancePanelStats;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\JobOrders\Pages\ListJobOrders;
use App\Filament\Support\JobQueue;
use App\Filament\Widgets\AdminHealthStats;
use App\Filament\Widgets\BankBalanceMixWidget;
use App\Filament\Widgets\ExecutivePulseWidget;
use App\Filament\Widgets\JobDeadlinesWidget;
use App\Filament\Widgets\OverdueCollectionsWidget;
use App\Models\Artwork;
use App\Models\Invoice;
use App\Models\JobOrder;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\User;
use App\UserRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    Livewire::withoutLazyLoading();
});

test('the dashboard compares adjacent calendar periods using net amounts on valid payments', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    Payment::factory()->create(['payment_date' => today(), 'direction' => 'inbound', 'amount' => 500, 'withholding_amount' => 30]);
    Payment::factory()->create(['payment_date' => today()->subDays(6), 'direction' => 'outbound', 'amount' => 600, 'withholding_amount' => 20]);
    Payment::factory()->create(['payment_date' => today()->subDays(7), 'direction' => 'inbound', 'amount' => 235]);
    Payment::factory()->create(['payment_date' => today()->subDays(14), 'direction' => 'outbound', 'amount' => 100]);
    Payment::factory()->create(['payment_date' => today(), 'direction' => 'inbound', 'amount' => 800, 'voided_at' => now()]);
    Payment::factory()->create(['payment_date' => today()->addDay(), 'direction' => 'inbound', 'amount' => 70]);

    $widget = Livewire::test(ExecutivePulseWidget::class)
        ->assertViewHas('metrics', fn (array $metrics): bool => $metrics['net']['total'] === 125.0 && $metrics['out']['prior'] === 100.0)
        ->call('changePeriod', 7)
        ->assertViewHas('metrics', fn (array $metrics): bool => $metrics['net']['total'] === -110.0
            && $metrics['in']['change'] === 100.0 && $metrics['out']['change'] === null
            && $metrics['net']['values'][1] === [-580.0, 0.0, 0.0, 0.0, 0.0, 0.0, 470.0])
        ->call('changePeriod', 30)
        ->assertViewHas('metrics', fn (array $metrics): bool => $metrics['net']['total'] === 25.0);

    // The application's Livewire exception hook can turn HTTP errors into notifications.
    expect(fn () => $widget->instance()->changePeriod(90))
        ->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(422));
    $widget->assertSet('days', 30);
});

test('design deadlines only link assigned active jobs due before the next week', function (): void {
    $this->actingAs($designer = User::factory()->create(['role' => UserRole::Design]));
    $jobs = JobOrder::factory()->state(['status' => 'design', 'designer_id' => $designer->id, 'production_due_date' => today()]);
    $job = $jobs->create(['name' => 'Assigned labels']);
    $jobs->create(['name' => 'Other designer', 'designer_id' => null]);
    $jobs->createQuietly(['name' => 'Finished labels', 'status' => 'completed']);
    $jobs->create(['name' => 'Future labels', 'production_due_date' => today()->addWeek()]);
    $jobs->create(['name' => 'Legacy order', 'production_due_date' => null, 'uses_production_ticket' => false, 'submission_date' => today()->subDay()]);

    Livewire::test(JobDeadlinesWidget::class)
        ->assertViewHas('total', 2)
        ->assertSeeInOrder(['Legacy order', '1d late', 'Assigned labels', 'Today'])
        ->assertSee(JobOrderResource::getUrl('view', ['record' => $job]))
        ->assertDontSee('Other designer')->assertDontSee('Finished labels')->assertDontSee('Future labels');

    expect(ExecutivePulseWidget::canView())->toBeFalse()
        ->and(OverdueCollectionsWidget::canView())->toBeFalse()
        ->and(BankBalanceMixWidget::canView())->toBeFalse();
});

test('collections rank outstanding customer balances and exclude supplier and closed invoices', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Finance]));
    $partner = Partner::factory()->create();
    $createInvoice = fn (string $number, array $overrides = []): Invoice => Invoice::create([
        'invoice_number' => $number,
        'invoice_type' => 'sales',
        'order_type' => 'sales_order',
        'partner_id' => $partner->id,
        'invoice_date' => today()->subDays(10),
        'due_date' => today()->subDay(),
        'subtotal' => 250, 'tax_amount' => 0, 'total_amount' => 250, 'balance_due' => 250,
        'status' => 'unpaid', 'filename' => $number.'.pdf', 'file_path' => 'invoices/'.$number.'.pdf',
        ...$overrides,
    ]);
    $createInvoice('INV-LOW', ['status' => 'partial', 'balance_due' => 40]);
    $high = $createInvoice('INV-HIGH', ['invoice_type' => 'service']);
    $createInvoice('INV-SUPPLIER', ['invoice_type' => 'purchase']);
    $createInvoice('INV-PAID', ['status' => 'paid']);
    $createInvoice('INV-DRAFT', ['status' => 'draft']);
    $createInvoice('INV-TODAY', ['due_date' => today()]);

    Livewire::test(OverdueCollectionsWidget::class)
        ->assertSee('290.00')->assertSeeInOrder(['INV-HIGH', 'INV-LOW'])
        ->assertSee(InvoiceResource::getUrl('view', ['record' => $high]))
        ->assertDontSee('INV-SUPPLIER')->assertDontSee('INV-PAID')->assertDontSee('INV-DRAFT')->assertDontSee('INV-TODAY');
});

test('the admin dashboard shows useful empty states and creation shortcuts', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));

    $this->get('/')->assertSuccessful()
        ->assertSee('New job order')->assertSee('Record payment')
        ->assertSee(JobOrderResource::getUrl(parameters: ['filters' => ['status' => ['value' => 'production']]]))
        ->assertSee('No payments recorded')->assertSee('No production deadlines')
        ->assertSee('No overdue customer invoices')->assertSee('No active bank accounts')->assertSee('Work queues');
});

test('admin priority cards link to exactly the open jobs they count', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $jobs = JobOrder::factory()->state(['status' => 'design', 'production_due_date' => today()]);
    $today = $jobs->create(['name' => 'Proof for today']);
    $legacy = $jobs->create(['production_due_date' => null, 'uses_production_ticket' => false, 'submission_date' => today()]);
    $late = $jobs->create(['production_due_date' => today()->subDay()]);
    $jobs->create(['status' => 'draft']);
    $jobs->createQuietly(['status' => 'production', 'production_completed_at' => now()]);
    $jobs->create(['status' => 'cancelled']);
    foreach (['front.pdf', 'back.pdf'] as $file) {
        Artwork::create(['filename' => $file, 'is_approved' => false, 'job_order_id' => $today->id]);
    }

    $this->get('/')->assertSuccessful()
        ->assertSeeInOrder(['New job order', 'Active jobs', 'Due today', 'Overdue jobs', 'Artwork approvals', 'Cash flow'])
        ->assertDontSee('Inventory Shrinkage')
        ->assertSee(JobQueue::DUE_TODAY->url());

    expect(JobQueue::ACTIVE->stat()->getValue())->toBe(3)
        ->and(JobQueue::DUE_TODAY->stat()->getValue())->toBe(2)
        ->and(JobQueue::OVERDUE->stat()->getValue())->toBe(1)
        ->and(JobQueue::ARTWORK_REVIEW->stat()->getValue())->toBe(1);

    Livewire::withQueryParams(['filters' => ['work_queue' => ['value' => 'due_today']]])
        ->test(ListJobOrders::class)->loadTable()
        ->assertCanSeeTableRecords([$today, $legacy])->assertCountTableRecords(2)
        ->assertCanNotSeeTableRecords([$late]);
});

test('a designer sees assigned proofs and artwork without shop financials', function (): void {
    $designer = User::factory()->create(['role' => UserRole::Design]);
    $jobs = JobOrder::factory()->state(['status' => 'design', 'proof_due_date' => today(), 'designer_id' => $designer->id]);
    $mine = $jobs->createQuietly(['name' => 'My poster']);
    $jobs->createQuietly(['name' => 'My leaflet', 'proof_due_date' => today()->subDay()]);
    $other = $jobs->createQuietly(['name' => 'Unrelated work', 'designer_id' => null]);
    foreach ([$mine, $other] as $job) {
        Artwork::create(['filename' => 'proof.pdf', 'is_approved' => false, 'job_order_id' => $job->id]);
    }

    $this->actingAs($designer);
    $this->get('/')->assertSuccessful()
        ->assertSeeInOrder(['Proofs due today', 'Overdue proofs', 'Proof queue', 'My leaflet', 'My poster'])
        ->assertDontSee('Unrelated work')->assertDontSee('Cash flow')->assertDontSee('Bank balances')
        ->assertDontSee('Record payment')->assertDontSee('New job order')->assertDontSee('Work queues');

    expect(JobQueue::DESIGN->stat()->getValue())->toBe(2)
        ->and(JobQueue::PROOFS_TODAY->stat()->getValue())->toBe(1)
        ->and(JobQueue::PROOFS_LATE->stat()->getValue())->toBe(1)
        ->and(JobQueue::ARTWORK_REVIEW->stat()->getValue())->toBe(1);

    Livewire::withHeaders(['Accept' => 'application/json'])->test(AdminHealthStats::class)->assertForbidden();
    Livewire::withHeaders(['Accept' => 'application/json'])->test(FinancePanelStats::class)->assertForbidden();
});

test('typists have a text queue and see only their own assignments', function (): void {
    $this->actingAs($typist = User::factory()->create(['role' => UserRole::Typist]));
    JobOrder::factory()->createQuietly(['status' => 'design', 'typist_id' => $typist->id, 'name' => 'Assigned manuscript']);
    JobOrder::factory()->createQuietly(['status' => 'design', 'name' => 'Unassigned book']);

    $this->get('/')->assertSuccessful()->assertSee('Text approvals')->assertSee('Assigned manuscript')
        ->assertDontSee('Unassigned book')->assertDontSee('Artwork approvals')->assertDontSee('Cash flow');
});

test('custom dashboard permissions keep all stats first and deduplicate shared widgets', function (): void {
    $this->actingAs(User::factory()->create([
        'role' => UserRole::Finance,
        'permission_overrides' => ['dashboard' => ['design' => 'allow', 'admin' => 'deny']],
    ]));

    $widgets = (new Dashboard)->getWidgets();
    expect(array_slice($widgets, 0, 2))->toBe([DesignSLAStats::class, FinancePanelStats::class])
        ->and($widgets)->not->toContain(AdminHealthStats::class)
        ->and(array_unique($widgets))->toBe($widgets);
});

test('finance permissions can hide sensitive dashboard totals', function (): void {
    $this->actingAs(User::factory()->create([
        'role' => UserRole::Finance,
        'permission_overrides' => ['data-visibility' => ['money' => 'deny']],
    ]));

    expect(FinancePanelStats::canView())->toBeFalse()
        ->and(BankBalanceMixWidget::canView())->toBeFalse()
        ->and(OverdueCollectionsWidget::canView())->toBeFalse()
        ->and(ExecutivePulseWidget::canView())->toBeFalse();
});

test('finance sees finance stats before the chart and no shop management queues', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Finance]));

    $this->get('/')->assertSuccessful()
        ->assertSeeInOrder(['Net Cash Flow', 'Outstanding Receivables', 'Cash flow', 'Overdue collections'])
        ->assertDontSee('Overdue jobs')->assertDontSee('Work queues')->assertDontSee('Proof queue');
});
