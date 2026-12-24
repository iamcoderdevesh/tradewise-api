<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Instrument extends Model
{
    protected $table = 'instruments';

    protected $fillable = [
        'market_id',
        'symbol',
        'display_name',
        'base_currency',
        'quote_currency',
        'price_precision',
        'quantity_precision',
        'tick_size',
        'quantity_step',
        'min_order_quantity',
        'min_order_notional',
        'lot_size',
        'status',
        'is_tradable',
        'market_min_qty',
        'market_max_qty',
        'market_step_size',
    ];

    protected function casts(): array
    {
        return [
            'price_precision' => 'integer',
            'quantity_precision' => 'integer',
            'tick_size' => 'decimal:10',
            'quantity_step' => 'decimal:10',
            'min_order_quantity' => 'decimal:10',
            'min_order_notional' => 'decimal:10',
            'lot_size' => 'decimal:10',
            'market_min_qty' => 'decimal:10',
            'market_max_qty' => 'decimal:10',
            'market_step_size' => 'decimal:10',
            'is_tradable' => 'boolean',
        ];
    }

    public function market(): BelongsTo
    {
        return $this->belongsTo(Market::class);
    }

    public function exchange(): BelongsTo
    {
        return $this->belongsTo(Exchange::class, 'market_id', 'id')->via('market');
    }

    public function assetClass(): BelongsTo
    {
        return $this->belongsTo(AssetClass::class, 'market_id', 'id')->via('market');
    }

    public function providerMappings(): HasMany
    {
        return $this->hasMany(ProviderInstrumentMapping::class);
    }

    public function trades(): HasMany
    {
        return $this->hasMany(Trade::class);
    }

    public function positions(): HasMany
    {
        return $this->hasMany(Position::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function getPrimaryMapping(): ?ProviderInstrumentMapping
    {
        return $this->providerMappings()->where('is_primary', true)->first();
    }

    /**
     * Get the Binance provider mapping.
     */
    public function getBinanceMapping(): ?ProviderInstrumentMapping
    {
        return $this->providerMappings()
            ->whereHas('provider', fn ($q) => $q->where('code', 'binance'))
            ->first();
    }
}
