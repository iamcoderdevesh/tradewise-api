<?php

namespace App\Services\MarketData\Binance;

use App\Services\MarketData\CircuitBreaker;
use App\Services\MarketData\Exceptions\QuoteProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Thin REST client for Binance public quote endpoints.
 *
 * Provides /ticker/bookTicker (bid/ask) and /ticker/price (last traded price)
 * for quote retrieval with fallback. Distinct timeouts (2s connect / 5s read)
 * from BinanceRestClient, which is used for exchangeInfo only.
 *
 * All monetary values are returned as decimal strings. No PHP floats.
 *
 * @internal Used by BinanceQuoteProvider; not part of the public API contract.
 */
class BinanceRestQuoteClient
{
    protected string $baseUrl;
    protected string $basePath;
    protected int $connectTimeout;
    protected int $readTimeout;

    public function __construct(
        private CircuitBreaker $circuitBreaker,
    ) {
        $this->baseUrl = config('binance.rest.base_url', 'https://api.binance.com');
        $this->basePath = config('binance.rest.base_path', '/api/v3');
        $this->connectTimeout = (int) config('binance.rest.quote_connect_timeout_seconds', 2);
        $this->readTimeout = (int) config('binance.rest.quote_timeout_seconds', 5);
    }

    /**
     * Fetch the best bid/ask book ticker for a symbol.
     *
     * @param string $symbol Binance symbol (e.g. 'BTCUSDT').
     * @return array<string, string> Keys: bidPrice, bidQty, askPrice, askQty.
     * @throws QuoteProviderException On connection, HTTP, or circuit-breaker failure.
     */
    public function getBookTicker(string $symbol): array
    {
        $endpoint = $this->basePath . config('binance.endpoints.book_ticker', '/ticker/bookTicker');

        $this->circuitBreaker->allowRequest($this->breakerKey('bookTicker'));

        try {
            $response = $this->client()
                ->get($endpoint, ['symbol' => $symbol])
                ->throw();

            $this->circuitBreaker->recordSuccess($this->breakerKey('bookTicker'));

            $data = $response->json();
            if (!\is_array($data)) {
                throw new QuoteProviderException('Invalid bookTicker response: expected JSON object.');
            }

            return $this->validateBookTicker($data);
        } catch (CircuitBreakerOpenException $e) {
            throw $e;
        } catch (ConnectionException | RequestException $e) {
            $this->circuitBreaker->recordFailure($this->breakerKey('bookTicker'));
            throw new QuoteProviderException('bookTicker request failed: ' . $e->getMessage(), previous: $e);
        } catch (\Throwable $e) {
            $this->circuitBreaker->recordFailure($this->breakerKey('bookTicker'));
            throw new QuoteProviderException('bookTicker request failed: ' . $e->getMessage(), previous: $e);
        }
    }

    /**
     * Fetch the last traded price for a symbol.
     *
     * @param string $symbol Binance symbol (e.g. 'BTCUSDT').
     * @return array<string, string> Keys: price.
     * @throws QuoteProviderException On connection, HTTP, or circuit-breaker failure.
     */
    public function getTickerPrice(string $symbol): array
    {
        $endpoint = $this->basePath . config('binance.endpoints.ticker_price', '/ticker/price');

        $this->circuitBreaker->allowRequest($this->breakerKey('tickerPrice'));

        try {
            $response = $this->client()
                ->get($endpoint, ['symbol' => $symbol])
                ->throw();

            $this->circuitBreaker->recordSuccess($this->breakerKey('tickerPrice'));

            $data = $response->json();
            if (!\is_array($data)) {
                throw new QuoteProviderException('Invalid ticker/price response: expected JSON object.');
            }

            return $this->validateTickerPrice($data);
        } catch (CircuitBreakerOpenException $e) {
            throw $e;
        } catch (ConnectionException | RequestException $e) {
            $this->circuitBreaker->recordFailure($this->breakerKey('tickerPrice'));
            throw new QuoteProviderException('ticker/price request failed: ' . $e->getMessage(), previous: $e);
        } catch (\Throwable $e) {
            $this->circuitBreaker->recordFailure($this->breakerKey('tickerPrice'));
            throw new QuoteProviderException('ticker/price request failed: ' . $e->getMessage(), previous: $e);
        }
    }

    /**
     * Create a configured HTTP client for Binance quote requests.
     */
    protected function client(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->connectTimeout($this->connectTimeout)
            ->timeout($this->readTimeout)
            ->acceptJson();
    }

    /**
     * Breaker key scoped per provider and endpoint.
     */
    private function breakerKey(string $endpoint): string
    {
        return 'binance:' . $endpoint;
    }

    /**
     * Validate bookTicker response fields.
     *
     * @return array<string, string>
     */
    private function validateBookTicker(array $data): array
    {
        $required = ['bidPrice', 'bidQty', 'askPrice', 'askQty'];
        foreach ($required as $field) {
            if (!isset($data[$field]) || $data[$field] === '' || !\is_string($data[$field])) {
                throw new QuoteProviderException("bookTicker response missing or invalid field: {$field}");
            }
        }

        return [
            'bidPrice' => $data['bidPrice'],
            'bidQty' => $data['bidQty'],
            'askPrice' => $data['askPrice'],
            'askQty' => $data['askQty'],
        ];
    }

    /**
     * Validate ticker/price response fields.
     *
     * @return array<string, string>
     */
    private function validateTickerPrice(array $data): array
    {
        if (!isset($data['price']) || $data['price'] === '' || !\is_string($data['price'])) {
            throw new QuoteProviderException('ticker/price response missing or invalid field: price');
        }

        return ['price' => $data['price']];
    }
}
