<?php

namespace Tests\Unit;

use App\Services\MarketData\Binance\BinanceQuoteProvider;
use App\Services\MarketData\Binance\BinanceRestQuoteClient;
use App\Services\MarketData\CircuitBreaker;
use App\Services\MarketData\Exceptions\InvalidQuoteException;
use App\Services\MarketData\QuoteProviderInterface;
use PHPUnit\Framework\TestCase;

class BinanceQuoteProviderTest extends TestCase
{
    public function test_implements_provider_interface(): void
    {
        $restClient = $this->createMock(BinanceRestQuoteClient::class);
        $breaker = $this->createMock(CircuitBreaker::class);
        $provider = new BinanceQuoteProvider($restClient, $breaker);

        $this->assertInstanceOf(QuoteProviderInterface::class, $provider);
    }

    public function test_invalid_pricing_mode_throws(): void
    {
        $provider = $this->buildProvider();

        $this->expectException(InvalidQuoteException::class);
        $this->expectExceptionMessage('Invalid pricing mode');
        $provider->getQuote(1, 'INVALID_MODE', 'buy');
    }

    public function test_invalid_side_throws(): void
    {
        $provider = $this->buildProvider();

        $this->expectException(InvalidQuoteException::class);
        $this->expectExceptionMessage('Invalid side');
        $provider->getQuote(1, 'BID_ASK', 'invalid_side');
    }

    public function test_all_valid_pricing_mode_and_side_combinations_accepted(): void
    {
        $provider = $this->buildProvider();

        $combinations = [
            ['BID_ASK', 'buy'],
            ['BID_ASK', 'sell'],
            ['LAST_TRADED_PRICE', 'buy'],
            ['LAST_TRADED_PRICE', 'sell'],
        ];

        foreach ($combinations as [$mode, $side]) {
            try {
                $provider->getQuote(999999, $mode, $side);
            } catch (InvalidQuoteException) {
                $this->fail("Validation should accept mode={$mode}, side={$side}");
            } catch (\Throwable) {
                // Expected: instrument not found or other downstream error,
                // but not InvalidQuoteException (validation passed).
            }
        }
    }

    private function buildProvider(): BinanceQuoteProvider
    {
        $restClient = $this->createMock(BinanceRestQuoteClient::class);
        $breaker = $this->createMock(CircuitBreaker::class);
        return new BinanceQuoteProvider($restClient, $breaker);
    }
}
