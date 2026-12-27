<?php

namespace Tests\Unit;

use App\Services\MarketData\CircuitBreaker;
use App\Services\MarketData\QuoteResult;
use PHPUnit\Framework\TestCase;

class QuoteResultTest extends TestCase
{
    public function test_immutable_result_preserves_decimal_strings(): void
    {
        $result = new QuoteResult(
            symbol: 'BTCUSDT',
            provider: 'binance',
            source: 'websocket',
            bidPrice: '50000.00',
            bidQty: '0.5',
            askPrice: '50001.00',
            askQty: '0.3',
            lastPrice: null,
            lastQty: null,
            receiveTimeMs: 1700000000000,
            freshnessThresholdSeconds: 5,
            isFresh: true,
            executionPrice: '50001.00',
            executionSide: 'buy',
        );

        $this->assertEquals('50000.00', $result->bidPrice);
        $this->assertEquals('50001.00', $result->askPrice);
        $this->assertEquals('50001.00', $result->executionPrice);
        $this->assertSame('buy', $result->executionSide);
        $this->assertTrue($result->isFresh);
        $this->assertTrue($result->hasBidAsk());
        $this->assertFalse($result->hasLastPrice());
        $this->assertNull($result->lastPrice);
        $this->assertNull($result->providerEventTimeMs);
    }

    public function test_last_trade_result_has_no_fabricated_bid_ask(): void
    {
        $result = new QuoteResult(
            symbol: 'BTCUSDT',
            provider: 'binance',
            source: 'tickerPrice',
            lastPrice: '50000.50',
            lastQty: '0.01',
            receiveTimeMs: 1700000000000,
            freshnessThresholdSeconds: 5,
            isFresh: true,
            executionPrice: '50000.50',
            executionSide: 'sell',
        );

        $this->assertNull($result->bidPrice);
        $this->assertNull($result->askPrice);
        $this->assertTrue($result->hasLastPrice());
        $this->assertFalse($result->hasBidAsk());
    }
}
