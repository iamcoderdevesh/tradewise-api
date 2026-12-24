<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Market extends Model
{
    protected $table = 'markets';

    protected $fillable = [
        'exchange_id',
        'asset_class_id',
        'code',
        'name',
        'quote_freshness_threshold_seconds',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'quote_freshness_threshold_seconds' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function exchange(): BelongsTo
    {
        return $this->belongsTo(Exchange::class);
    }

    public function assetClass(): BelongsTo
    {
        return $this->belongsTo(AssetClass::class);
    }

    public function instruments(): HasMany
    {
        return $this->hasMany(Instrument::class);
    }
}
