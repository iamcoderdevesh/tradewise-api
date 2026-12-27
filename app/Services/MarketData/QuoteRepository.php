<?php

namespace App\Services\MarketData;

use Illuminate\Database\ConnectionInterface;

class QuoteRepository
{
    private const PROVIDER_CODE = 'binance';

    /** @var array<string, int> symbol (lowercase) -> instrumentId */
    private array $symbolToInstrumentId = [];

    /** @var array<string, string|null> instrumentId -> current bid_ask_update_id from DB */
    private array $cachedBidAskTokens = [];

    /** @var array<string, string|null> instrumentId -> current last_trade_id from DB */
    private array $cachedLastTradeTokens = [];

    public function __construct(
        private ConnectionInterface $db,
    ) {
    }

    /**
     * Load the symbol -> instrumentId mapping from the database for all active
     * Binance Spot instruments. Call this at startup.
     *
     * @return void
     */
    public function loadSymbolMap(): void
    {
        $rows = $this->db->table('instruments as i')
            ->join('provider_instrument_mappings as pim', 'pim.instrument_id', '=', 'i.id')
            ->join('market_data_providers as mdp', 'mdp.id', '=', 'pim.market_data_provider_id')
            ->join('markets as m', 'm.id', '=', 'i.market_id')
            ->where('mdp.code', self::PROVIDER_CODE)
            ->where('m.code', 'SPOT')
            ->where('i.is_tradable', true)
            ->select('i.id as instrument_id', 'pim.provider_symbol as symbol')
            ->distinct()
            ->get();

        $this->symbolToInstrumentId = [];
        foreach ($rows as $row) {
            $this->symbolToInstrumentId[strtolower((string) $row->symbol)] = (int) $row->instrument_id;
        }

        $this->reloadOrderingTokens();
    }

    /**
     * Resolve a Binance symbol (case-insensitive) to its instrument ID.
     *
     * @return int|null
     */
    public function instrumentId(string $symbol): ?int
    {
        return $this->symbolToInstrumentId[strtolower($symbol)] ?? null;
    }

    /**
     * Reload ordering tokens from market_quotes (after restart/reconnect).
     * These are used only as a skip-stale optimization; MySQL is authoritative.
     *
     * @return void
     */
    public function reloadOrderingTokens(): void
    {
        $rows = $this->db->table('market_quotes')
            ->where('provider_code', self::PROVIDER_CODE)
            ->select('instrument_id', 'bid_ask_update_id', 'last_trade_id')
            ->get();

        $this->cachedBidAskTokens = [];
        $this->cachedLastTradeTokens = [];
        foreach ($rows as $row) {
            $this->cachedBidAskTokens[(string) $row->instrument_id] = $row->bid_ask_update_id;
            $this->cachedLastTradeTokens[(string) $row->instrument_id] = $row->last_trade_id;
        }
    }

    /**
     * Skip-stale check: returns true if the incoming update is definitely not
     * newer than the stored token for its group. MySQL remains authoritative;
     * this is purely an optimization to avoid needless upserts.
     *
     * @param int $instrumentId
     * @param string $quoteGroup 'bid_ask' or 'last_trade'
     * @param string|null $orderingToken
     * @param int|null $eventTime (for last_trade tiebreaker)
     * @return bool True if the update should be skipped (stale or equal).
     */
    public function isStale(int $instrumentId, string $quoteGroup, ?string $orderingToken, ?int $eventTime = null): bool
    {
        if ($orderingToken === null) {
            return false;
        }

        $idKey = (string) $instrumentId;

        if ($quoteGroup === 'bid_ask') {
            $stored = $this->cachedBidAskTokens[$idKey] ?? null;
            return $stored !== null && bccomp($orderingToken, $stored, 0) <= 0;
        }

        if ($quoteGroup === 'last_trade') {
            $storedToken = $this->cachedLastTradeTokens[$idKey] ?? null;
            if ($storedToken === null) {
                return false;
            }
            $cmp = bccomp($orderingToken, $storedToken, 0);
            if ($cmp < 0) {
                return true;
            }
            if ($cmp > 0) {
                return false;
            }
            // Equal trade ID: compare event time tiebreaker.
            $storedEventTime = $this->getStoredLastEventTime($idKey);
            if ($storedEventTime === null) {
                // Stored event time NULL but incoming has one -> not stale.
                return $eventTime === null;
            }
            return $eventTime === null || $eventTime <= $storedEventTime;
        }

        return true;
    }

    /**
     * Atomic conditional upsert. Bid/ask and last-trade groups update
     * independently; ordering-token columns are assigned last so every
     * acceptance condition compares against original stored values.
     *
     * Returns true if data was actually changed (accepted), false if the
     * upsert was a complete no-op (rejected: stale or equal token).
     *
     * @return bool
     */
    public function upsertQuote(int $instrumentId, QuoteDto $dto): bool
    {
        $isBidAsk = $dto->isBidAsk();
        $isLastTrade = $dto->isLastTrade();

        $incomingToken = $dto->orderingToken;
        $incomingEventTime = $dto->eventTime;

        $dataColumns = $dto->fields;

        // NULL ordering tokens are never accepted: an INSERT would always
        // succeed for a new row, so we must reject up front. MySQL is the
        // authoritative ordering guard for non-null tokens.
        if ($incomingToken === null) {
            return false;
        }

        // ===== VALUES bindings (must match INSERT column order exactly) =====
        $valuesBindings = [];

        $valuesBindings[] = $instrumentId;              // instrument_id
        $valuesBindings[] = self::PROVIDER_CODE;        // provider_code

        foreach (['bid_price', 'bid_quantity', 'ask_price', 'ask_quantity'] as $col) {
            $valuesBindings[] = $isBidAsk ? ($dataColumns[$col] ?? null) : null;
        }

        $valuesBindings[] = $isBidAsk ? $incomingToken : null;         // bid_ask_update_id
        $valuesBindings[] = $dto->receiveTime;                         // bid_ask_receive_time
        $valuesBindings[] = $dto->source;                              // bid_ask_source

        foreach (['last_price', 'last_quantity'] as $col) {
            $valuesBindings[] = $isLastTrade ? ($dataColumns[$col] ?? null) : null;
        }

        $valuesBindings[] = $isLastTrade ? $incomingEventTime : null;    // last_event_time
        $valuesBindings[] = $isLastTrade ? ($dataColumns['last_trade_time'] ?? null) : null; // last_trade_time
        $valuesBindings[] = $isLastTrade ? $incomingToken : null;      // last_trade_id
        $valuesBindings[] = $isLastTrade ? $dto->receiveTime : null;   // last_receive_time
        $valuesBindings[] = $isLastTrade ? $dto->source : null;        // last_source

        // ===== SET clause bindings (after VALUES bindings) =====
        $setBindings = [];
        $assignments = [];

        $isBidAskFlag = $isBidAsk ? 1 : 0;
        $isLastTradeFlag = $isLastTrade ? 1 : 0;

        // Helper: append a ba-condition's placeholder values.
        // Condition: $isBidAsk AND ((stored IS NULL AND ? IS NOT NULL) OR (? > stored)).
        $baConditionPlaceholders = function () use (&$setBindings, $incomingToken, $isBidAskFlag): void {
            $setBindings[] = $isBidAskFlag;          // gate: is this a bid/ask DTO?
            $setBindings[] = $incomingToken;         // IS NOT NULL
            $setBindings[] = $incomingToken;         // >
        };

        // Helper: append an lt-condition's placeholder values.
        // Condition: $isLastTrade AND ((stored IS NULL AND ? IS NOT NULL) OR (? > stored) OR (? = stored AND ? > stored_event_time)).
        $ltConditionPlaceholders = function () use (&$setBindings, $incomingToken, $incomingEventTime, $isLastTradeFlag): void {
            $setBindings[] = $isLastTradeFlag;       // gate: is this a last-trade DTO?
            $setBindings[] = $incomingToken;         // IS NOT NULL
            $setBindings[] = $incomingToken;         // >
            $setBindings[] = $incomingToken;         // =
            $setBindings[] = $incomingEventTime;     // >
        };

        // 1. bid/ask data columns (gated on baCond)
        foreach (['bid_price', 'bid_quantity', 'ask_price', 'ask_quantity'] as $col) {
            $baConditionPlaceholders();      // condition: gate, ? IS NOT NULL, ? >
            $setBindings[] = $dataColumns[$col] ?? null; // THEN value
            $assignments[] = $col . ' = CASE WHEN ('
                . '? = 1 AND (market_quotes.bid_ask_update_id IS NULL AND ? IS NOT NULL'
                . ' OR ? > market_quotes.bid_ask_update_id))'
                . ' THEN ? ELSE market_quotes.' . $col . ' END';
        }

        // 2. bid/ask receive columns
        $baConditionPlaceholders();
        $setBindings[] = $dto->receiveTime; // THEN receive_time
        $assignments[] = 'bid_ask_receive_time = CASE WHEN ('
            . '? = 1 AND (market_quotes.bid_ask_update_id IS NULL AND ? IS NOT NULL'
            . ' OR ? > market_quotes.bid_ask_update_id))'
            . ' THEN ? ELSE market_quotes.bid_ask_receive_time END';

        $baConditionPlaceholders();
        $setBindings[] = $dto->source; // THEN source
        $assignments[] = 'bid_ask_source = CASE WHEN ('
            . '? = 1 AND (market_quotes.bid_ask_update_id IS NULL AND ? IS NOT NULL'
            . ' OR ? > market_quotes.bid_ask_update_id))'
            . ' THEN ? ELSE market_quotes.bid_ask_source END';

        // 3. updated_at (gated on baCond OR ltCond, before ordering tokens so it
        // compares against original stored values, not yet-assigned tokens)
        $baConditionPlaceholders();      // ba: gate, ? IS NOT NULL, ? >
        $ltConditionPlaceholders();      // lt: gate, ? IS NOT NULL, ? >, ? =, ? >
        $assignments[] = 'updated_at = CASE WHEN ('
            . '(? = 1 AND (market_quotes.bid_ask_update_id IS NULL AND ? IS NOT NULL OR ? > market_quotes.bid_ask_update_id))'
            . ' OR '
            . '(? = 1 AND (market_quotes.last_trade_id IS NULL AND ? IS NOT NULL OR ? > market_quotes.last_trade_id OR (? = market_quotes.last_trade_id AND ? > COALESCE(market_quotes.last_event_time, 0))))'
            . ') THEN CURRENT_TIMESTAMP(3) ELSE market_quotes.updated_at END';

        // 4. bid/ask ordering token (last in bid/ask group)
        $baConditionPlaceholders();
        $setBindings[] = $incomingToken; // THEN token
        $assignments[] = 'bid_ask_update_id = CASE WHEN ('
            . '? = 1 AND (market_quotes.bid_ask_update_id IS NULL AND ? IS NOT NULL'
            . ' OR ? > market_quotes.bid_ask_update_id))'
            . ' THEN ? ELSE market_quotes.bid_ask_update_id END';

        // 5. last-trade data columns (gated on ltCond)
        if ($isLastTrade) {
            foreach (['last_price', 'last_quantity', 'last_trade_time'] as $col) {
                $ltConditionPlaceholders();
                $setBindings[] = $dataColumns[$col] ?? null;
                $assignments[] = $col . ' = CASE WHEN ('
                    . '? = 1 AND (market_quotes.last_trade_id IS NULL AND ? IS NOT NULL'
                    . ' OR ? > market_quotes.last_trade_id'
                    . ' OR (? = market_quotes.last_trade_id'
                    . ' AND ? > COALESCE(market_quotes.last_event_time, 0))))'
                    . ' THEN ? ELSE market_quotes.' . $col . ' END';
            }

            $ltConditionPlaceholders();
            $setBindings[] = $dto->receiveTime;
            $assignments[] = 'last_receive_time = CASE WHEN ('
                . '? = 1 AND (market_quotes.last_trade_id IS NULL AND ? IS NOT NULL'
                . ' OR ? > market_quotes.last_trade_id'
                . ' OR (? = market_quotes.last_trade_id'
                . ' AND ? > COALESCE(market_quotes.last_event_time, 0))))'
                . ' THEN ? ELSE market_quotes.last_receive_time END';

            $ltConditionPlaceholders();
            $setBindings[] = $dto->source;
            $assignments[] = 'last_source = CASE WHEN ('
                . '? = 1 AND (market_quotes.last_trade_id IS NULL AND ? IS NOT NULL'
                . ' OR ? > market_quotes.last_trade_id'
                . ' OR (? = market_quotes.last_trade_id'
                . ' AND ? > COALESCE(market_quotes.last_event_time, 0))))'
                . ' THEN ? ELSE market_quotes.last_source END';
        }

        // 5. last_event_time (gated on ltCond)
        $ltConditionPlaceholders();
        $setBindings[] = $incomingEventTime; // THEN event_time
        $assignments[] = 'last_event_time = CASE WHEN ('
            . '? = 1 AND (market_quotes.last_trade_id IS NULL AND ? IS NOT NULL'
            . ' OR ? > market_quotes.last_trade_id'
            . ' OR (? = market_quotes.last_trade_id'
            . ' AND ? > COALESCE(market_quotes.last_event_time, 0))))'
            . ' THEN ? ELSE market_quotes.last_event_time END';

        // 7. last_trade_id (last in last-trade group)
        $ltConditionPlaceholders();
        $setBindings[] = $incomingToken; // THEN token
        $assignments[] = 'last_trade_id = CASE WHEN ('
            . '? = 1 AND (market_quotes.last_trade_id IS NULL AND ? IS NOT NULL'
            . ' OR ? > market_quotes.last_trade_id'
            . ' OR (? = market_quotes.last_trade_id'
            . ' AND ? > COALESCE(market_quotes.last_event_time, 0))))'
            . ' THEN ? ELSE market_quotes.last_trade_id END';

        $setClause = implode(',' . "\n  ", $assignments);
        $bindings = array_merge($valuesBindings, $setBindings);

        $sql = <<<SQL
INSERT INTO market_quotes
  (instrument_id, provider_code,
   bid_price, bid_quantity, ask_price, ask_quantity,
   bid_ask_update_id, bid_ask_receive_time, bid_ask_source,
   last_price, last_quantity, last_event_time, last_trade_time,
   last_trade_id, last_receive_time, last_source)
VALUES
  (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
AS new
ON DUPLICATE KEY UPDATE
  $setClause
SQL;

        $affected = $this->db->affectingStatement($sql, $bindings);

        $accepted = $affected > 0;

        if ($accepted) {
            $this->updateCachedToken($instrumentId, $dto);
        }

        return $accepted;
    }

    /**
     * Get stored last_event_time for an instrument (for skip-stale tiebreaker).
     *
     * @return int|null
     */
    private function getStoredLastEventTime(string $instrumentId): ?int
    {
        $row = $this->db->table('market_quotes')
            ->where('instrument_id', $instrumentId)
            ->where('provider_code', self::PROVIDER_CODE)
            ->value('last_event_time');

        return $row !== null ? (int) $row : null;
    }

    /**
     * Update in-memory cached tokens after an accepted upsert.
     *
     * @return void
     */
    private function updateCachedToken(int $instrumentId, QuoteDto $dto): void
    {
        $idKey = (string) $instrumentId;

        if ($dto->isBidAsk() && $dto->orderingToken !== null) {
            $current = $this->cachedBidAskTokens[$idKey] ?? null;
            if ($current === null || bccomp($dto->orderingToken, $current, 0) > 0) {
                $this->cachedBidAskTokens[$idKey] = $dto->orderingToken;
            }
        }

        if ($dto->isLastTrade() && $dto->orderingToken !== null) {
            $currentToken = $this->cachedLastTradeTokens[$idKey] ?? null;
            $currentEvent = $this->getStoredLastEventTime($idKey);

            if ($currentToken === null
                || bccomp($dto->orderingToken, $currentToken, 0) > 0
                || (bccomp($dto->orderingToken, $currentToken, 0) === 0
                    && $dto->eventTime !== null
                    && ($currentEvent === null || $dto->eventTime > $currentEvent))) {
                $this->cachedLastTradeTokens[$idKey] = $dto->orderingToken;
            }
        }
    }
}
