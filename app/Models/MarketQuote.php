<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketQuote extends Model
{
    protected $table = 'market_quotes';

    protected $fillable = [
        'instrument_id',
        'provider_code',
        'bid_price',
        'bid_quantity',
        'ask_price',
        'ask_quantity',
        'bid_ask_update_id',
        'bid_ask_receive_time',
        'bid_ask_source',
        'last_price',
        'last_quantity',
        'last_event_time',
        'last_trade_time',
        'last_trade_id',
        'last_receive_time',
        'last_source',
    ];

    protected function casts(): array
    {
        return [
            'bid_price' => 'decimal:10',
            'bid_quantity' => 'decimal:10',
            'ask_price' => 'decimal:10',
            'ask_quantity' => 'decimal:10',
            'bid_ask_update_id' => 'integer',
            'bid_ask_receive_time' => 'integer',
            'bid_ask_source' => 'string',
            'last_price' => 'decimal:10',
            'last_quantity' => 'decimal:10',
            'last_event_time' => 'integer',
            'last_trade_time' => 'integer',
            'last_trade_id' => 'integer',
            'last_receive_time' => 'integer',
            'last_source' => 'string',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }
}
