<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JobOrderComponent extends Model
{
    protected $fillable = ['job_order_id', 'name', 'sort', 'inventory_item_id', 'flat_width', 'flat_height', 'pages', 'ups', 'net_sheets', 'waste_sheets', 'colors_front', 'colors_back', 'finishing_steps', 'plate_reference', 'dieline_id', 'remarks'];

    protected function casts(): array
    {
        return ['finishing_steps' => 'array', 'flat_width' => 'decimal:2', 'flat_height' => 'decimal:2'];
    }

    public function jobOrder(): BelongsTo
    {
        return $this->belongsTo(JobOrder::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class)->select(['inventory_items.id', 'inventory_items.name', 'inventory_items.category']);
    }

    public function dieline(): BelongsTo
    {
        return $this->belongsTo(Dieline::class);
    }
}
