<?php

namespace App\Services;

use App\Mail\InvoiceGenerated;
use App\Models\EmailLog;
use App\Models\Invoice;
use App\Models\JobOrder;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\Setting;
use App\Support\Money;
use App\Support\PrivateStorage;
use App\Support\RequiredStorage;
use App\Support\SequentialNumber;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdfDocument;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

class InvoiceGeneratorService
{
    /**
     * Generate invoice from SalesOrder
     */
    public function generateFromSalesOrder(SalesOrder $order, array $options = []): array
    {
        return $this->createOrderInvoice(
            orderType: 'sales_order',
            orderId: $order->id,
            lockOrder: fn (int $id): SalesOrder => SalesOrder::query()
                ->with(['salesOrderItems', 'payments', 'partner'])
                ->lockForUpdate()
                ->findOrFail($id),
            buildPayload: function (SalesOrder $lockedOrder) use ($options): array {
                $invoiceNumber = $this->generateInvoiceNumber('SALES');
                $settings = Setting::getSettings();

                $taxAmount = $this->decimal($lockedOrder->tax_amount);
                $subtotal = $this->decimal($lockedOrder->subtotal);
                $totalAmount = $this->decimal($lockedOrder->total);
                $balanceDue = $this->decimal($lockedOrder->balance);
                $taxCalculations = [
                    'total_tax' => (string) $taxAmount,
                    'breakdown' => $taxAmount->isPositive() ? ['VAT' => (string) $taxAmount] : [],
                ];

                $invoiceData = [
                    'invoice_number' => $invoiceNumber,
                    'invoice_date' => Carbon::now()->format('Y-m-d'),
                    'due_date' => $lockedOrder->due_date
                        ? $lockedOrder->due_date->format('Y-m-d')
                        : Carbon::now()->addDays($settings->invoice_due_days ?? 30)->format('Y-m-d'),
                    'order' => $lockedOrder,
                    'items' => $lockedOrder->salesOrderItems,
                    'payments' => $lockedOrder->payments,
                    'company_info' => $this->loadCompanyInformation(),
                    'tax_calculations' => $taxCalculations,
                    'subtotal' => (string) $subtotal,
                    'tax_amount' => (string) $taxAmount,
                    'total_amount' => (string) $totalAmount,
                    'balance_due' => (string) $balanceDue,
                    'status' => $this->getInvoiceStatus($lockedOrder),
                    'terms' => $settings->invoice_terms,
                    'currency_code' => Money::currencyCode(),
                    'currency_symbol' => Money::suffix(),
                    'options' => array_merge([
                        'show_tax_breakdown' => true,
                        'show_payment_status' => true,
                        'show_terms' => true,
                    ], $options),
                ];

                $filename = "invoice-{$invoiceNumber}.pdf";
                $path = "invoices/{$filename}";

                return [
                    'filename' => $filename,
                    'path' => $path,
                    'invoice_data' => $invoiceData,
                    'attributes' => [
                        'invoice_number' => $invoiceNumber,
                        'invoice_type' => 'sales',
                        'order_id' => $lockedOrder->id,
                        'order_type' => 'sales_order',
                        'partner_id' => $lockedOrder->partner_id,
                        'invoice_date' => Carbon::now(),
                        'due_date' => $lockedOrder->due_date ?: Carbon::now()->addDays(30),
                        'subtotal' => (string) $subtotal,
                        'tax_amount' => (string) $taxAmount,
                        'total_amount' => (string) $totalAmount,
                        'balance_due' => (string) $balanceDue,
                        'status' => $this->getInvoiceStatus($lockedOrder),
                        'filename' => $filename,
                        'file_path' => $path,
                        'tax_calculations' => $taxCalculations,
                        'options' => $options,
                    ],
                ];
            },
            view: 'invoices.sales-order',
        );
    }

    /**
     * Generate receipt from Payment
     */
    public function generateFromPayment(Payment $payment, array $options = []): array
    {
        $receiptNumber = $this->generateInvoiceNumber('RECEIPT');

        $receiptData = [
            'receipt_number' => $receiptNumber,
            'receipt_date' => $payment->payment_date->format('Y-m-d'),
            'payment' => $payment,
            'payable' => $payment->payable,
            'company_info' => $this->loadCompanyInformation(),
            'options' => array_merge([
                'show_payment_method' => true,
                'show_paid_document' => true,
            ], $options),
        ];

        $pdf = $this->buildPdf('invoices.payment-receipt', ['receipt_data' => $receiptData]);

        $filename = "receipt-{$receiptNumber}.pdf";
        $path = "receipts/{$filename}";

        RequiredStorage::put(PrivateStorage::diskName(), $path, $pdf->output());

        return [
            'filename' => $filename,
            'path' => $path,
            'receipt_data' => $receiptData,
            'pdf' => $pdf,
        ];
    }

    /**
     * Generate invoice from PurchaseOrder
     */
    public function generateFromPurchaseOrder(PurchaseOrder $order, array $options = []): array
    {
        return $this->createOrderInvoice(
            orderType: 'purchase_order',
            orderId: $order->id,
            lockOrder: fn (int $id): PurchaseOrder => PurchaseOrder::query()
                ->with(['purchaseOrderItems', 'payments', 'partner'])
                ->lockForUpdate()
                ->findOrFail($id),
            buildPayload: function (PurchaseOrder $lockedOrder) use ($options): array {
                $invoiceNumber = $this->generateInvoiceNumber('PURCHASE');
                $settings = Setting::getSettings();

                $taxAmount = $this->decimal($lockedOrder->short_close_tax ?? $lockedOrder->tax_amount);
                $subtotal = $this->decimal($lockedOrder->short_close_subtotal ?? $lockedOrder->subtotal);
                $totalAmount = $this->decimal($lockedOrder->payableTotal());
                $balanceDue = $this->decimal($lockedOrder->balance);
                $taxCalculations = [
                    'total_tax' => (string) $taxAmount,
                    'breakdown' => $taxAmount->isPositive() ? ['VAT' => (string) $taxAmount] : [],
                ];

                $invoiceData = [
                    'invoice_number' => $invoiceNumber,
                    'invoice_date' => Carbon::now()->format('Y-m-d'),
                    'due_date' => $lockedOrder->due_date
                        ? $lockedOrder->due_date->format('Y-m-d')
                        : Carbon::now()->addDays($settings->invoice_due_days ?? 30)->format('Y-m-d'),
                    'order' => $lockedOrder,
                    'items' => $lockedOrder->short_close_subtotal === null
                        ? $lockedOrder->purchaseOrderItems
                        : $lockedOrder->purchaseOrderItems->where('received_quantity', '>', 0)->map(function ($item) {
                            $line = clone $item;
                            $line->quantity = $item->received_quantity;
                            $line->total = (string) $this->decimal($line->quantity, 4)
                                ->multipliedBy($this->decimal($line->unit_price, 4))
                                ->toScale(2, RoundingMode::HALF_UP);

                            return $line;
                        }),
                    'payments' => $lockedOrder->payments,
                    'company_info' => $this->loadCompanyInformation(),
                    'tax_calculations' => $taxCalculations,
                    'subtotal' => (string) $subtotal,
                    'tax_amount' => (string) $taxAmount,
                    'total_amount' => (string) $totalAmount,
                    'balance_due' => (string) $balanceDue,
                    'status' => $this->getInvoiceStatus($lockedOrder),
                    'terms' => $settings->invoice_terms,
                    'currency_code' => Money::currencyCode(),
                    'currency_symbol' => Money::suffix(),
                    'options' => array_merge([
                        'show_tax_breakdown' => true,
                        'show_payment_status' => true,
                        'show_terms' => true,
                    ], $options),
                ];

                $filename = "purchase-invoice-{$invoiceNumber}.pdf";
                $path = "invoices/{$filename}";

                return [
                    'filename' => $filename,
                    'path' => $path,
                    'invoice_data' => $invoiceData,
                    'attributes' => [
                        'invoice_number' => $invoiceNumber,
                        'invoice_type' => 'purchase',
                        'order_id' => $lockedOrder->id,
                        'order_type' => 'purchase_order',
                        'partner_id' => $lockedOrder->partner_id,
                        'invoice_date' => Carbon::now(),
                        'due_date' => $lockedOrder->due_date ?: Carbon::now()->addDays(30),
                        'subtotal' => (string) $subtotal,
                        'tax_amount' => (string) $taxAmount,
                        'total_amount' => (string) $totalAmount,
                        'balance_due' => (string) $balanceDue,
                        'status' => $this->getInvoiceStatus($lockedOrder),
                        'filename' => $filename,
                        'file_path' => $path,
                        'tax_calculations' => $taxCalculations,
                        'options' => $options,
                    ],
                ];
            },
            view: 'invoices.purchase-order',
        );
    }

    /**
     * Generate invoice from JobOrder
     */
    public function generateFromJobOrder(JobOrder $order, array $options = []): array
    {
        if ($order->isInternal()) {
            throw ValidationException::withMessages(['order' => 'Customer invoices are only generated for client jobs.']);
        }

        return $this->createOrderInvoice(
            orderType: 'job_order',
            orderId: $order->id,
            lockOrder: function (int $id): JobOrder {
                $lockedOrder = JobOrder::query()
                    ->with(['payments', 'partner'])
                    ->lockForUpdate()
                    ->findOrFail($id);

                if ($lockedOrder->isInternal()) {
                    throw ValidationException::withMessages(['order' => 'Customer invoices are only generated for client jobs.']);
                }

                return $lockedOrder;
            },
            buildPayload: function (JobOrder $lockedOrder) use ($options): array {
                $invoiceNumber = $this->generateInvoiceNumber('SERVICE');
                $settings = Setting::getSettings();

                $items = collect([$lockedOrder])->map(function (JobOrder $task) use ($lockedOrder): array {
                    $taskCost = $this->decimal($task->subtotal);
                    $quantity = max(1, (int) $task->quantity);
                    $unitPrice = $taskCost->dividedBy($quantity, 2, RoundingMode::HALF_UP);

                    return [
                        'job_order_number' => $lockedOrder->job_order_number,
                        'service_name' => $task->name,
                        'quantity' => $task->quantity ?: 1,
                        'unit_price' => (string) $unitPrice,
                        'total' => (string) $taskCost,
                    ];
                })->all();

                $actualSubtotal = $this->decimal($lockedOrder->subtotal);
                $taxAmount = $this->decimal($lockedOrder->tax_amount);
                $invoiceTotal = $this->decimal($lockedOrder->total);
                $paidAmount = $this->decimal($lockedOrder->paid_amount);
                $balanceDue = $invoiceTotal->minus($paidAmount)->toScale(2, RoundingMode::HALF_UP);
                if ($balanceDue->isNegative()) {
                    $balanceDue = BigDecimal::zero()->toScale(2, RoundingMode::HALF_UP);
                }

                $taxCalculations = [
                    'total_tax' => (string) $taxAmount,
                    'breakdown' => $taxAmount->isPositive() ? ['VAT' => (string) $taxAmount] : [],
                ];

                $invoiceData = [
                    'invoice_number' => $invoiceNumber,
                    'invoice_date' => Carbon::now()->format('Y-m-d'),
                    'due_date' => $lockedOrder->due_date
                        ? $lockedOrder->due_date->format('Y-m-d')
                        : Carbon::now()->addDays($settings->invoice_due_days ?? 15)->format('Y-m-d'),
                    'order' => $lockedOrder,
                    'items' => $items,
                    'payments' => $lockedOrder->payments,
                    'company_info' => $this->loadCompanyInformation(),
                    'customer_info' => [
                        'name' => $lockedOrder->partner?->name ?? 'Internal Job',
                        'address' => $lockedOrder->partner?->address ?? '',
                        'phone' => $lockedOrder->partner?->phone ?? '',
                        'email' => $lockedOrder->partner?->email ?? '',
                    ],
                    'tax_calculations' => $taxCalculations,
                    'subtotal' => (string) $actualSubtotal,
                    'tax_amount' => (string) $taxAmount,
                    'total_amount' => (string) $invoiceTotal,
                    'balance_due' => (string) $balanceDue,
                    'status' => $this->getInvoiceStatus($lockedOrder),
                    'notes' => $lockedOrder->remarks ?? null,
                    'terms' => $settings->invoice_terms,
                    'currency_code' => Money::currencyCode(),
                    'currency_symbol' => Money::suffix(),
                    'options' => array_merge([
                        'show_service_details' => true,
                        'show_tax_breakdown' => true,
                    ], $options),
                ];

                $filename = "service-invoice-{$invoiceNumber}.pdf";
                $path = "invoices/{$filename}";

                return [
                    'filename' => $filename,
                    'path' => $path,
                    'invoice_data' => $invoiceData,
                    'attributes' => [
                        'invoice_number' => $invoiceNumber,
                        'invoice_type' => 'service',
                        'order_id' => $lockedOrder->id,
                        'order_type' => 'job_order',
                        'partner_id' => $lockedOrder->partner_id,
                        'invoice_date' => Carbon::now(),
                        'due_date' => $lockedOrder->due_date ?: Carbon::now()->addDays($settings->invoice_due_days ?? 15),
                        'subtotal' => (string) $actualSubtotal,
                        'tax_amount' => (string) $taxAmount,
                        'total_amount' => (string) $invoiceTotal,
                        'balance_due' => (string) $balanceDue,
                        'status' => $this->getInvoiceStatus($lockedOrder),
                        'filename' => $filename,
                        'file_path' => $path,
                        'tax_calculations' => $taxCalculations,
                        'options' => $options,
                    ],
                ];
            },
            view: 'invoices.job-order',
        );
    }

    /**
     * Generate batch invoice for multiple orders
     */
    public function generateBatchInvoice(array $orders, array $options = []): array
    {
        $invoiceNumber = $this->generateInvoiceNumber('BATCH');
        $settings = Setting::getSettings();

        $allItems = collect();
        $totalSubtotal = BigDecimal::zero()->toScale(2, RoundingMode::HALF_UP);
        $totalTax = BigDecimal::zero()->toScale(2, RoundingMode::HALF_UP);
        $breakdown = [];

        foreach ($orders as $order) {
            $allItems = $allItems->merge($order->salesOrderItems);
            $totalSubtotal = $totalSubtotal->plus($this->decimal($order->subtotal))->toScale(2, RoundingMode::HALF_UP);

            $orderTaxes = $this->calculateTaxes($order->salesOrderItems);
            $totalTax = $totalTax->plus($this->decimal($orderTaxes['total_tax']))->toScale(2, RoundingMode::HALF_UP);

            foreach ($orderTaxes['breakdown'] as $type => $amount) {
                $existingTypeTax = $this->decimal($breakdown[$type] ?? '0.00');
                $breakdown[$type] = (string) $existingTypeTax->plus($this->decimal($amount))->toScale(2, RoundingMode::HALF_UP);
            }
        }

        $taxCalculations = [
            'total_tax' => (string) $totalTax,
            'breakdown' => $breakdown,
        ];
        $grandTotal = $totalSubtotal->plus($totalTax)->toScale(2, RoundingMode::HALF_UP);

        $invoiceData = [
            'invoice_number' => $invoiceNumber,
            'invoice_date' => Carbon::now()->format('Y-m-d'),
            'due_date' => Carbon::now()->addDays($settings->invoice_due_days ?? 30)->format('Y-m-d'),
            'orders' => $orders,
            'items' => $allItems,
            'company_info' => $this->loadCompanyInformation(),
            'tax_calculations' => $taxCalculations,
            'subtotal' => (string) $totalSubtotal,
            'tax_amount' => (string) $totalTax,
            'total_amount' => (string) $grandTotal,
            'terms' => $settings->invoice_terms,
            'currency_code' => Money::currencyCode(),
            'currency_symbol' => Money::suffix(),
            'options' => array_merge([
                'show_order_breakdown' => true,
                'show_tax_breakdown' => true,
            ], $options),
        ];

        $pdf = $this->buildPdf('invoices.batch', $invoiceData);

        $filename = "batch-invoice-{$invoiceNumber}.pdf";
        $path = "invoices/{$filename}";

        RequiredStorage::put(PrivateStorage::diskName(), $path, $pdf->output());

        return [
            'filename' => $filename,
            'path' => $path,
            'invoice_data' => $invoiceData,
            'pdf' => $pdf,
        ];
    }

    /**
     * Send invoice via email
     */
    public function sendInvoiceEmail(array $invoiceData, string $recipientEmail, array $options = []): bool
    {
        try {
            Mail::to($recipientEmail)
                ->send(new InvoiceGenerated($invoiceData, $options));

            $invoiceNumber = $invoiceData['invoice_data']['invoice_number']
                ?? $invoiceData['receipt_data']['receipt_number']
                ?? 'Document';
            $subjectPrefix = $options['subject_prefix'] ?? 'Document';

            EmailLog::create([
                'recipient_email' => $recipientEmail,
                'subject' => "{$subjectPrefix} #{$invoiceNumber}",
                'message' => $invoiceData['invoice_data']['message'] ?? null,
                'sent_by' => Auth::id(),
                'sent_at' => now(),
            ]);

            Log::info('Invoice email sent successfully', [
                'invoice_number' => $invoiceNumber,
                'recipient' => $recipientEmail,
            ]);

            return true;
        } catch (Throwable $e) {
            Log::error('Failed to send invoice', [
                'invoice_number' => $invoiceData['invoice_data']['invoice_number'] ?? 'Unknown',
                'recipient' => $recipientEmail,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Calculate taxes for items
     */
    private function calculateTaxes($items): array
    {
        $taxBreakdown = [];
        $totalTax = 0;

        if (empty($items)) {
            return [
                'total_tax' => 0,
                'breakdown' => $taxBreakdown,
            ];
        }

        $totalTax = BigDecimal::zero()->toScale(2, RoundingMode::HALF_UP);
        $taxBreakdown = [];

        foreach ($items as $item) {
            $itemTax = $this->calculateItemTax($item);
            $totalTax = $totalTax->plus($this->decimal($itemTax['tax_amount']))->toScale(2, RoundingMode::HALF_UP);

            foreach ($itemTax['breakdown'] as $type => $amount) {
                $existingTypeTax = $this->decimal($taxBreakdown[$type] ?? '0.00');
                $taxBreakdown[$type] = (string) $existingTypeTax->plus($this->decimal($amount))->toScale(2, RoundingMode::HALF_UP);
            }
        }

        return [
            'total_tax' => (string) $totalTax,
            'breakdown' => $taxBreakdown,
        ];
    }

    /**
     * Calculate taxes for service items
     */
    private function calculateServiceTaxes($order): array
    {
        // Similar to calculateTaxes but for service-specific tax rules
        return $this->calculateTaxes(collect([$order]));
    }

    /**
     * Calculate tax for individual item
     */
    private function calculateItemTax($item): array
    {
        $taxAmount = BigDecimal::zero()->toScale(2, RoundingMode::HALF_UP);
        $breakdown = [];

        // Use the item's total directly if available, otherwise calculate from quantity * unit_price
        $itemTotalValue = $item->total ?? $item['total'] ?? null;
        if ($itemTotalValue === null) {
            $quantity = $this->decimal($item->quantity ?? ($item['quantity'] ?? 1), 4);
            $unitPrice = $this->decimal($item->unit_price ?? $item['unit_price'] ?? $item->task_cost ?? 0, 4);
            $itemTotal = $quantity->multipliedBy($unitPrice)->toScale(2, RoundingMode::HALF_UP);
        } else {
            $itemTotal = $this->decimal($itemTotalValue);
        }

        foreach ($this->loadTaxConfiguration() as $taxType => $rate) {
            if ($this->isTaxApplicable($item, $taxType)) {
                $tax = $itemTotal->multipliedBy($this->decimal($rate, 6))->toScale(2, RoundingMode::HALF_UP);
                $taxAmount = $taxAmount->plus($tax)->toScale(2, RoundingMode::HALF_UP);
                $breakdown[$taxType] = (string) $tax;
            }
        }

        return [
            'tax_amount' => (string) $taxAmount,
            'breakdown' => $breakdown,
        ];
    }

    /**
     * Check if tax is applicable to item
     */
    private function isTaxApplicable($item, string $taxType): bool
    {
        // Implement tax applicability rules
        // For now, apply VAT to all items
        return $taxType === 'VAT';
    }

    /**
     * Generate unique invoice number
     */
    private function generateInvoiceNumber(string $type): string
    {
        $settings = Setting::getSettings();
        $year = Carbon::now()->format('Y');

        $prefix = match ($type) {
            'SALES' => $settings->invoice_prefix ?? 'INV',
            'PURCHASE' => $settings->invoice_prefix ?? 'INV',
            'SERVICE' => $settings->invoice_prefix ?? 'INV',
            'RECEIPT' => $settings->receipt_prefix ?? 'RCP',
            'BATCH' => 'BATCH',
            default => $settings->invoice_prefix ?? 'INV',
        };

        $sequence = $this->getNextSequence($prefix, $year);

        return "{$prefix}-{$year}-".str_pad($sequence, 6, '0', STR_PAD_LEFT);
    }

    /**
     * Get next sequence number for invoice numbering.
     *
     * Uses a DB advisory lock so concurrent requests cannot generate the same
     * sequence number. The lock key is scoped to prefix+year so different
     * invoice types don't block each other.
     */
    private function getNextSequence(string $prefix, string $year): int
    {
        // Validate inputs to prevent SQL injection
        if (! preg_match('/^[a-zA-Z0-9_-]+$/', $prefix) || ! preg_match('/^\d{4}$/', $year)) {
            throw new \InvalidArgumentException('Invalid prefix or year format');
        }

        $number = SequentialNumber::next(
            lockName: "invoices:{$prefix}:{$year}",
            modelClass: Invoice::class,
            column: 'invoice_number',
            prefix: "{$prefix}-{$year}-",
            padding: 6,
            likePattern: "{$prefix}-{$year}-%",
        );

        return (int) str($number)->afterLast('-')->value();
    }

    /**
     * Get invoice status based on order/payment status
     */
    public function getInvoiceStatus($order): string
    {
        if ($order->balance <= 0) {
            return 'paid';
        } elseif ($order->paid_amount > 0) {
            return 'partial';
        } else {
            return 'unpaid';
        }
    }

    /**
     * Load tax configuration from database settings
     */
    private function loadTaxConfiguration(): array
    {
        $settings = Setting::getSettings();

        return $settings->getTaxConfiguration();
    }

    /**
     * Load company information from database settings
     */
    private function loadCompanyInformation(): array
    {
        $settings = Setting::getSettings();

        return $settings->getCompanyInfo();
    }

    /**
     * Get stored invoice path
     */
    public function getInvoicePath(string $filename, ?string $filePath = null): ?string
    {
        return $this->getInvoiceDownloadUrl($filePath, $filename);
    }

    public function getInvoiceDownloadUrl(?string $filePath, ?string $filename = null): ?string
    {
        $path = filled($filePath) ? $filePath : (filled($filename) ? "invoices/{$filename}" : null);

        return PrivateStorage::downloadUrl($path, now()->addMinutes(60));
    }

    public function generateManualInvoicePdf(Invoice $invoice): bool
    {
        $invoice->loadMissing('partner');

        $taxAmount = $this->decimal($invoice->tax_amount);
        $subtotal = $this->decimal($invoice->subtotal);
        $totalAmount = $this->decimal($invoice->total_amount);
        $balanceDue = $this->decimal($invoice->balance_due);
        $paidAmount = $totalAmount->minus($balanceDue)->toScale(2, RoundingMode::HALF_UP);
        if ($paidAmount->isNegative()) {
            $paidAmount = BigDecimal::zero()->toScale(2, RoundingMode::HALF_UP);
        }

        $taxCalculations = $invoice->tax_calculations ?? [
            'total_tax' => (string) $taxAmount,
            'breakdown' => $taxAmount->isPositive() ? ['VAT' => (string) $taxAmount] : [],
        ];

        $invoiceData = [
            'invoice_number' => $invoice->invoice_number,
            'invoice_date' => $invoice->invoice_date?->format('Y-m-d'),
            'due_date' => $invoice->due_date?->format('Y-m-d'),
            'order' => (object) [
                'partner' => $invoice->partner,
                'paid_amount' => (string) $paidAmount,
            ],
            'items' => collect(),
            'payments' => collect(),
            'company_info' => $this->loadCompanyInformation(),
            'tax_calculations' => $taxCalculations,
            'subtotal' => (string) $subtotal,
            'tax_amount' => (string) $taxAmount,
            'total_amount' => (string) $totalAmount,
            'balance_due' => (string) $balanceDue,
            'status' => $invoice->status,
            'terms' => Setting::getSettings()->invoice_terms,
            'currency_code' => Money::currencyCode(),
            'currency_symbol' => Money::suffix(),
            'options' => array_merge([
                'show_tax_breakdown' => true,
                'show_payment_status' => true,
                'show_terms' => true,
            ], $invoice->options ?? []),
        ];

        $pdf = $this->buildPdf('invoices.sales-order', ['invoiceData' => $invoiceData]);

        $path = $invoice->file_path ?: "invoices/{$invoice->filename}";

        return RequiredStorage::put(PrivateStorage::diskName(), $path, $pdf->output());
    }

    /**
     * Regenerate PDF for an existing invoice
     */
    public function regeneratePdf(Invoice $invoice): bool
    {
        $order = $invoice->order;
        if (! $order) {
            return false;
        }

        $invoiceData = $this->prepareInvoiceData($invoice, $order);
        $view = $this->getInvoiceView($invoice->order_type);

        $pdf = $this->buildPdf($view, ['invoiceData' => $invoiceData]);

        return RequiredStorage::put(PrivateStorage::diskName(), $invoice->file_path, $pdf->output());
    }

    /**
     * Prepare invoice data for view
     */
    private function prepareInvoiceData(Invoice $invoice, $order): array
    {
        $items = [];
        if ($invoice->order_type === 'sales_order') {
            $items = $order->salesOrderItems;
        } elseif ($invoice->order_type === 'job_order') {
            $items = collect([$order])->map(function ($task) use ($order): array {
                $taskCost = $this->decimal($task->subtotal);
                $quantity = max(1, (int) $task->quantity);
                $unitPrice = $taskCost->dividedBy($quantity, 2, RoundingMode::HALF_UP);

                return [
                    'job_order_number' => $order->job_order_number,
                    'service_name' => $task->name,
                    'quantity' => $task->quantity ?: 1,
                    'unit_price' => (string) $unitPrice,
                    'total' => (string) $taskCost,
                ];
            });
        }

        return [
            'invoice_number' => $invoice->invoice_number,
            'invoice_date' => $invoice->invoice_date->format('Y-m-d'),
            'due_date' => $invoice->due_date->format('Y-m-d'),
            'order' => $order,
            'items' => $items,
            'payments' => $order->payments,
            'company_info' => $this->loadCompanyInformation(),
            'tax_calculations' => $invoice->tax_calculations,
            'subtotal' => $invoice->subtotal,
            'tax_amount' => $invoice->tax_amount,
            'total_amount' => $invoice->total_amount,
            'balance_due' => $order->balance,
            'status' => $this->getInvoiceStatus($order),
            'notes' => $order->remarks ?? null,
            'options' => array_merge([
                'show_tax_breakdown' => true,
                'show_payment_status' => true,
                'show_terms' => true,
            ], $invoice->options ?? []),
        ];
    }

    /**
     * Get invoice view based on order type
     */
    private function getInvoiceView(string $orderType): string
    {
        return match ($orderType) {
            'sales_order' => 'invoices.sales-order',
            'purchase_order' => 'invoices.purchase-order',
            'job_order' => 'invoices.job-order',
            default => 'invoices.sales-order',
        };
    }

    /**
     * Delete stored invoice
     */
    public function deleteInvoice(string $filename): bool
    {
        return Storage::disk(PrivateStorage::diskName())->delete("invoices/{$filename}");
    }

    /**
     * Atomically lock parent order, enforce idempotency, create the invoice row, and store the PDF post-commit.
     *
     * @param  callable(int): mixed  $lockOrder
     * @param  callable(mixed): array{filename: string, path: string, invoice_data: array<string, mixed>, attributes: array<string, mixed>}  $buildPayload
     * @return array<string, mixed>
     */
    private function createOrderInvoice(
        string $orderType,
        int $orderId,
        callable $lockOrder,
        callable $buildPayload,
        string $view,
    ): array {
        $initialTransactionLevel = DB::transactionLevel();
        $deferStorageToOuterCommit = app()->runningUnitTests()
            ? $initialTransactionLevel > 1
            : $initialTransactionLevel > 0;

        $result = DB::transaction(function () use (
            $orderType,
            $orderId,
            $lockOrder,
            $buildPayload,
            $view,
            $deferStorageToOuterCommit,
        ): array {
            $lockedOrder = $lockOrder($orderId);

            $existing = Invoice::where('order_id', $lockedOrder->id)
                ->where('order_type', $orderType)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return [
                    'existing' => $existing,
                    'invoice' => $existing,
                    'payload' => null,
                ];
            }

            $payload = $buildPayload($lockedOrder);
            $invoice = Invoice::create($payload['attributes']);

            if ($deferStorageToOuterCommit) {
                DB::afterCommit(function () use ($view, $payload): void {
                    $pdf = $this->buildPdf($view, ['invoiceData' => $payload['invoice_data']]);
                    RequiredStorage::put(PrivateStorage::diskName(), $payload['path'], $pdf->output());
                });
            }

            return [
                'existing' => null,
                'invoice' => $invoice,
                'payload' => $payload,
            ];
        }, attempts: 3);

        if ($result['existing'] instanceof Invoice) {
            return [
                'filename' => $result['existing']->filename,
                'path' => $result['existing']->file_path,
                'invoice_data' => [],
                'pdf' => null,
                'invoice' => $result['existing'],
            ];
        }

        /** @var Invoice $invoice */
        $invoice = $result['invoice'];
        /** @var array{filename: string, path: string, invoice_data: array<string, mixed>} $payload */
        $payload = $result['payload'];
        $pdf = null;

        if (! $deferStorageToOuterCommit) {
            try {
                $pdf = $this->buildPdf($view, ['invoiceData' => $payload['invoice_data']]);
                RequiredStorage::put(PrivateStorage::diskName(), $payload['path'], $pdf->output());
            } catch (Throwable $exception) {
                $invoice->forceDelete();

                throw $exception;
            }
        }

        return [
            'filename' => $payload['filename'],
            'path' => $payload['path'],
            'invoice_data' => $payload['invoice_data'],
            'pdf' => $pdf,
            'invoice' => $invoice,
        ];
    }

    private function buildPdf(string $view, array $data): DomPdfDocument
    {
        return Pdf::loadView($view, $data)
            ->setPaper('a4')
            ->setOption('defaultFont', 'Arial')
            ->setOption('fontDir', public_path('fonts'))
            ->setOption('fontCache', public_path('fonts'))
            ->setOption('isRemoteEnabled', false);
    }

    private function decimal(int|float|string|BigDecimal|null $value, int $scale = 2): BigDecimal
    {
        if ($value instanceof BigDecimal) {
            return $value->toScale($scale, RoundingMode::HALF_UP);
        }

        if ($value === null || $value === '') {
            return BigDecimal::zero()->toScale($scale, RoundingMode::HALF_UP);
        }

        return BigDecimal::of((string) $value)->toScale($scale, RoundingMode::HALF_UP);
    }
}
