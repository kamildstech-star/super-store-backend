<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PosStockMovement extends Model
{
    protected $fillable = [
        'product_id', 'supplier_id', 'order_id', 'refund_id', 'purchase_receipt_id', 'user_id', 'actor', 'supplier_name',
        'store_order_id', 'store_resolution_id', 'type', 'request_id', 'delta_milli', 'balance_milli', 'reason', 'cost_minor', 'stock_value_after_minor', 'cost_revision_after',
    ];

    protected $hidden = ['user_id', 'request_id', 'updated_at'];

    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(PosOrder::class);
    }

    protected function casts(): array
    {
        return ['delta_milli' => 'integer', 'balance_milli' => 'integer', 'cost_minor' => 'integer', 'stock_value_after_minor' => 'integer', 'cost_revision_after' => 'integer'];
    }
}
