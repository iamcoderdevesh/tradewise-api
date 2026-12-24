<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketDataProvider extends Model
{
    protected $table = 'market_data_providers';

    protected $fillable = [
        'code',
        'name',
        'base_url',
        'supported_asset_classes',
        'config',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'supported_asset_classes' => 'array',
            'config' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(ProviderInstrumentMapping::class);
    }
}
