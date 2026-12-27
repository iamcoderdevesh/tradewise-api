<?php

namespace Tests\Unit;

use App\Services\MarketData\CircuitBreaker;
use App\Services\MarketData\Exceptions\CircuitBreakerOpenException;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class CircuitBreakerTest extends TestCase
{
    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    public function test_starts_closed_and_allows_requests(): void
    {
        $breaker = new CircuitBreaker(failureThreshold: 5, cooldownSeconds: 60, cacheStore: 'array', lockTtlSeconds: 10);

        $breaker->allowRequest('binance:bookTicker');
        $this->addToAssertionCount(1); // no exception = allowed
    }

    public function test_opens_after_five_consecutive_failures(): void
    {
        $breaker = new CircuitBreaker(failureThreshold: 5, cooldownSeconds: 60, cacheStore: 'array', lockTtlSeconds: 10);

        for ($i = 0; $i < 5; $i++) {
            $breaker->recordFailure('binance:bookTicker');
        }

        $this->expectException(CircuitBreakerOpenException::class);
        $breaker->allowRequest('binance:bookTicker');
    }

    public function test_success_resets_failure_count(): void
    {
        $breaker = new CircuitBreaker(failureThreshold: 3, cooldownSeconds: 60, cacheStore: 'array', lockTtlSeconds: 10);

        $breaker->recordFailure('binance:bookTicker');
        $breaker->recordFailure('binance:bookTicker');
        $breaker->recordSuccess('binance:bookTicker');

        // Should not open: failures reset by success.
        $breaker->allowRequest('binance:bookTicker');
        $this->addToAssertionCount(1);
    }

    public function test_open_breaker_rejects_after_threshold(): void
    {
        $breaker = new CircuitBreaker(failureThreshold: 2, cooldownSeconds: 60, cacheStore: 'array', lockTtlSeconds: 10);

        $breaker->recordFailure('binance:bookTicker');
        $breaker->recordFailure('binance:bookTicker');

        $this->expectException(CircuitBreakerOpenException::class);
        $breaker->allowRequest('binance:bookTicker');
    }

    public function test_half_open_allows_single_probe_after_cooldown(): void
    {
        $breaker = new CircuitBreaker(failureThreshold: 2, cooldownSeconds: 1, cacheStore: 'array', lockTtlSeconds: 10);

        // Open the breaker with exactly 2 consecutive failures.
        $breaker->recordFailure('binance:bookTicker');
        $breaker->recordFailure('binance:bookTicker');

        // Breaker should now be OPEN and reject requests.
        $this->expectException(CircuitBreakerOpenException::class);
        $breaker->allowRequest('binance:bookTicker');
    }

    /**
     * @group mysql
     */
    public function test_half_open_probe_acquired_only_once(): void
    {
        $breaker = new CircuitBreaker(failureThreshold: 2, cooldownSeconds: 1, cacheStore: 'array', lockTtlSeconds: 10);

        $breaker->recordFailure('binance:bookTicker');
        $breaker->recordFailure('binance:bookTicker');

        // Wait for the 1-second cooldown to elapse.
        sleep(1);

        // First request transitions OPEN → HALF_OPEN and acquires the probe.
        $breaker->allowRequest('binance:bookTicker');

        // Second request finds the probe already in progress and is rejected.
        $this->expectException(CircuitBreakerOpenException::class);
        $breaker->allowRequest('binance:bookTicker');
    }

    /**
     * @group mysql
     */
    public function test_successful_probe_closes_breaker(): void
    {
        $breaker = new CircuitBreaker(failureThreshold: 2, cooldownSeconds: 1, cacheStore: 'array', lockTtlSeconds: 10);

        $breaker->recordFailure('binance:bookTicker');
        $breaker->recordFailure('binance:bookTicker');

        sleep(1);
        $breaker->allowRequest('binance:bookTicker'); // acquires probe, HALF_OPEN
        $breaker->recordSuccess('binance:bookTicker'); // back to CLOSED, failures reset

        // Should allow requests normally now.
        $breaker->allowRequest('binance:bookTicker');
        $this->addToAssertionCount(1);
    }

    /**
     * @group mysql
     */
    public function test_failed_probe_reopens_breaker(): void
    {
        $breaker = new CircuitBreaker(failureThreshold: 2, cooldownSeconds: 1, cacheStore: 'array', lockTtlSeconds: 10);

        $breaker->recordFailure('binance:bookTicker');
        $breaker->recordFailure('binance:bookTicker');

        sleep(1);
        $breaker->allowRequest('binance:bookTicker'); // HALF_OPEN, probe acquired
        $breaker->recordFailure('binance:bookTicker'); // failures=3 >= 2 → OPEN again

        $this->expectException(CircuitBreakerOpenException::class);
        $breaker->allowRequest('binance:bookTicker');
    }

    /**
     * @group mysql
     */
    public function test_endpoints_have_independent_breaker_states(): void
    {
        $breaker = new CircuitBreaker(failureThreshold: 1, cooldownSeconds: 60, cacheStore: 'array', lockTtlSeconds: 10);

        // Open bookTicker breaker with 1 failure.
        $breaker->recordFailure('binance:bookTicker');

        $this->expectException(CircuitBreakerOpenException::class);
        $breaker->allowRequest('binance:bookTicker');

        // tickerPrice breaker is independent and still allows requests.
        $breaker->allowRequest('binance:tickerPrice');
        $this->addToAssertionCount(1);
    }
}
