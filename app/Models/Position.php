<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Position extends Model
{
    protected $table = 'positions';
    public $timestamps = false;

    protected $fillable = [
        'trading_account_id',
        'instrument_id',
        'net_quantity',
        'average_entry_price',
        'realized_pnl',
        'unrealized_pnl',
        'last_price',
        'last_price_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'net_quantity' => 'decimal:10',
            'average_entry_price' => 'decimal:10',
            'realized_pnl' => 'decimal:10',
            'unrealized_pnl' => 'decimal:10',
            'last_price' => 'decimal:10',
            'last_price_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
