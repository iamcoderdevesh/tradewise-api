<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Trade extends Model
{
    protected $table = 'trades';

    protected $fillable = [
        'order_id',
        'trading_account_id',
        'instrument_id',
        'side',
        'quantity',
        'price',
        'value',
        'fees',
        'quote_source',
        'quote_timestamp',
        'execution_timestamp',
        'configuration_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:10',
            'price' => 'decimal:10',
            'value' => 'decimal:10',
            'fees' => 'decimal:10',
            'quote_timestamp' => 'datetime',
            'execution_timestamp' => 'datetime',
            'configuration_snapshot' => 'array',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
