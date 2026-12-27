<?php

namespace App\Services\MarketData\Binance;

use App\Models\Instrument;
use App\Models\MarketQuote;
use App\Services\MarketData\QuoteProviderInterface;
use App\Services\MarketData\QuoteResult;
use App\Services\MarketData\Exceptions\CircuitBreakerOpenException;
use App\Services\MarketData\Exceptions\InvalidQuoteException;
use App\Services\MarketData\Exceptions\QuoteUnavailableException;

/**
 * Binance implementation of QuoteProviderInterface.
 *
 * Retrieves execution quotes with this precedence:
 *   1. WebSocket cache (market_quotes table) — primary source.
 *   2. Binance REST (bookTicker for BID_ASK, ticker/price for LAST_TRADED_PRICE) — fallback.
 *
 * REST fallback results are ephemeral and are never written to market_quotes.
 * All monetary values are preserved as decimal strings — never PHP floats.
 */
class BinanceQuoteProvider implements QuoteProviderInterface
{
    private const PROVIDER_CODE = 'binance';

    public function __construct(
        private BinanceRestQuoteClient $restClient,
    ) {
    }

    /**
     * Obtain a valid execution quote for the given instrument, pricing mode, and order side.
     */
    public function getQuote(int $instrumentId, string $pricingMode, string $side): QuoteResult
    {
        $this->validatePricingMode($pricingMode);
        $this->validateSide($side);

        $instrument = Instrument::with(['market', 'providerMappings.provider'])->find($instrumentId);
        if (!$instrument) {
            throw new QuoteUnavailableException("Instrument {$instrumentId} not found.");
        }

        $mapping = $instrument->getBinanceMapping();
        if (!$mapping) {
            throw new QuoteUnavailableException("No Binance provider mapping for instrument {$instrumentId}.");
        }

        $providerSymbol = $mapping->provider_symbol;
        $market = $instrument->market;
        if (!$market) {
            throw new QuoteUnavailableException("No market configured for instrument {$instrumentId}.");
        }

        $thresholdSeconds = (int) ($market->quote_freshness_threshold_seconds ?? 5);
        $symbol = $instrument->symbol;

        // 1. Try WebSocket cache (primary source).
        $cacheQuote = $this->readCacheQuote(
            $symbol,
            $instrumentId,
            $pricingMode,
            $side,
            $thresholdSeconds,
        );

        if ($cacheQuote !== null) {
            return $cacheQuote;
        }

        // 2. REST fallback (cache miss, incomplete, or stale).
        return $this->restFallback(
            $symbol,
            $providerSymbol,
            $pricingMode,
            $side,
            $thresholdSeconds,
        );
    }

    /**
     * Read and validate a quote from the WebSocket cache (market_quotes).
     *
     * Completeness is side-specific: the opposite side may be missing without
     * invalidating the requested-side quote.
     *
     * @return QuoteResult|null
     */
    private function readCacheQuote(
        string $symbol,
        int $instrumentId,
        string $pricingMode,
        string $side,
        int $thresholdSeconds,
    ): ?QuoteResult {
        $quote = MarketQuote::where('instrument_id', $instrumentId)
            ->where('provider_code', self::PROVIDER_CODE)
            ->first();

        if (!$quote) {
            return null; // cache miss
        }

        $receiveTime = 0;
        $providerEventTime = null;

        if ($pricingMode === self::PRICING_MODE_BID_ASK) {
            if ($side === self::SIDE_BUY) {
                // BUY requires a valid Ask.
                if (!$this->isPositiveDecimal($quote->ask_price) || !$this->isPositiveDecimal($quote->ask_quantity)) {
                    return null; // incomplete for BUY → REST fallback
                }
            } else {
                // SELL requires a valid Bid.
                if (!$this->isPositiveDecimal($quote->bid_price) || !$this->isPositiveDecimal($quote->bid_quantity)) {
                    return null; // incomplete for SELL → REST fallback
                }
            }
            $receiveTime = (int) ($quote->bid_ask_receive_time ?? 0);
        } else {
            // LAST_TRADED_PRICE requires a valid Last price.
            if (!$this->isPositiveDecimal($quote->last_price)) {
                return null; // incomplete → REST fallback
            }
            $receiveTime = (int) ($quote->last_receive_time ?? 0);
            $providerEventTime = $quote->last_event_time ? (int) $quote->last_event_time : null;
        }

        // Reject invalid or future receive timestamps.
        if (!$this->isValidReceiveTime($receiveTime)) {
            return null; // stale/invalid → REST fallback
        }

        // Freshness check (integer millisecond math).
        $ageMs = $this->nowMs() - $receiveTime;
        $isFresh = $ageMs <= ($thresholdSeconds * 1000);

        if (!$isFresh) {
            return null; // stale → REST fallback
        }

        $executionPrice = $this->selectExecutionPrice($pricingMode, $side, $quote);

        return new QuoteResult(
            symbol: $symbol,
            provider: self::PROVIDER_CODE,
            source: 'websocket',
            receiveTimeMs: $receiveTime,
            freshnessThresholdSeconds: $thresholdSeconds,
            isFresh: $isFresh,
            bidPrice: $quote->bid_price,
            bidQty: $quote->bid_quantity,
            askPrice: $quote->ask_price,
            askQty: $quote->ask_quantity,
            lastPrice: $quote->last_price,
            lastQty: $quote->last_quantity,
            providerEventTimeMs: $providerEventTime,
            executionPrice: $executionPrice,
            executionSide: $side,
        );
    }

    /**
     * REST fallback: fetch from Binance bookTicker (BID_ASK) or ticker/price (LAST_TRADED_PRICE).
     *
     * Results are ephemeral and are never written to market_quotes.
     */
    private function restFallback(
        string $symbol,
        string $providerSymbol,
        string $pricingMode,
        string $side,
        int $thresholdSeconds,
    ): QuoteResult {
        if ($pricingMode === self::PRICING_MODE_BID_ASK) {
            try {
                $data = $this->restClient->getBookTicker($providerSymbol);
            } catch (CircuitBreakerOpenException $e) {
                throw $e;
            } catch (\App\Services\MarketData\Exceptions\QuoteProviderException $e) {
                throw new QuoteUnavailableException(
                    'bookTicker REST fallback failed: ' . $e->getMessage(),
                    previous: $e,
                );
            }
            $receiveTimeMs = $this->nowMs();

            $executionPrice = $side === self::SIDE_BUY
                ? $data['askPrice']
                : $data['bidPrice'];

            return new QuoteResult(
                symbol: $symbol,
                provider: self::PROVIDER_CODE,
                source: 'bookTicker',
                bidPrice: $data['bidPrice'],
                bidQty: $data['bidQty'],
                askPrice: $data['askPrice'],
                askQty: $data['askQty'],
                lastPrice: null,
                lastQty: null,
                receiveTimeMs: $receiveTimeMs,
                providerEventTimeMs: null,
                freshnessThresholdSeconds: $thresholdSeconds,
                isFresh: true,
                executionPrice: $executionPrice,
                executionSide: $side,
            );
        }

        // LAST_TRADED_PRICE → ticker/price.
        try {
            $data = $this->restClient->getTickerPrice($providerSymbol);
        } catch (\App\Services\MarketData\Exceptions\QuoteProviderException $e) {
            throw new QuoteUnavailableException(
                'ticker/price REST fallback failed: ' . $e->getMessage(),
                previous: $e,
            );
        }
        $receiveTimeMs = $this->nowMs();

        return new QuoteResult(
            symbol: $symbol,
            provider: self::PROVIDER_CODE,
            source: 'tickerPrice',
            bidPrice: null,
            bidQty: null,
            askPrice: null,
            askQty: null,
            lastPrice: $data['price'],
            lastQty: null,
            receiveTimeMs: $receiveTimeMs,
            providerEventTimeMs: null,
            freshnessThresholdSeconds: $thresholdSeconds,
            isFresh: true,
            executionPrice: $data['price'],
            executionSide: $side,
        );
    }

    /**
     * Select the execution price based on pricing mode and side.
     */
    private function selectExecutionPrice(string $pricingMode, string $side, MarketQuote $quote): ?string
    {
        if ($pricingMode === self::PRICING_MODE_BID_ASK) {
            return $side === self::SIDE_BUY ? $quote->ask_price : $quote->bid_price;
        }

        return $quote->last_price;
    }

    /**
     * Validate a decimal string is present and strictly positive (scale 10).
     */
    private function isPositiveDecimal(?string $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        return bccomp($value, '0', 10) > 0;
    }

    /**
     * Validate that a receive timestamp is present, non-zero, and not in the future
     * beyond a small tolerance (clock skew).
     */
    private function isValidReceiveTime(int $receiveTimeMs): bool
    {
        if ($receiveTimeMs <= 0) {
            return false;
        }

        $nowMs = $this->nowMs();
        $futureToleranceMs = 60 * 1000; // 60 seconds clock-skew tolerance

        return $receiveTimeMs <= ($nowMs + $futureToleranceMs);
    }

    /**
     * Current wall-clock time in integer milliseconds.
     *
     * Uses microtime() string parsing rather than microtime(true) to avoid
     * floating-point arithmetic on timestamps.
     */
    private function nowMs(): int
    {
        [$microseconds, $seconds] = explode(' ', microtime());

        return (int) $seconds * 1000 + (int) substr($microseconds, 0, 3);
    }

    private function validatePricingMode(string $mode): void
    {
        if ($mode !== self::PRICING_MODE_BID_ASK && $mode !== self::PRICING_MODE_LAST_TRADED_PRICE) {
            throw new InvalidQuoteException("Invalid pricing mode: {$mode}. Expected '" . self::PRICING_MODE_BID_ASK . "' or '" . self::PRICING_MODE_LAST_TRADED_PRICE . "'.");
        }
    }

    private function validateSide(string $side): void
    {
        if ($side !== self::SIDE_BUY && $side !== self::SIDE_SELL) {
            throw new InvalidQuoteException("Invalid side: {$side}. Expected '" . self::SIDE_BUY . "' or '" . self::SIDE_SELL . "'.");
        }
    }
}
