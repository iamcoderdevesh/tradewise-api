<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProviderInstrumentMapping extends Model
{
    protected $table = 'provider_instrument_mappings';

    protected $fillable = [
        'instrument_id',
        'market_data_provider_id',
        'provider_symbol',
        'provider_exchange',
        'is_primary',
        'provider_status',
        'last_synced_at',
        'sync_status',
    ];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    public function instrument(): BelongsTo
    {
        return $this->belongsTo(Instrument::class);
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(MarketDataProvider::class, 'market_data_provider_id');
    }
}
