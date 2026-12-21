<?php

namespace App\Services;

use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\Setting;
use App\Services\JobOrders\JobSpecificationNormalizer;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class JobOrderPrintPdf
{
    public function download(JobOrder $jobOrder): Response
    {
        $pdf = Pdf::loadView('job-orders.print', [
            'jobOrderPrint' => $this->dataFor($jobOrder),
        ])
            ->setPaper('a4')
            ->setOption('defaultFont', 'Arial')
            ->setOption('fontDir', public_path('fonts'))
            ->setOption('fontCache', public_path('fonts'))
            ->setOption('isRemoteEnabled', false);

        return $pdf->download($this->filenameFor($jobOrder));
    }

    /**
     * @return array{
     *     job_order_number: string,
     *     created_at: string|null,
     *     submission_date: string|null,
     *     production_due_date: string|null,
     *     proof_due_date: string|null,
     *     uses_production_ticket: bool,
     *     internal: bool,
     *     due_date: string|null,
     *     app_name: string,
     *     company: array{name: string|null, phone: ?string, email: ?string, logo: ?string, logo_data_uri: ?string},
     *     client: array{name: string, phone: ?string, email: ?string, address: ?string},
     *     remarks: ?string,
     *     services: array<int, string>,
     *     tasks: array<int, array{name: string, quantity: int|float|null, size: ?string, instructions: ?string, materials: array<int, array{material_name: string, sku: ?string, unit: ?string, required_quantity: float, reserve_quantity: ?float}>}>
     * }
     */
    public function dataFor(JobOrder $jobOrder): array
    {
        $jobOrder->loadMissing([
            'partner',
            'materialRequests.inventoryItem',
        ]);

        $inventoryItems = $this->inventoryItemsForPaper($jobOrder);
        $companyInfo = Setting::getSettings()->getCompanyInfo();

        return [
            'job_order_number' => $jobOrder->job_order_number,
            'created_at' => $jobOrder->created_at?->format('Y-m-d'),
            'submission_date' => $jobOrder->submission_date?->format('Y-m-d'),
            'production_due_date' => $jobOrder->production_due_date?->format('Y-m-d'),
            'proof_due_date' => $jobOrder->proof_due_date?->format('Y-m-d'),
            'uses_production_ticket' => (bool) $jobOrder->uses_production_ticket,
            'internal' => $jobOrder->isInternal(),
            'due_date' => $jobOrder->due_date?->format('Y-m-d'),
            'app_name' => config('app.name', 'PrintOS'),
            'company' => [
                'name' => $companyInfo['name'] ?? null,
                'phone' => $companyInfo['phone'] ?? null,
                'email' => $companyInfo['email'] ?? null,
                'logo' => $companyInfo['logo'] ?? null,
                'logo_data_uri' => $companyInfo['logo_data_uri'] ?? null,
            ],
            'client' => [
                'name' => $jobOrder->partner?->name ?? 'Internal Job',
                'phone' => $jobOrder->partner?->phone,
                'email' => $jobOrder->partner?->email,
                'address' => $jobOrder->partner?->address,
            ],
            'remarks' => $jobOrder->remarks,
            'services' => $this->servicesFor($jobOrder),
            'tasks' => collect([$jobOrder])->map(fn ($task): array => [
                'name' => $task->name,
                'quantity' => $task->quantity,
                'size' => $task->size,
                'instructions' => $task->instructions,
                'materials' => $this->materialsFor($task, $inventoryItems),
            ])
                ->values()
                ->all(),
        ];
    }

    private function filenameFor(JobOrder $jobOrder): string
    {
        $jobOrderNumber = Str::of($jobOrder->job_order_number ?: "job-order-{$jobOrder->id}")
            ->replaceMatches('/[^A-Za-z0-9_-]+/', '-')
            ->trim('-')
            ->lower();

        return "job-order-{$jobOrderNumber}.pdf";
    }

    /**
     * @return array<int, string>
     */
    private function servicesFor(JobOrder $jobOrder): array
    {
        $lines = app(JobSpecificationNormalizer::class)->formatForPrint(
            (string) ($jobOrder->job_type ?? ''),
            is_array($jobOrder->services) ? $jobOrder->services : [],
        );
        $layout = $jobOrder->calculation_snapshot['layouts'][0] ?? [];
        if ($jobOrder->job_type === 'packages' && ($jobOrder->calculation_snapshot['layout_verified'] ?? true) && isset($layout['ups'], $layout['cuts_per_parent'])) {
            $lines[] = "Verified layout: {$layout['ups']} pieces per press sheet, {$layout['cuts_per_parent']} press sheets per parent.";
        }

        return $lines;
    }

    private function inventoryItemsForPaper(JobOrder $jobOrder): Collection
    {
        $inventoryItemIds = collect($jobOrder->paper ?? [])->pluck('inventory_item_id')
            ->filter()
            ->unique()
            ->values();

        if ($inventoryItemIds->isEmpty()) {
            return collect();
        }

        return InventoryItem::query()
            ->whereIn('id', $inventoryItemIds)
            ->get()
            ->keyBy('id');
    }

    /**
     * @return array<int, array{material_name: string, sku: ?string, unit: ?string, required_quantity: float, reserve_quantity: ?float}>
     */
    private function materialsFor($task, Collection $paperInventoryItems): array
    {
        $requestMaterials = $task->materialRequests
            ->map(fn ($request): array => [
                'material_name' => $request->inventoryItem?->name ?? 'Unknown material',
                'sku' => $request->inventoryItem?->sku,
                'unit' => $request->inventoryItem?->unit,
                'required_quantity' => (float) $request->required_quantity,
                'reserve_quantity' => null,
            ]);

        $paperMaterials = collect($task->paper ?? [])
            ->map(function (array $material) use ($paperInventoryItems): array {
                $inventoryItem = $paperInventoryItems->get($material['inventory_item_id'] ?? null);

                return [
                    'material_name' => $inventoryItem?->name ?? ($material['material_name'] ?? 'Unknown material'),
                    'sku' => $inventoryItem?->sku,
                    'unit' => $inventoryItem?->unit,
                    'required_quantity' => (float) ($material['required_quantity'] ?? 0),
                    'reserve_quantity' => isset($material['reserve_quantity']) ? (float) $material['reserve_quantity'] : null,
                ];
            });

        return $requestMaterials
            ->concat($paperMaterials)
            ->unique(fn (array $material): string => implode('|', [
                $material['material_name'],
                $material['sku'] ?? '',
                $material['required_quantity'],
                $material['reserve_quantity'] ?? '',
            ]))
            ->values()
            ->all();
    }
}
