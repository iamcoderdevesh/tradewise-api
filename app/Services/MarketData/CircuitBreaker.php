<?php

namespace App\Services\MarketData;

use App\Services\MarketData\Exceptions\CircuitBreakerOpenException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Carbon;

/**
 * Cache-backed circuit breaker shared across workers and requests.
 *
 * State is stored in the Laravel cache (database store by default, using the
 * existing `cache` table — no new migrations). Atomic `add()` and `lock()`
 * operations make the breaker safe under concurrent PHP-FPM workers without
 * Redis or a dedicated table.
 *
 * States:
 *   CLOSED      — requests pass; failures count toward the threshold.
 *   OPEN        — requests rejected for the cooldown period.
 *   HALF_OPEN   — a single probe request is allowed after cooldown.
 *
 * @internal Used by BinanceQuoteProvider; not part of the public API contract.
 */
class CircuitBreaker
{
    public const STATE_CLOSED = 'CLOSED';
    public const STATE_OPEN = 'OPEN';
    public const STATE_HALF_OPEN = 'HALF_OPEN';

    private const STATE_KEY_PREFIX = 'quote_breaker:state:';
    private const PROBE_KEY_PREFIX = 'quote_breaker:probe:';

    public function __construct(
        private int $failureThreshold = 5,
        private int $cooldownSeconds = 60,
        private string $cacheStore = 'database',
        private int $lockTtlSeconds = 10,
    ) {
    }

    /**
     * Determine whether a request may proceed for the given breaker key.
     *
     * @param string $key Breaker key (e.g. 'binance:bookTicker').
     * @return void
     * @throws CircuitBreakerOpenException When the breaker is OPEN or a probe is already in progress.
     */
    public function allowRequest(string $key): void
    {
        $stateKey = self::STATE_KEY_PREFIX . $key;
        $probeKey = self::PROBE_KEY_PREFIX . $key;

        $state = $this->readState($stateKey);

        if ($state['state'] === self::STATE_CLOSED) {
            return;
        }

        if ($state['state'] === self::STATE_HALF_OPEN) {
            // Single probe: only one worker may proceed. The probe flag has a
            // short TTL so a crashed worker cannot block indefinitely.
            $acquired = Cache::store($this->cacheStore)->add($probeKey, true, $this->lockTtlSeconds);
            if (!$acquired) {
                throw new CircuitBreakerOpenException('Circuit breaker probe already in progress.');
            }
            return;
        }

        // STATE_OPEN
        $openedAt = $state['opened_at'] ?? null;
        if ($openedAt !== null && Carbon::parse($openedAt)->addSeconds($this->cooldownSeconds)->isFuture()) {
            throw new CircuitBreakerOpenException('Circuit breaker is open.');
        }

        // Cooldown elapsed: transition OPEN → HALF_OPEN atomically, then allow one probe.
        $this->transitionToHalfOpen($stateKey, $probeKey);
    }

    /**
     * Record a successful request: close the breaker and reset the failure count.
     */
    public function recordSuccess(string $key): void
    {
        $stateKey = self::STATE_KEY_PREFIX . $key;
        $probeKey = self::PROBE_KEY_PREFIX . $key;

        Cache::store($this->cacheStore)->lock($stateKey, $this->lockTtlSeconds)->block($this->lockTtlSeconds, function () use ($stateKey) {
            Cache::store($this->cacheStore)->put(
                $stateKey,
                json_encode([
                    'state' => self::STATE_CLOSED,
                    'failures' => 0,
                    'opened_at' => null,
                ]),
                86400 * 7
            );
        });

        Cache::store($this->cacheStore)->forget($probeKey);
    }

    /**
     * Record a failed request: increment failures and open the breaker when the
     * threshold is reached.
     */
    public function recordFailure(string $key): void
    {
        $stateKey = self::STATE_KEY_PREFIX . $key;
        $probeKey = self::PROBE_KEY_PREFIX . $key;

        Cache::store($this->cacheStore)->lock($stateKey, $this->lockTtlSeconds)->block($this->lockTtlSeconds, function () use ($stateKey) {
            $state = $this->readStateUnlocked($stateKey);
            $failures = (int) ($state['failures'] ?? 0) + 1;

            if ($failures >= $this->failureThreshold) {
                Cache::store($this->cacheStore)->put(
                    $stateKey,
                    json_encode([
                        'state' => self::STATE_OPEN,
                        'failures' => $failures,
                        'opened_at' => Carbon::now()->toDateTimeString(),
                    ]),
                    86400 * 7
                );
            } else {
                Cache::store($this->cacheStore)->put(
                    $stateKey,
                    json_encode([
                        'state' => self::STATE_CLOSED,
                        'failures' => $failures,
                        'opened_at' => null,
                    ]),
                    86400 * 7
                );
            }
        });

        Cache::store($this->cacheStore)->forget($probeKey);
    }

    /**
     * Atomically transition OPEN → HALF_OPEN and acquire the probe flag.
     */
    private function transitionToHalfOpen(string $stateKey, string $probeKey): void
    {
        Cache::store($this->cacheStore)->lock($stateKey, $this->lockTtlSeconds)->block($this->lockTtlSeconds, function () use ($stateKey, $probeKey) {
            $state = $this->readStateUnlocked($stateKey);

            // Re-check under lock: another worker may have already transitioned.
            if ($state['state'] !== self::STATE_OPEN) {
                return;
            }

            $openedAt = $state['opened_at'] ?? null;
            if ($openedAt !== null && Carbon::parse($openedAt)->addSeconds($this->cooldownSeconds)->isFuture()) {
                return;
            }

            Cache::store($this->cacheStore)->put(
                $stateKey,
                json_encode([
                    'state' => self::STATE_HALF_OPEN,
                    'failures' => $state['failures'] ?? 0,
                    'opened_at' => $openedAt,
                ]),
                86400 * 7
            );
        });

        // Acquire the single-probe flag outside the lock (lock only guards state mutation).
        $acquired = Cache::store($this->cacheStore)->add($probeKey, true, $this->lockTtlSeconds);
        if (!$acquired) {
            throw new CircuitBreakerOpenException('Circuit breaker probe already in progress.');
        }
    }

    /**
     * Read and decode breaker state from cache.
     *
     * @return array{state: string, failures: int, opened_at: string|null}
     */
    private function readState(string $stateKey): array
    {
        $raw = Cache::store($this->cacheStore)->get($stateKey);
        if ($raw === null) {
            return ['state' => self::STATE_CLOSED, 'failures' => 0, 'opened_at' => null];
        }

        $decoded = json_decode((string) $raw, true);
        if (!\is_array($decoded)) {
            return ['state' => self::STATE_CLOSED, 'failures' => 0, 'opened_at' => null];
        }

        return [
            'state' => $decoded['state'] ?? self::STATE_CLOSED,
            'failures' => (int) ($decoded['failures'] ?? 0),
            'opened_at' => $decoded['opened_at'] ?? null,
        ];
    }

    /**
     * Read state assuming the caller already holds the cache lock.
     */
    private function readStateUnlocked(string $stateKey): array
    {
        return $this->readState($stateKey);
    }
}
