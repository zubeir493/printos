<?php

namespace App\Services;

use App\Models\JobOrder;
use App\Models\JobOrderComponent;
use Barryvdh\DomPDF\Facade\Pdf;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class JobOrderPrintPdf
{
    public function download(JobOrder $jobOrder): Response
    {
        return Pdf::loadView('job-orders.print', ['ticket' => $this->dataFor($jobOrder)])
            ->setPaper('a5')->setOption('isRemoteEnabled', false)
            ->download('job-ticket-'.Str::slug($jobOrder->job_order_number).'.pdf');
    }

    /** @return array<string,mixed> */
    public function dataFor(JobOrder $job): array
    {
        $job->load('partner:id,name');
        $qr = new QRCode(new QROptions(['outputType' => QRCode::OUTPUT_IMAGE_PNG, 'outputBase64' => true, 'scale' => 5]));

        return [
            'number' => $job->job_order_number,
            'due' => ($job->production_due_date ?? $job->due_date)?->format('d M Y'),
            'priority' => ucfirst($job->priority ?? 'normal'),
            'customer' => $job->partner?->name ?? 'Internal',
            'code' => $job->partner_id,
            'quantity' => $job->quantity,
            'name' => $job->name,
            'size' => $job->size,
            'qr' => $qr->render($job->job_order_number),
            'finishing' => implode(' · ', array_filter($job->finishing_summary ?? [], 'is_string')),
            'components' => self::componentRows($job),
        ];
    }

    /** @return list<array<string, string|int|null>> */
    public static function componentRows(JobOrder $job): array
    {
        $job->loadMissing(['components.inventoryItem:id,name', 'components.dieline:id,name']);

        return $job->components->map(fn (JobOrderComponent $part): array => [
            'name' => $part->name,
            'stock' => $part->inventoryItem?->name,
            'size' => $part->flat_width && $part->flat_height ? $part->flat_width.' × '.$part->flat_height.' mm' : null,
            'ups' => $part->ups,
            'pages' => $part->pages,
            'sheets' => $part->net_sheets.' + '.$part->waste_sheets,
            'colors' => $part->colors_front.'/'.$part->colors_back,
            'finishing' => implode(', ', array_filter($part->finishing_steps ?? [], 'is_string')),
            'tooling' => implode(' / ', array_filter([$part->plate_reference, $part->dieline?->name])),
        ])->all();
    }
}
