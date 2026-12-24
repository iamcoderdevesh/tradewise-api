<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Order extends Model
{
    protected $table = 'orders';

    protected $fillable = [
        'trading_account_id',
        'instrument_id',
        'side',
        'order_type',
        'quantity',
        'filled_quantity',
        'remaining_quantity',
        'average_price',
        'status',
        'rejection_reason',
        'idempotency_key',
        'request_payload_hash',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:10',
            'filled_quantity' => 'decimal:10',
            'remaining_quantity' => 'decimal:10',
            'average_price' => 'decimal:10',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
