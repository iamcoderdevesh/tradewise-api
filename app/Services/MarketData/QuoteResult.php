<?php

namespace App\Services\MarketData;

/**
 * Immutable provider-independent quote result.
 *
 * All monetary values are preserved as decimal strings — never PHP floats.
 * Optional bid/ask/quantity fields are nullable so a ticker/price response
 * (LAST_TRADED_PRICE) does not fabricate book-top data, and a bookTicker
 * response (BID_ASK) does not fabricate last-trade data.
 */
readonly class QuoteResult
{
    /**
     * @param string $symbol                  Provider symbol (e.g. 'BTCUSDT').
     * @param string $provider                Provider code (e.g. 'binance').
     * @param string $source                  Quote source: 'websocket', 'bookTicker', or 'tickerPrice'.
     * @param int $receiveTimeMs              Local receive timestamp in integer milliseconds.
     * @param int $freshnessThresholdSeconds  Configured market freshness threshold in seconds.
     * @param bool $isFresh                   Whether the quote is within the freshness threshold.
     * @param string|null $bidPrice           Best bid price (decimal string), null when unavailable.
     * @param string|null $bidQty             Best bid quantity (decimal string), null when unavailable.
     * @param string|null $askPrice           Best ask price (decimal string), null when unavailable.
     * @param string|null $askQty             Best ask quantity (decimal string), null when unavailable.
     * @param string|null $lastPrice          Last traded price (decimal string), null when unavailable.
     * @param string|null $lastQty            Last traded quantity (decimal string), null when unavailable.
     * @param int|null $providerEventTimeMs   Provider event timestamp in integer milliseconds, if supplied by the provider.
     * @param string|null $executionPrice     Execution price selected by pricing mode + side (decimal string).
     * @param string|null $executionSide      Side the execution price applies to ('buy'|'sell'), null when not applicable.
     */
    public function __construct(
        public string $symbol,
        public string $provider,
        public string $source,
        public int $receiveTimeMs,
        public int $freshnessThresholdSeconds,
        public bool $isFresh,
        public ?string $bidPrice = null,
        public ?string $bidQty = null,
        public ?string $askPrice = null,
        public ?string $askQty = null,
        public ?string $lastPrice = null,
        public ?string $lastQty = null,
        public ?int $providerEventTimeMs = null,
        public ?string $executionPrice = null,
        public ?string $executionSide = null,
    ) {
    }

    /**
     * Whether this result carries bid/ask book-top data.
     */
    public function hasBidAsk(): bool
    {
        return $this->bidPrice !== null && $this->askPrice !== null;
    }

    /**
     * Whether this result carries last-trade data.
     */
    public function hasLastPrice(): bool
    {
        return $this->lastPrice !== null;
    }
}
