<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Exchange extends Model
{
    protected $table = 'exchanges';

    protected $fillable = ['code', 'name', 'country', 'timezone', 'is_active'];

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
