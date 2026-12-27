<?php

namespace App\Services\MarketData;

readonly class QuoteDto
{
    /**
     * @param string $symbol Binance symbol (e.g. 'BTCUSDT')
     * @param string $quoteGroup 'bid_ask' or 'last_trade'
     * @param array<string, string> $fields Decimal-string field values keyed by DB column
     * @param string|null $orderingToken The ordering token (bid_ask_update_id or last_trade_id)
     * @param int|null $eventTime Binance event time E (for last_trade tiebreaker)
     * @param int $receiveTime Local message receive time in ms
     * @param string $source Stream source identifier (e.g. 'bookTicker' or 'aggTrade')
     */
    public function __construct(
        public string $symbol,
        public string $quoteGroup,
        public array $fields,
        public ?string $orderingToken,
        public ?int $eventTime,
        public int $receiveTime,
        public string $source,
    ) {
    }

    public function isBidAsk(): bool
    {
        return $this->quoteGroup === 'bid_ask';
    }

    public function isLastTrade(): bool
    {
        return $this->quoteGroup === 'last_trade';
    }
}
