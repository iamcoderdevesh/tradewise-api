<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TradingAccount extends Model
{
    protected $table = 'trading_accounts';

    protected $fillable = ['user_id', 'status', 'execution_pricing_mode'];

    protected function casts(): array
    {
        return [
            'execution_pricing_mode' => 'string',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
