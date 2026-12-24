<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssetClass extends Model
{
    protected $table = 'asset_classes';

    protected $fillable = ['code', 'name', 'description'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function markets(): HasMany
    {
        return $this->hasMany(Market::class);
    }
}
