<?php

namespace App\Models;

use App\Services\PosOrderNumber;
use Illuminate\Database\Eloquent\Model;

class PosOrder extends Model
{
    protected $fillable = [
        'user_id', 'request_id', 'cashier', 'customer', 'customer_id', 'note', 'line_count', 'total_minor', 'lines',
    ];

    protected $hidden = ['gross_minor', 'costed_revenue_minor', 'cogs_minor', 'uncosted_lines', 'user_id', 'request_id', 'checkout_id', 'request_fingerprint', 'checkout_fingerprint', 'update_request_id', 'update_fingerprint', 'updated_at'];

    protected $appends = ['reference'];

    public function getReferenceAttribute(): string
    {
        return PosOrderNumber::reference($this->id, $this->daily_number);
    }

    protected function casts(): array
    {
        return ['gross_minor' => 'integer', 'costed_revenue_minor' => 'integer', 'cogs_minor' => 'integer', 'uncosted_lines' => 'integer', 'customer_id' => 'integer', 'daily_number' => 'integer', 'cash_received_minor' => 'integer', 'cash_paid_minor' => 'integer', 'credit_minor' => 'integer', 'line_count' => 'integer', 'total_minor' => 'integer', 'lines' => 'array', 'receipt_store' => 'array', 'finalized_at' => 'datetime'];
    }
}
