# Tradewise — Trading Engine Specification

## 1. Overview

The Tradewise Trading Engine is responsible for processing and executing simulated trading activities.

It must support multiple asset classes, initially:

- Stocks / Equities.
- Cryptocurrencies.

The trading engine must use a common execution architecture while respecting configurable market-specific and instrument-specific trading rules.

All trading operations are simulated. No real brokerage orders or financial transactions are executed.

The engine must prioritize:

- Financial accuracy.
- Data consistency.
- Atomic execution.
- Idempotency.
- Auditability.
- Configurability.
- Extensibility.

## 2. Architectural Principles

The trading engine must remain independent of:

- HTTP controllers.
- Flutter application logic.
- Specific exchanges.
- Specific market-data providers.
- Asset-class-specific presentation logic.

Use dedicated domain services and actions for trading operations.

Expected logical responsibilities:

- Order Validation.
- Order Management.
- Order Execution.
- Market Data Resolution.
- Funds Management.
- Balance Reservation.
- Trade Generation.
- Position Management.
- Holdings Management.
- P&L Calculation.
- Trading Configuration Resolution.

These responsibilities may initially reside within the same Laravel application.

Do not introduce microservices unless explicitly approved.

## 3. Asset-Class Support

### 3.1 Common Trading Engine

Stocks and cryptocurrencies must use common trading concepts:

- Buy and sell sides.
- Orders.
- Trades.
- Execution prices.
- Quantities.
- Trading fees.
- Account balances.
- Positions.
- Portfolio valuation.
- Profit and loss.

Common functionality must not be duplicated between asset classes.

### 3.2 Configurable Asset-Specific Rules

The engine must resolve applicable trading rules based on:

- Asset class.
- Exchange.
- Market.
- Instrument.
- Trading account.
- Applicable trading configuration.

Potential configuration parameters:

- Supported order types.
- Trading sessions.
- Market timezone.
- Price precision.
- Quantity precision.
- Minimum order quantity.
- Quantity step size.
- Lot size.
- Minimum order notional.
- Applicable fees.
- Trading restrictions.
- Supported order validity.

The exact configuration inheritance and override strategy must be finalized before implementation.

### 3.3 Stock Trading Considerations

Stock trading may require:

- Exchange trading sessions.
- Market opening and closing times.
- Market holidays.
- Exchange-specific quantity rules.
- Lot sizes where applicable.
- Instrument trading status.
- Applicable transaction charges.
- Corporate actions.

### 3.4 Cryptocurrency Trading Considerations

Cryptocurrency trading may require:

- Continuous trading availability where applicable.
- Base and quote currency handling.
- Fractional quantities.
- Exchange-specific quantity precision.
- Minimum order notional.
- Trading pair validation.
- Exchange-specific fee structures.

Do not assume all crypto markets operate identically.

## 4. Order Management

The engine must support order creation, validation, lifecycle management and execution.

### 4.1 Order Attributes

Potential order attributes include:

- Order ID.
- Trading account ID.
- Instrument ID.
- Order side (BUY / SELL).
- Order type.
- Quantity.
- Limit price, where applicable.
- Trigger price, where applicable.
- Order validity.
- Order status.
- Filled quantity.
- Remaining quantity.
- Average execution price.
- Applicable fees.
- Creation timestamp.
- Modification timestamp.
- Execution timestamp.

The final order schema depends on the supported order types.

### 4.2 Initial Order Types (MVP: MARKET Only)

**Confirmed**: MARKET orders only for MVP.

- MARKET — executes instantly against validated server-side quote.
- LIMIT — deferred.
- STOP_LOSS — deferred.
- STOP_LOSS_MARKET — deferred.

Do not assume that every asset class and exchange supports every order type.

### 4.3 Order Lifecycle (MVP: MARKET Only)

The order lifecycle separates **acceptance/validation** from **execution**:

1. **Acceptance Phase** (outside any DB transaction):
   - Order received with client idempotency key (UUID v4 in `Idempotency-Key` header).
   - If idempotency key exists for this `trading_account_id`:
     - Same key + identical payload → return original order response (200).
     - Same key + different payload → return 409 Conflict.
   - Initial validation: user ownership, instrument status, quantity tick alignment, precision.
   - Order persisted with status `pending` and idempotency key stored.

2. **Execution Phase** (Atomic Transaction):
   - Fetch and validate server-side market quote (freshness check) — **outside DB transaction**.
   - Begin database transaction.
   - Lock `account_balances` (buy) or `positions` (sell) via `FOR UPDATE`.
   - Revalidate: instrument active, order still `pending`, sufficient funds/quantity, quote still fresh.
   - Create `balance_reservations` row (buy only), adjust `account_balances`.
   - Create `trade` record with execution price, fees=0, configuration_snapshot.
   - Update `order`: `filled_quantity = quantity`, `remaining_quantity = 0`, `average_price = price`, `status = 'filled'`.
   - Update `position` (weighted-average cost).
   - Settle reservation (buy only): `balance_reservations.status = 'settled'`, adjust `reserved_balance`.
   - Insert `account_transactions` ledger entries (trade settlement, fee=0).
   - Commit transaction.

3. **Failure Handling**:
   - If any step in the execution transaction fails: full rollback. No ledger, balance, reservation, trade, or position changes persisted.
   - The `orders` row (created in Acceptance Phase) remains with `status = 'pending'`.
   - Retry: client resends same idempotency key + payload → server finds existing `pending` order → re-attempts execution from step 2.
   - If quote is stale/invalid on retry: inside transaction, order status updated to `rejected` (with `rejection_reason`), reservation released if any, transaction commits. Order is now terminal.

4. **Cancellation Phase** (separate endpoint):
   - User cancels before execution starts → separate transaction: lock order, validate `pending`, update status to `cancelled`, release any reservation, commit.

**MVP States** (MARKET only):
- `pending`: Accepted, initial validation passed, awaiting execution.
- `filled`: Fully executed; reservation settled to ledger debit.
- `rejected`: System rejected (stale quote, validation failure, insufficient funds); reservation released if created.
- `cancelled`: User cancelled before execution; reservation released if created.

**Deferred**: `partially_filled`, `expired`, DAY/IOC/GTC validity, time-in-force expiry, `open` state (for future LIMIT/STOP orders with distinct reservation phase).

### 4.4 Order Validation

Before accepting an order, validate:

- Authenticated user.
- Trading account ownership.
- Instrument existence.
- Instrument trading status.
- Supported order type.
- Buy/sell side.
- Quantity.
- Quantity precision.
- Minimum quantity.
- Quantity step size.
- Lot-size requirements where applicable.
- Price precision.
- Limit or trigger price requirements.
- Market availability.
- Applicable trading restrictions.
- Available virtual funds or sellable quantity.
- Required market-data availability.

Validation rules must come from the applicable trading configuration.

## 5. Order Execution Engine

Order execution is the central responsibility of the trading engine.

The execution engine must be designed behind an abstraction (e.g., `OrderExecutionService` / `ExecutionEngineInterface`) so that simulated instant execution, paper-trading matching, or external execution can be swapped or enhanced without altering order management.

### 5.1 Simulated Instant Market Orders (MVP)

For the initial paper-trading version, MARKET orders execute via server-side simulated instant execution based on a validated market-data quote. **No intermediate `open` state** — instant execution goes directly from `pending` to `filled`/`rejected` in one atomic transaction.

**Execution Transaction Sequence** (strict order to avoid deadlocks and stale reads):
1. **Fetch & Validate Quote** (outside transaction — **MUST NOT hold any database locks**):
   - Retrieve market quote from provider for the instrument.
   - Validate quote freshness against `markets.quote_freshness_threshold_seconds` (per market, default 5s).
   - Validate bid/ask availability: BUY requires Ask; SELL requires Bid. If bid/ask is zero/negative/missing for the required side, reject order immediately — **no fallback to LTP**.
   - If quote invalid/stale/missing, reject order immediately without acquiring locks.
2. **Begin Database Transaction**.
3. **Lock Ordering** (always in this order to prevent deadlocks):
   - `account_balances` by `trading_account_id`, `currency` (FOR UPDATE) — for BUY orders.
   - `positions` by `trading_account_id`, `instrument_id` (FOR UPDATE) — for SELL orders.
4. **Revalidate Inside Transaction**:
   - Quote timestamp still within freshness threshold.
   - Instrument status still active.
   - Order status still `pending`.
   - BUY: available balance ≥ order value. SELL: position `net_quantity` ≥ order quantity.
5. **Reservation & Balance Adjustment (BUY only)**:
   - Create `balance_reservations` row with `status = 'active'`, `reserved_amount = order value`.
   - Adjust `account_balances`: `available_balance -= reserved_amount`, `reserved_balance += reserved_amount`.
   - SELL orders: no cash reservation; position quantity locked via `positions` row lock.
6. **Create Trade Record**:
   - Execution price = validated quote price (Ask for BUY, Bid for SELL).
   - Fees = 0 (MVP).
   - `configuration_snapshot` = instrument config + market rules (no fee config).
   - Record quote source, quote timestamp, execution timestamp (server time at commit).
7. **Update Order**: `filled_quantity = quantity`, `remaining_quantity = 0`, `average_price = price`, `status = 'filled'`.
8. **Update Position** (weighted-average cost):
   - BUY: `new_avg = ((old_qty × old_avg) + (buy_qty × buy_price)) / (old_qty + buy_qty)`; `net_qty += buy_qty`
   - SELL: `realized_pnl += (sell_price - avg_entry_price) × sell_qty`; `net_qty -= sell_qty`; `avg_entry_price` unchanged
9. **Settle Reservation (BUY only)**:
   - Update `balance_reservations` status `active` → `settled`.
   - Adjust `account_balances`: `reserved_balance -= reserved_amount`.
10. **Insert Ledger Entries** (`account_transactions`):
    - Trade settlement: BUY = debit (notional + fees); SELL = credit (notional - fees). Signed `delta`, running `balance_after` computed under `account_balances` row lock.
    - Fee: debit (MVP: always 0).
    - `posting_key` = deterministic string (`trade:{trade_id}:settlement`, `trade:{trade_id}:fee`) for DB-enforced idempotency.
11. **Commit Transaction**.

If any step fails, full rollback. **No** ledger, balance, reservation, trade, or position changes persisted. The `orders` row (created in Acceptance Phase) remains with `status = 'pending'`. Retry: client resends same idempotency key + payload → server finds existing `pending` order → re-attempts execution from step 2. If quote stale/invalid on retry: inside transaction, update `order.status = 'rejected'` with `rejection_reason`, release any reservation, commit. Order becomes terminal.

**Bid/Ask Selection** (no fallback):
- BUY orders execute against the current valid **Ask** price. If Ask missing → reject.
- SELL orders execute against the current valid **Bid** price. If Bid missing → reject.

**Quote Freshness & Validation**:
- Quote retrieved/verified server-side at execution time. Client-supplied prices strictly rejected.
- Freshness validated against `markets.quote_freshness_threshold_seconds` (default 5s).
- If quote timestamp older than threshold, or required bid/ask zero/negative/missing → reject.
- Quote fetch/validation occurs OUTSIDE database transaction — never fetch remote quotes while holding locks.

**Auditability**:
- `trades` stores: quote source (`quote_source`), quote timestamp (`quote_timestamp`), execution timestamp (`execution_timestamp`), execution price.
- `configuration_snapshot` preserves effective instrument config + market rules at execution.

The engine must validate:
- Market data availability and validity.
- Quote freshness within configured threshold.
- Instrument trading status (active, suspended, closed).
- Available funds (in instrument quote currency) for BUY; sellable position quantity (`net_quantity ≥ order.quantity`) for SELL.
- Fees (MVP: zero).

### 5.2 Limit Orders

A limit order should execute only when the applicable market price satisfies the order's limit-price condition.

Potential conditions:

- BUY LIMIT: Eligible execution price is less than or equal to the limit price.
- SELL LIMIT: Eligible execution price is greater than or equal to the limit price.

The exact matching methodology and price source must be defined before implementation.

### 5.3 Stop Orders

Stop-loss orders require trigger-price evaluation and an explicitly defined activation and execution process.

Do not treat stop orders as simple limit orders.

### 5.4 Execution Price

The execution engine must define:

- Which market-data price is used.
- How stale prices are handled.
- How price timestamps are validated.
- How execution is handled during market closures.
- How price updates trigger eligible pending orders.
- Whether slippage is simulated.
- How fees are calculated.

Never use arbitrary or client-supplied prices to execute trades.

### 5.5 Partial Execution

**MVP Decision: Not supported.** Instant market orders are fully filled or rejected (all-or-nothing execution). The schema supports `partially_filled` state and multiple trades per order for future implementation, but MVP will not generate partial fills.

If supported in a future release, the engine must correctly manage:

- Filled quantity.
- Remaining quantity.
- Multiple execution records.
- Average execution price.
- Funds reserved for remaining quantity.
- Cancellation of remaining quantity.
- Position updates.
- Trade history.

## 6. Funds Management

Each trading account must maintain virtual funds in one or more currencies.

### 6.1 Balance Concepts

- **Total Balance**: Sum of all balances across currencies (for display; not for cross-currency risk).
- **Available Balance (per currency)**: Funds in a specific currency not currently reserved.
- **Reserved Balance (per currency)**: Funds locked for pending orders.
- **Used Margin**: Reserved for future margin trading support (deferred).

The exact accounting model is currency-aware. A buy order in an instrument quoted in USDT requires available USDT balance. An account may hold INR and USDT balances separately.

**MVP Currencies**: Initially support INR and USDT balances (USDT required if selected crypto markets use USDT as quote currency). No implicit FX conversion. Orders require sufficient funds in the instrument's quote currency. Holding USDT requires simulated deposits or trades that generate USDT balances. Cross-currency FX conversion is deferred.

### 6.2 Buy Orders

Before accepting or executing a buy order, validate that the account has sufficient available funds in the instrument's quote currency.

Account for:

- Order value (quantity × limit/market price).
- Applicable fees (in quote currency).
- Existing balance reservations in that currency.
- Other pending financial commitments.

Prevent spending the same virtual funds across concurrent orders (row-level locking on the account balance for the relevant currency).

### 6.3 Sell Orders

Before accepting or executing a sell order, validate that the account has sufficient sellable quantity of the instrument (considering existing positions and pending sell orders).

Prevent selling the same available quantity multiple times.

### 6.4 Balance Updates

Every financial balance movement must be recorded through an auditable transaction mechanism.

Do not update balances without corresponding financial records.

Balance reservations and releases must be handled consistently throughout the order lifecycle.

## 7. Trade Generation

A trade represents an executed portion of an order.

When an order executes:

1. Validate the execution conditions.
2. Determine eligible execution quantity and price.
3. Calculate applicable fees.
4. Record the execution.
5. Generate the corresponding trade record.
6. Update the financial ledger.
7. Update account balances and reservations.
8. Update positions or holdings as applicable.
9. Update the order's execution status.
10. Preserve the execution history.

All related financial changes must be committed atomically.

If any critical operation fails, the entire execution transaction must roll back.

Prevent duplicate trade generation for the same execution.

## 8. Positions and Holdings

Positions and holdings must be clearly distinguished.

### 8.1 Positions (MVP: Unified Portfolio Position Model)

Positions represent trading exposure resulting from executed transactions.

Attributes:
- Trading account.
- Instrument.
- Net quantity (`DECIMAL(28,10)`).
- Average entry price (`DECIMAL(28,10)`, nullable when flat).
- Current price (`DECIMAL(28,10)`, nullable).
- Realized P&L (`DECIMAL(28,10)`, default 0).
- Unrealized P&L (`DECIMAL(28,10)`, default 0).

**MVP Position Accounting: Weighted-Average Cost (Moving Average)**

| Event | Formula |
|-------|---------|
| **Buy (increase long)** | `new_avg = ((old_qty × old_avg) + (buy_qty × buy_price)) / (old_qty + buy_qty)` |
| **Sell (reduce long)** | `realized_pnl += (sell_price - avg_entry_price) × sell_qty`<br>`net_qty -= sell_qty`<br>`avg_entry_price` unchanged |
| **Sell (flip to short)** | **Not allowed in MVP** — sell qty validated ≤ position `net_quantity` |
| **Unrealized P&L** | `unrealized_pnl = (last_price - avg_entry_price) × net_qty` |
| **Position close (sell all)** | `realized_pnl += (sell_price - avg_entry_price) × net_qty`<br>`net_qty = 0`, `avg_entry_price = NULL` |

All calculations use decimal-safe arithmetic (`brick/math` or equivalent). No PHP `float`/`double`.

### 8.2 Holdings

Holdings represent assets retained in an investment portfolio.

The distinction between investment holdings and trading positions must be defined according to the intended product behaviour.

**Deferred**: Separate `holdings` table with lot-level FIFO cost basis. MVP uses unified `positions` for both intraday and delivery.

Avoid duplicate accounting for the same quantity.

### 8.3 Position Updates

Position updates must be derived from executed trades, not directly from order creation.

Support accurate aggregation of multiple buy and sell executions using weighted-average cost methodology.

## 9. P&L Calculations

The engine must support:

### Realized P&L

Profit or loss resulting from completed sell transactions.

### Unrealized P&L

Profit or loss based on open quantity and current eligible market valuation.

### Average Entry Price

Must be calculated using the approved position accounting methodology.

### Portfolio Valuation

Must consider:

- Open positions.
- Holdings.
- Current eligible market prices.
- Applicable currencies.
- Relevant conversion rates, if multi-currency valuation is supported.

All financial calculations must use decimal-safe arithmetic.

The exact accounting methodology, including FIFO or weighted-average cost, must be explicitly approved.

Do not mix different accounting methods across modules.

## 10. Fees and Charges (MVP: Zero Fees)

**Confirmed**: Zero simulated fees for MVP.

- `trades.fees` = `DECIMAL(28,10)` default 0.
- No `fee_breakdown` JSON on trades.
- No `fee_config` JSON on instruments.
- `configuration_snapshot` on trades captures instrument config (tick_size, quantity_step, price_precision, quantity_precision) only — no fee config.

Fee framework (brokerage, exchange charges, platform fees, instrument/order-type/account variations) deferred to post-MVP.

## 11. Atomicity and Concurrency

Financial operations must be safe under concurrent requests.

Important requirements:

- Use database transactions.
- Apply appropriate row-level locking.
- Prevent duplicate order execution.
- Prevent duplicate balance deductions.
- Prevent duplicate sell-quantity reservations.
- Maintain consistent order and trade states.
- Implement idempotency for critical requests.
- Define lock ordering to reduce deadlocks.
- Handle transaction failures safely.

Do not assume that frontend button disabling or API request validation prevents duplicate execution.

The database and backend must enforce financial consistency.

## 12. Idempotency

Critical operations must be designed to handle repeated requests safely.

**MVP Implementation for Order Placement**:
- Client-generated UUID v4 supplied in `Idempotency-Key` header.
- Key scoped to `trading_account_id` (unique per trading account).
- Server computes `request_payload_hash` = SHA-256 hex of canonical JSON payload (`{instrument_id, side, quantity, order_type}` with sorted keys, no whitespace)
- Same key + identical payload hash → return original order response (200/201)
- Same key + different payload hash → return 409 Conflict
- Key + hash retained with order record (`orders.idempotency_key`, `orders.request_payload_hash`)
- No TTL for MVP (keys persist indefinitely)

Examples of idempotent operations:

- Order placement.
- Order execution.
- Order cancellation.
- Financial ledger posting.
- Trade generation.

Where appropriate, support idempotency keys and database uniqueness constraints.

Repeated processing of the same execution must not create duplicate trades or financial movements.

## 13. Market Data Integration

Market data must be independent of the trading engine.

The engine should consume normalized market data through a defined interface.

Potential data requirements:

- Latest price.
- Bid price.
- Ask price.
- Last traded price.
- Price timestamp.
- Market status.
- Data provider.
- Data freshness.

Different asset classes may use different providers.

The engine must define its price-selection and stale-data policies.

Do not directly couple order execution to one provider's SDK or response structure.

## 13A. Quote Retrieval Layer (Phase 2C)

Tradewise uses a provider-independent quote retrieval layer to obtain valid execution quotes for MARKET order execution. The trading engine depends on `QuoteProviderInterface`, not on any provider-specific class.

### Interface
`QuoteProviderInterface::getQuote(int $instrumentId, string $pricingMode, string $side): QuoteResult`

Validates pricing mode (`BID_ASK` or `LAST_TRADED_PRICE`) and side (`buy` or `sell`). Returns an immutable `QuoteResult` with all monetary values as decimal strings.

### Price selection
- `BID_ASK` + `buy` → Ask price.
- `BID_ASK` + `sell` → Bid price.
- `LAST_TRADED_PRICE` + `buy`/`sell` → Last traded price.

The opposite side may be missing without invalidating the requested-side quote (e.g. a BID_ASK BUY quote is valid with only Ask present).

### Source precedence
1. **WebSocket cache (`market_quotes`)** — primary source. Validated for side-specific completeness and freshness against `markets.quote_freshness_threshold_seconds` (default 5s). Uses `bid_ask_receive_time` (BID_ASK) or `last_receive_time` (LAST_TRADED_PRICE); invalid/future receive timestamps are rejected.
2. **Binance REST fallback** — used when the cache quote is missing, incomplete, or stale. `bookTicker` for BID_ASK, `ticker/price` for LAST_TRADED_PRICE. 2s connect / 5s read timeouts. Results are ephemeral and **never written to `market_quotes`**.

### Circuit breaker
Endpoint-specific cache-backed circuit breakers (`binance:bookTicker`, `binance:tickerPrice`) using the existing `cache`/`cache_locks` tables — no new migrations, no Redis. CLOSED → OPEN after 5 consecutive failures → 60s cooldown → HALF_OPEN allows a single atomic probe. Successful probe closes the breaker and resets failures; failed probe reopens for another 60s.

### Exceptions
Provider-independent: `QuoteProviderException` (base), `QuoteUnavailableException` (all sources exhausted), `CircuitBreakerOpenException` (breaker OPEN), `InvalidQuoteException` (invalid mode/side).

### Decimals
All monetary values as strings; `bccomp()` comparisons at scale 10; no PHP `float`/`double`.

## 14. Order Cancellation and Modification

Orders may be cancelled or modified only when their current status and execution history permit it.

Cancellation must:

- Validate order ownership.
- Validate current order status.
- Prevent cancellation of already completed orders.
- Release eligible reserved funds or quantities.
- Record the cancellation event.

Modification must preserve relevant order history and maintain correct financial reservations.

The exact modification rules must be defined for each supported order type.

## 15. Testing Requirements

The trading engine requires comprehensive automated tests.

### Order Tests

- Valid buy order.
- Valid sell order.
- Invalid instrument.
- Invalid quantity.
- Invalid price.
- Unsupported order type.
- Insufficient funds.
- Insufficient sellable quantity.

### Execution Tests

- Market order execution.
- Limit order execution.
- Untriggered limit order.
- Cancelled order.
- Rejected order.
- Duplicate execution.
- Stale market price.
- Market closed.
- Partial execution, if supported.

### Financial Tests

- Correct balance deduction.
- Correct balance release.
- Correct fee calculation.
- Correct trade generation.
- Correct position aggregation.
- Correct average entry price.
- Correct realized P&L.
- Correct unrealized P&L.
- Multi-currency valuation, if supported.

### Concurrency Tests

- Simultaneous buy requests.
- Simultaneous sell requests.
- Duplicate order submissions.
- Concurrent execution of the same pending order.
- Balance reservation conflicts.

Test all applicable stock and cryptocurrency configurations.

## 16. Initial Implementation Boundaries

Implement the trading engine incrementally.

Suggested development order:

1. Trading account and virtual funds.
2. Asset classes, exchanges and instruments.
3. Trading configuration resolution.
4. Market-data abstraction.
5. Order validation.
6. Order creation.
7. Funds reservation.
8. Market-order execution.
9. Trade generation.
10. Position management.
11. Holdings management.
12. P&L calculations.
13. Limit-order execution.
14. Order cancellation and modification.
15. Advanced order types.
16. Reporting and analytics.

The sequence may be adjusted based on finalized product requirements.

## 17. Confirmed MVP Decisions (No Longer Open)

The following decisions are **confirmed** and reflected in the schema and engine specification:

1. **Initial stock exchanges**: NSE, BSE proposed (subject to provider support) — reference data in `exchanges` table.
2. **Initial crypto exchange**: Pending provider selection — schema is provider-independent.
3. **Market-data providers**: Generic `market_data_providers` and `provider_instrument_mappings` in MVP; specific providers are external integration decisions.
4. **Execution price methodology**: Server-side quote, BUY=Ask, SELL=Bid, freshness validated against `markets.quote_freshness_threshold_seconds` (default 5s). No fallback to LTP.
5. **Market-order execution**: Simulated instant execution, all-or-nothing, atomic transaction with lock ordering (balances → positions).
6. **Limit-order matching**: Deferred.
7. **Partial-fill support**: MVP = No (all-or-nothing).
8. **Supported order types**: MVP = MARKET only. LIMIT, STOP_LOSS, STOP_LOSS_MARKET deferred.
9. **Intraday/delivery**: Unified `positions` model (weighted-average cost). Separate `holdings` deferred.
10. **Short selling**: MVP = Not allowed (sell qty ≤ net_qty).
11. **Margin/leverage**: Deferred.
12. **Position accounting**: Weighted-average cost (moving average) — formulas in Section 8.1.
13. **Fee calculation**: MVP = Zero. Framework deferred.
14. **Initial virtual funds**: Configurable via `PAPER_TRADING_INITIAL_BALANCE` env, provisioned via ledger `deposit` transaction.
15. **Supported account currencies**: INR and USDT (USDT if crypto uses USDT quote). Currency codes `VARCHAR(10)`. No implicit FX conversion.
16. **Market holidays/sessions**: Deferred (`market_sessions`, `market_holidays` tables deferred). Execution rejects stale/unavailable quotes via freshness threshold.
17. **Slippage simulation**: Not in MVP (executes at validated quote price).
18. **Currency conversion**: Deferred (no implicit conversion).

All blocking decisions are resolved. No further approvals needed for MVP schema generation.

## 18. Definition of Done

A trading-engine feature is complete only when:

- Business rules are implemented correctly.
- Input validation is complete.
- Financial calculations are decimal-safe.
- Database operations preserve consistency.
- Concurrent execution has been considered.
- Relevant automated tests pass.
- API responses are compatible with the frontend.
- Relevant documentation is updated.
- No unrelated functionality is broken.