<?php

namespace App\Services\MarketData\Binance\Data;

class BinanceSymbolData
{
    public function __construct(
        public string $symbol,
        public string $status,
        public string $baseAsset,
        public string $quoteAsset,
        public int $baseAssetPrecision,
        public int $quoteAssetPrecision,
        public ?BinanceFilterData $priceFilter,
        public ?BinanceFilterData $lotSizeFilter,
        public ?BinanceFilterData $marketLotSizeFilter,
        public ?BinanceFilterData $minNotionalFilter,
        public ?BinanceFilterData $notionalFilter,
    ) {}

    /**
     * Get the tick size from the PRICE_FILTER.
     */
    public function getTickSize(): string
    {
        return $this->priceFilter?->tickSize ?? '0';
    }

    /**
     * Get min quantity from LOT_SIZE filter (fallback to MARKET_LOT_SIZE for market orders).
     */
    public function getMinQty(): string
    {
        return $this->lotSizeFilter?->minQty ?? '0';
    }

    /**
     * Get max quantity from LOT_SIZE filter.
     */
    public function getMaxQty(): string
    {
        return $this->lotSizeFilter?->maxQty ?? '0';
    }

    /**
     * Get step size from LOT_SIZE filter.
     */
    public function getStepSize(): string
    {
        return $this->lotSizeFilter?->stepSize ?? '0';
    }

    /**
     * Get market min qty from MARKET_LOT_SIZE filter (used for market orders).
     */
    public function getMarketMinQty(): ?string
    {
        return $this->marketLotSizeFilter?->minQty;
    }

    /**
     * Get market max qty from MARKET_LOT_SIZE filter.
     */
    public function getMarketMaxQty(): ?string
    {
        return $this->marketLotSizeFilter?->maxQty;
    }

    /**
     * Get market step size from MARKET_LOT_SIZE filter.
     */
    public function getMarketStepSize(): ?string
    {
        return $this->marketLotSizeFilter?->stepSize;
    }

    /**
     * Get minimum notional from MIN_NOTIONAL or NOTIONAL filter.
     */
    public function getMinNotional(): ?string
    {
        return $this->notionalFilter?->minNotional
            ?? $this->minNotionalFilter?->minNotional;
    }

    /**
     * Calculate price precision from tick size (e.g., "0.01" → 2, "0.00000001" → 8).
     */
    public function getPricePrecision(): int
    {
        $tickSize = $this->getTickSize();
        if (bccomp($tickSize, '0', 18) <= 0) {
            return 8; // Default safe precision
        }

        $pos = strpos($tickSize, '.');
        if ($pos === false) {
            return 0;
        }

        $decimals = substr($tickSize, $pos + 1);
        return strlen(rtrim($decimals, '0'));
    }

    /**
     * Calculate quantity precision from step size.
     */
    public function getQuantityPrecision(): int
    {
        $stepSize = $this->getStepSize();
        if (bccomp($stepSize, '0', 18) <= 0) {
            return 8; // Default safe precision
        }

        $pos = strpos($stepSize, '.');
        if ($pos === false) {
            return 0;
        }

        $decimals = substr($stepSize, $pos + 1);
        return strlen(rtrim($decimals, '0'));
    }

    /**
     * Check if the symbol has valid, non-zero tick size and step size.
     * Uses bccomp with scale 18 to support high-precision values (up to 18dp).
     */
    public function isValid(): bool
    {
        return bccomp($this->getTickSize(), '0', 18) > 0
            && bccomp($this->getStepSize(), '0', 18) > 0;
    }
}
