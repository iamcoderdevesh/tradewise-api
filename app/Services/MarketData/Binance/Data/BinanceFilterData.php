<?php

namespace App\Services\MarketData\Binance\Data;

class BinanceFilterData
{
    public function __construct(
        public ?string $minPrice = null,
        public ?string $maxPrice = null,
        public ?string $tickSize = null,
        public ?string $minQty = null,
        public ?string $maxQty = null,
        public ?string $stepSize = null,
        public ?string $minNotional = null,
        public ?string $maxNotional = null,
    ) {}

    public function isValid(): bool
    {
        // For price filters
        if ($this->tickSize !== null) {
            return bccomp($this->tickSize, '0', 18) > 0;
        }
        // For lot size filters
        if ($this->stepSize !== null) {
            return bccomp($this->stepSize, '0', 18) > 0;
        }
        // For notional filters
        if ($this->minNotional !== null) {
            return bccomp($this->minNotional, '0', 18) >= 0;
        }
        return false;
    }
}
