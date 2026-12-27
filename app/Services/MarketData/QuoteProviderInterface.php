<?php

namespace App\Services\MarketData;

use App\Services\MarketData\Exceptions\QuoteProviderException;

/**
 * Provider-independent market quote provider interface.
 *
 * The trading engine depends on this interface, not on any Binance-specific
 * class. Implementations are responsible for obtaining a valid execution quote
 * from the WebSocket cache or a REST fallback, validating completeness and
 * freshness, and returning a provider-independent QuoteResult.
 */
interface QuoteProviderInterface
{
    public const PRICING_MODE_BID_ASK = 'BID_ASK';
    public const PRICING_MODE_LAST_TRADED_PRICE = 'LAST_TRADED_PRICE';

    public const SIDE_BUY = 'buy';
    public const SIDE_SELL = 'sell';

    /**
     * Obtain a valid execution quote for the given instrument, pricing mode, and order side.
     *
     * @param int $instrumentId Internal instrument ID.
     * @param string $pricingMode One of PRICING_MODE_BID_ASK or PRICING_MODE_LAST_TRADED_PRICE.
     * @param string $side One of SIDE_BUY or SIDE_SELL.
     * @return QuoteResult Immutable quote result with all decimals as strings.
     * @throws QuoteProviderException When no valid quote can be obtained from any source.
     * @throws CircuitBreakerOpenException When the REST circuit breaker is open.
     * @throws InvalidQuoteException When pricing mode or side is invalid.
     */
    public function getQuote(int $instrumentId, string $pricingMode, string $side): QuoteResult;
}
