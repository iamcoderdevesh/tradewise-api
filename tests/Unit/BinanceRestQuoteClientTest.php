<?php

namespace Tests\Unit;

use App\Services\MarketData\Binance\BinanceRestQuoteClient;
use App\Services\MarketData\CircuitBreaker;
use App\Services\MarketData\Exceptions\QuoteProviderException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BinanceRestQuoteClientTest extends TestCase
{
    public function test_book_ticker_returns_valid_decimal_strings(): void
    {
        Http::fake(function ($request) {
            return Http::response([
                'symbol' => 'BTCUSDT',
                'bidPrice' => '50000.00',
                'bidQty' => '0.5',
                'askPrice' => '50001.00',
                'askQty' => '0.3',
            ], 200, ['Content-Type' => 'application/json']);
        });

        $breaker = new CircuitBreaker(failureThreshold: 5, cooldownSeconds: 60, cacheStore: 'array', lockTtlSeconds: 10);
        $client = new BinanceRestQuoteClient($breaker);

        $data = $client->getBookTicker('BTCUSDT');

        $this->assertEquals('50000.00', $data['bidPrice']);
        $this->assertEquals('0.5', $data['bidQty']);
        $this->assertEquals('50001.00', $data['askPrice']);
        $this->assertEquals('0.3', $data['askQty']);
    }

    public function test_ticker_price_returns_valid_decimal_string(): void
    {
        Http::fake(function ($request) {
            return Http::response([
                'symbol' => 'BTCUSDT',
                'price' => '50000.50',
            ], 200, ['Content-Type' => 'application/json']);
        });

        $breaker = new CircuitBreaker(failureThreshold: 5, cooldownSeconds: 60, cacheStore: 'array', lockTtlSeconds: 10);
        $client = new BinanceRestQuoteClient($breaker);

        $data = $client->getTickerPrice('BTCUSDT');

        $this->assertEquals('50000.50', $data['price']);
    }

    public function test_connection_error_wrapped_as_quote_provider_exception(): void
    {
        Http::fake(function () {
            throw new \Illuminate\Http\Client\ConnectionException('Connection refused');
        });

        $breaker = new CircuitBreaker(failureThreshold: 5, cooldownSeconds: 60, cacheStore: 'array', lockTtlSeconds: 10);
        $client = new BinanceRestQuoteClient($breaker);

        $this->expectException(QuoteProviderException::class);
        $client->getBookTicker('BTCUSDT');
    }

    public function test_http_error_wrapped_as_quote_provider_exception(): void
    {
        Http::fake(function () {
            return Http::response([], 500);
        });

        $breaker = new CircuitBreaker(failureThreshold: 5, cooldownSeconds: 60, cacheStore: 'array', lockTtlSeconds: 10);
        $client = new BinanceRestQuoteClient($breaker);

        $this->expectException(QuoteProviderException::class);
        $client->getBookTicker('BTCUSDT');
    }

    public function test_missing_required_field_throws(): void
    {
        Http::fake(function () {
            return Http::response([
                'symbol' => 'BTCUSDT',
                'bidPrice' => '50000.00',
            ], 200, ['Content-Type' => 'application/json']);
        });

        $breaker = new CircuitBreaker(failureThreshold: 5, cooldownSeconds: 60, cacheStore: 'array', lockTtlSeconds: 10);
        $client = new BinanceRestQuoteClient($breaker);

        $this->expectException(QuoteProviderException::class);
        $client->getBookTicker('BTCUSDT');
    }

    public function test_ticker_price_missing_price_throws(): void
    {
        Http::fake(function () {
            return Http::response([
                'symbol' => 'BTCUSDT',
            ], 200, ['Content-Type' => 'application/json']);
        });

        $breaker = new CircuitBreaker(failureThreshold: 5, cooldownSeconds: 60, cacheStore: 'array', lockTtlSeconds: 10);
        $client = new BinanceRestQuoteClient($breaker);

        $this->expectException(QuoteProviderException::class);
        $client->getTickerPrice('BTCUSDT');
    }
}
