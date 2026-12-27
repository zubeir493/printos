<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class ProformaItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'proforma_id', 'cost_estimate_id', 'description', 'quantity', 'unit_price', 'total',
        'size', 'paper', 'deliverables', 'instructions',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $line): void {
            if (! $line->cost_estimate_id && (! $line->exists || $line->isDirty(['unit_price', 'quantity']))) {
                $line->total = round((float) $line->unit_price * (int) $line->quantity, 2);
            }
        });
    }

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'unit_price' => 'decimal:6', 'total' => 'decimal:2', 'paper' => 'array', 'deliverables' => 'array'];
    }

    public static function fromEstimate(CostEstimate $estimate): self
    {
        $quantity = (int) $estimate->quantity;
        $net = round((float) $estimate->total - (float) $estimate->tax_amount, 2);
        if ($quantity < 1 || $net < 0) {
            throw ValidationException::withMessages(['items' => 'Choose a valid estimate with a positive quantity.']);
        }

        return (new self([
            'cost_estimate_id' => $estimate->id, 'description' => $estimate->description ?: str($estimate->job_type)->headline()->value(),
            'quantity' => $quantity, 'unit_price' => round($net / $quantity, 6), 'total' => $net,
        ]))->setRelation('costEstimate', $estimate);
    }

    public function proforma(): BelongsTo
    {
        return $this->belongsTo(Proforma::class);
    }

    public function costEstimate(): BelongsTo
    {
        return $this->belongsTo(CostEstimate::class);
    }
}
