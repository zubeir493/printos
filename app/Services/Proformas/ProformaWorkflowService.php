<?php

namespace App\Services\Proformas;

use App\Models\CostEstimate;
use App\Models\JobOrder;
use App\Models\Partner;
use App\Models\Proforma;
use App\Models\ProformaItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Services\Costing\CostEstimateService;
use App\Services\JobOrders\CreateJobTicket;
use App\Services\JobOrders\TicketSpecification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProformaWorkflowService
{
    public function __construct(private CreateJobTicket $tickets, private TicketSpecification $specifications) {}

    /** @return Collection<int, JobOrder> */
    public function createJobOrders(Proforma $proforma): Collection
    {
        return $this->convert($proforma)->jobOrders()->orderBy('id')->get();
    }

    public function convert(Proforma $proforma): SalesOrder
    {
        return DB::transaction(function () use ($proforma): SalesOrder {
            $quote = Proforma::query()->lockForUpdate()->findOrFail($proforma->id);
            if ($existing = $quote->salesOrder()->first()) {
                return $existing;
            }
            if (! $quote->canCreateJobOrder() || ! $quote->partner_id) {
                throw ValidationException::withMessages(['proforma' => 'Choose an open, valid quotation with a customer.']);
            }
            $items = $quote->items()->with('costEstimate')->lockForUpdate()->get();
            $order = $this->post($items, $quote->partner_id, $quote);
            $quote->update(['status' => 'accepted', 'approved_at' => now(), 'approved_by' => auth()->id()]);

            return $order;
        }, attempts: 3);
    }

    public function confirm(CostEstimate $estimate): SalesOrder
    {
        return DB::transaction(function () use ($estimate): SalesOrder {
            $locked = CostEstimate::query()->lockForUpdate()->findOrFail($estimate->id);
            if ($existing = SalesOrderItem::where('cost_estimate_id', $locked->id)->first()) {
                return $existing->salesOrder;
            }
            if ($locked->proformaItem()->exists()) {
                throw ValidationException::withMessages(['estimate' => 'Convert the quotation already issued for this estimate.']);
            }
            $estimate = app(CostEstimateService::class)->finalize($locked);
            if (blank($estimate->partner_id)) {
                $estimate->update(['partner_id' => Partner::firstOrCreate(['is_customer' => true, 'name' => 'Walk-In Customer'])->id]);
            }
            if ($estimate->status !== 'finalized') {
                throw ValidationException::withMessages(['partner_id' => 'Choose an available estimate before confirming.']);
            }
            $line = ProformaItem::fromEstimate($estimate);
            $order = $this->post(new Collection([$line]), $estimate->partner_id);
            $estimate->update(['status' => 'converted']);

            return $order;
        }, attempts: 3);
    }

    /** @param Collection<int, ProformaItem> $items */
    private function post(Collection $items, int $partnerId, ?Proforma $quote = null): SalesOrder
    {
        $subtotal = $items->sum(fn (ProformaItem $line): int => (int) round((float) $line->total * 100));
        $tax = (int) round((float) ($quote?->tax_amount ?? $items->first()?->costEstimate?->tax_amount) * 100);
        if ($items->isEmpty() || $subtotal < 0 || $tax < 0 || ($subtotal === 0 && $tax !== 0) || ($quote && (
            (int) round((float) $quote->subtotal * 100) !== $subtotal || (int) round((float) $quote->total * 100) !== $subtotal + $tax))) {
            throw ValidationException::withMessages(['items' => 'Review the quotation lines, VAT and grand total before converting.']);
        }
        $order = SalesOrder::create([
            'partner_id' => $partnerId, 'proforma_id' => $quote?->id, 'order_date' => today(),
            'payment_mode' => 'credit', 'status' => 'draft', 'warehouse_id' => null,
            'vat_rate' => $quote?->vat_rate ?? $items->first()->costEstimate->vat_rate,
            'promised_delivery_date' => $items->pluck('costEstimate.deadline')->filter()->min(),
        ]);
        foreach ($items as $line) {
            if ($line->quantity < 1 || blank($line->description) || (float) $line->total < 0 || (float) $line->unit_price < 0) {
                throw ValidationException::withMessages(['items' => 'Each line needs a description, positive quantity and nonnegative amount.']);
            }
            $spec = $this->specifications->forLine($line, $quote?->job_type ?? $line->costEstimate->job_type);
            $item = $order->salesOrderItems()->create([
                'proforma_item_id' => $line->id, 'cost_estimate_id' => $line->cost_estimate_id,
                'description' => $line->description, 'quantity' => $line->quantity, 'unit_price' => $line->unit_price,
            ]);
            if ((int) round((float) $item->total * 100) !== (int) round((float) $line->total * 100)) {
                throw ValidationException::withMessages(['items' => 'The accepted line total must match the order.']);
            }
            $this->tickets->handle($item, $spec);
        }
        $order->refresh()->update(['subtotal' => $subtotal / 100, 'tax_amount' => $tax / 100, 'total' => ($subtotal + $tax) / 100, 'status' => 'confirmed']);

        return $order->refresh();
    }
}
