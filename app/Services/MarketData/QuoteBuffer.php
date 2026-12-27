<?php

namespace App\Services\MarketData;

use LogicException;
use RuntimeException;

class QuoteBuffer
{
    /**
     * @param int $capacity Maximum number of buffered entries.
     * @param int $highWaterMark Threshold at which backpressure is applied.
     *
     * @throws LogicException If high water mark exceeds capacity.
     */
    public function __construct(
        private int $capacity,
        private int $highWaterMark,
    ) {
        if ($this->highWaterMark > $this->capacity) {
            throw new LogicException('Buffer high water mark cannot exceed capacity.');
        }
    }

    /**
     * All buffered entries keyed by (instrumentId, quoteGroup).
     *
     * @var array<string, QuoteDto>
     */
    private array $entries = [];

    /**
     * Number of entries currently buffered.
     */
    public function count(): int
    {
        return \count($this->entries);
    }

    /**
     * Whether the buffer is at full capacity.
     */
    public function isFull(): bool
    {
        return $this->count() >= $this->capacity;
    }

    /**
     * Whether the buffer has reached the high water mark (backpressure threshold).
     */
    public function atHighWaterMark(): bool
    {
        return $this->count() >= $this->highWaterMark;
    }

    /**
     * Add or coalesce a quote entry. A newer message for the same key coalesces
     * into the existing buffered entry, keeping the highest ordering token.
     *
     * @return bool True if the entry was added (or coalesced into an existing entry).
     * @throws RuntimeException If the buffer is at capacity and the key is new.
     */
    public function add(QuoteDto $entry): bool
    {
        $key = $this->key($entry->symbol, $entry->quoteGroup);

        if (\array_key_exists($key, $this->entries)) {
            $existing = $this->entries[$key];
            $this->entries[$key] = $this->coalesce($existing, $entry);
            return true;
        }

        if ($this->isFull()) {
            throw new RuntimeException(sprintf(
                'Buffer at capacity (%d entries); cannot add new entry for %s/%s.',
                $this->capacity,
                $entry->symbol,
                $entry->quoteGroup,
            ));
        }

        $this->entries[$key] = $entry;
        return true;
    }

    /**
     * Remove and return the entry for the given key, only if it still matches
     * the provided ordering token (exact-update removal semantics).
     *
     * @return QuoteDto|null The removed entry, or null if no entry exists or
     *      the ordering token no longer matches (a newer update has since
     *      replaced the buffer content — retain it for a future retry).
     */
    public function removeIfMatches(string $instrumentId, string $quoteGroup, ?string $orderingToken): ?QuoteDto
    {
        $key = $this->key($instrumentId, $quoteGroup);

        if (!\array_key_exists($key, $this->entries)) {
            return null;
        }

        $entry = $this->entries[$key];

        if ($entry->orderingToken !== null && $orderingToken !== null
            && $entry->orderingToken !== $orderingToken) {
            // A newer update for the same key has since replaced the buffer
            // content. Retain the newer buffered entry for a future retry.
            return null;
        }

        unset($this->entries[$key]);
        return $entry;
    }

    /**
     * Remove and return all buffered entries (for flush during shutdown).
     *
     * @return QuoteDto[]
     */
    public function drain(): array
    {
        $entries = $this->entries;
        $this->entries = [];
        return \array_values($entries);
    }

    /**
     * All currently buffered entries.
     *
     * @return QuoteDto[]
     */
    public function all(): array
    {
        return \array_values($this->entries);
    }

    /**
     * Coalesce two entries for the same key, keeping the one with the higher
     * ordering token. If tokens are equal or both null, the newer entry wins.
     *
     * @return QuoteDto
     */
    private function coalesce(QuoteDto $existing, QuoteDto $incoming): QuoteDto
    {
        $existingToken = $existing->orderingToken;
        $incomingToken = $incoming->orderingToken;

        if ($existingToken === null && $incomingToken !== null) {
            return $incoming;
        }

        if ($existingToken !== null && $incomingToken === null) {
            return $existing;
        }

        if ($existingToken !== null && $incomingToken !== null
            && \bccomp($incomingToken, $existingToken, 0) > 0) {
            return $incoming;
        }

        // Equal or both null: keep the incoming entry (latest fields).
        return $incoming;
    }

    private function key(string $instrumentId, string $quoteGroup): string
    {
        return $instrumentId . ':' . $quoteGroup;
    }
}
