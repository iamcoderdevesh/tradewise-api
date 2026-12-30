<?php

namespace App\Services\MarketData;

use LogicException;
use RuntimeException;

class QuoteBuffer
{
    /**
     * @param int $capacity Maximum number of buffered entries.
     * @param int $highWaterMark Threshold at which backpressure is applied.
     * @param int|null $resumeThreshold Threshold below which reading resumes.
     *      Defaults to 60% of the high water mark (minimum 1).
     *
     * @throws LogicException If high water mark exceeds capacity, or resume
     *      threshold exceeds high water mark.
     */
    public function __construct(
        private int $capacity,
        private int $highWaterMark,
        private ?int $resumeThreshold = null,
    ) {
        if ($this->highWaterMark > $this->capacity) {
            throw new LogicException('Buffer high water mark cannot exceed capacity.');
        }

        $this->resumeThreshold = $this->resumeThreshold ?? max(1, (int) floor($this->highWaterMark * 0.6));

        if ($this->resumeThreshold > $this->highWaterMark) {
            throw new LogicException('Buffer resume threshold cannot exceed high water mark.');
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
     * Whether the buffer has fallen below the resume threshold (reads may resume).
     */
    public function belowResumeThreshold(): bool
    {
        return $this->count() < $this->resumeThreshold;
    }

    /**
     * Whether the buffer can accept a new (non-coalescing) entry.
     */
    public function canAccept(): bool
    {
        return !$this->isFull();
    }

    /**
     * Threshold below which reading resumes after backpressure.
     */
    public function getResumeThreshold(): int
    {
        return $this->resumeThreshold;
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
     * Drain all buffered entries, retry each through the given callable, and
     * return the entries that remain unpersisted after one pass.
     *
     * A return value of `true` from the retry callable means persisted.
     * A return value of `false` means an authoritative rejection (no-op) — not
     * data loss, so the entry is dropped from the unpersisted set.
     * An exception means the entry is retained as unpersisted.
     *
     * @param callable(QuoteDto): bool $retry Called for each drained entry.
     * @return QuoteDto[] Entries that remain unpersisted after the retry pass.
     */
    public function drainAndRetry(callable $retry): array
    {
        $entries = $this->drain();
        $unpersisted = [];

        foreach ($entries as $entry) {
            try {
                $accepted = $retry($entry);
            } catch (\Throwable) {
                $unpersisted[] = $entry;
                continue;
            }

            if (!$accepted) {
                // Authoritative rejection/no-op — not data loss.
                continue;
            }
        }

        return $unpersisted;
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
