# Tradewise — Project Context

## 1. Product Overview

Tradewise is a paper-trading platform inspired by the trading experience of Zerodha Kite.

The platform enables users to explore financial markets and practice trading using virtual funds without risking real money.

Users should be able to monitor market instruments, maintain watchlists, place simulated buy/sell orders, track positions, manage holdings, view portfolio performance and analyze their trading activities.

Tradewise is intended to support multiple financial asset classes, starting with stocks and cryptocurrencies.

The platform must be configurable so that new markets, exchanges, instruments, trading rules and market-data providers can be introduced without major architectural changes.

## 2. Product Objectives

Primary objectives:

1. Provide a realistic paper-trading experience.
2. Support stocks and cryptocurrency trading.
3. Provide a common trading experience across supported asset classes.
4. Maintain accurate virtual balances and trading records.
5. Provide real-time or near-real-time market information through configurable data providers.
6. Provide portfolio, holdings, positions and P&L tracking.
7. Support extensibility for future asset classes and markets.
8. Maintain secure user accounts and isolated user data.

## 3. Technology Stack

| Component | Technology |
|---|---|
| Mobile application | Flutter |
| Backend | PHP 8.4+ / Laravel 13 |
| Database | MySQL 8.0+ |
| API authentication | Laravel Sanctum (Token-based) |
| API architecture | REST |
| AI development assistant | Claude Code |
| Laravel AI tooling | Laravel Boost |
| Source control | Git |

The backend is maintained in a separate Laravel repository named `tradewise-api`.

The Flutter application consumes APIs exposed by the Laravel backend.

## 4. Application Scope

### 4.1 Authentication and User Management

- User registration.
- User login (token-based).
- Logout.
- User profile management.
- Account settings.
- Secure access to user-specific resources.

### 4.2 Market and Instrument Management

- Support multiple asset classes.
- Support stocks and cryptocurrencies.
- Maintain instrument master data.
- Support multiple exchanges and markets.
- Display instrument information.
- Retrieve instrument prices and market information.
- Maintain instrument-specific trading configurations.

### 4.3 Watchlists

- Create and manage watchlists.
- Add and remove instruments.
- Support multiple watchlists per user.
- Display instrument prices and price movements.
- Maintain user-specific watchlist data.

### 4.4 Order Management

- Place buy and sell orders.
- **MVP: MARKET orders only** (LIMIT, STOP_LOSS, STOP_LOSS_MARKET deferred).
- View order history.
- View pending and completed orders.
- Cancel eligible orders (before execution).
- Display order status and execution information.

### 4.5 Trading Engine

- Validate trading requests.
- Validate available virtual funds.
- Evaluate order execution conditions.
- Execute eligible paper-trading orders.
- Generate trade records.
- Update positions and balances.
- Prevent duplicate execution.
- Maintain financial transaction history.

### 4.6 Portfolio and Positions

- Track intraday and delivery exposure using a unified portfolio position model (Net quantity, Average cost, Realized/Unrealized P&L).
- **Position accounting: Weighted-average cost (moving average)**.
- **No short selling** — sell quantity validated against available position.
- View open positions.
- View closed positions.
- View portfolio valuation (per currency, no implicit FX conversion).
- Track trading performance.

### 4.7 Holdings

- Revisit separate holdings only if delivery/investment behavior requires it. Initial version uses unified portfolio positions.
- **Deferred**: Separate `holdings` table with lot-level FIFO cost basis.

### 4.8 Funds and Transactions

- Maintain virtual account balances per currency.
- Support configurable initial paper-trading funds (provisioned via ledger `deposit` transaction).
- Track reserved and available balances.
- Record simulated deposits and withdrawals where applicable.
- Maintain an auditable financial ledger (append-only `account_transactions`).
- **Initially support INR and USDT balances** (USDT required if selected crypto markets use USDT as quote currency). Currency codes stored as `VARCHAR(10)` supporting ISO 4217 and digital asset symbols. No implicit FX conversion. Orders require sufficient funds in the instrument's quote currency.
- **Financial history protected**: No cascade deletes; parent entities deactivated via status flags.

These operations must never be confused with actual bank transfers or real-money brokerage transactions.

### 4.9 Reports and Analytics

- Trade history.
- Order history.
- Portfolio performance.
- Realized P&L.
- Unrealized P&L.
- Trading statistics.
- Performance summaries.

## 5. Supported Asset Classes

### 5.1 Stocks / Equities

The platform should support configurable stock markets and exchanges.

**Proposed Initial Markets (Subject to Market-Data Provider Support)**:
- NSE India.
- BSE India.

US stock exchanges and other equity markets are deferred pending provider evaluation and product prioritization.

Stock trading rules may include:

- Exchange-specific trading sessions.
- Market holidays.
- Price precision.
- Quantity precision.
- Lot sizes.
- Minimum order quantities.
- Supported order types.
- Applicable trading fees.

Do not assume all stock exchanges share identical rules.

### 5.2 Cryptocurrencies

The platform should support configurable cryptocurrency markets and exchanges.

**Initial Crypto Support**: Pending market-data provider identification and supported quote market evaluation. Do not invent provider capabilities. Seed data will be finalized once a provider is selected and its supported trading pairs are confirmed.

Potential instruments include:

- BTC/USDT.
- ETH/USDT.
- BTC/USD.
- Other supported crypto trading pairs.

Crypto trading rules may include:

- 24/7 market availability where applicable.
- Base and quote currencies.
- Fractional quantities.
- Quantity precision.
- Price precision.
- Minimum order quantities.
- Minimum order notional.
- Trading fees.
- Supported order types.

Do not assume all crypto exchanges share identical rules.

### 5.3 Extensibility

The architecture should allow additional asset classes to be introduced in the future.

Examples:

- ETFs.
- Indices.
- Commodities.
- Other eligible financial instruments.

Adding an asset class should not require duplicating the complete trading engine.

## 6. Configurability

The application should avoid hardcoded market-specific assumptions.

Where appropriate, the following should be configurable:

- Asset classes.
- Exchanges.
- Markets.
- Instrument metadata.
- Supported trading pairs.
- Trading sessions.
- Market holidays.
- Price precision.
- Quantity precision.
- Minimum order quantities.
- Lot sizes.
- Minimum order values.
- Supported order types.
- Trading fees.
- Initial virtual funds.
- Supported currencies.
- Market-data providers.

Configuration should be validated and applied consistently by the backend.

Not every configuration needs to be stored in the database. Stable application settings may belong in Laravel configuration files, while dynamic business and market settings may require database-backed configuration.

## 7. Market Data Integration

Market data must be obtained through an independent market-data integration layer.

The trading engine must not be tightly coupled to a specific market-data provider.

The architecture should allow different providers for stocks and cryptocurrencies.

Responsibilities include:

- Instrument synchronization.
- Latest price retrieval.
- Historical price retrieval.
- Quote management.
- Market status.
- Data freshness validation.
- Provider error handling.

Market-data providers and their supported instruments must be configurable.

Do not assume that one provider supports every asset class or exchange.

## 8. High-Level Backend Architecture

Tradewise will initially use a modular monolith architecture.

The backend should separate business responsibilities into logical domains.

Expected domains:

- Authentication.
- Users.
- Markets.
- Exchanges.
- Instruments.
- Market Data.
- Watchlists.
- Orders.
- Trading Engine.
- Trades.
- Portfolio.
- Positions.
- Holdings.
- Funds.
- Transactions.
- Reports.

Domains may interact through well-defined services, actions or application interfaces.

Avoid unnecessary microservices and distributed-system complexity.

## 9. Business and Financial Principles

- All trading activity is simulated.
- No real financial transactions are executed.
- Every user has an isolated virtual trading account.
- Financial records must remain consistent.
- Order execution must be atomic.
- Balances must never be deducted twice.
- Every financial movement must be traceable.
- Historical trade records must be preserved.
- Financial calculations must use decimal-safe arithmetic.
- Client applications must never determine authoritative execution prices or balances.

## 10. Current Project Status

### Completed

- Flutter application UI has been developed.
- Laravel 13 backend project created.
- Project repository initialized and committed to Git.
- Required initial Laravel dependencies installed.
- MySQL database connection configured.
- Laravel Sanctum installed.
- Laravel Boost installed.
- **Authentication APIs implemented (2026-12-07):**
  - `POST /api/v1/register` — user registration with Bearer token response
  - `POST /api/v1/login` — user login with Bearer token response
  - `POST /api/v1/logout` — revokes current token
  - `GET /api/v1/me` — returns authenticated user
  - `PATCH /api/v1/me` — updates name and email
  - Rate limiting: register (3/min), login (5/min) by IP
  - 15 feature tests passing

- **Auth API Standardization & Enhancements (2026-12-08):**
  - Standardized JSON response envelope: `{status, message, data, errors?}` for all API endpoints
  - Centralized exception handling in `bootstrap/app.php`: auth, validation, rate-limit, not-found, server errors
  - Removed nested `user` key from register/login/profile responses; user fields + token fields returned directly in `data`
  - Sanctum token expiration set to 24 hours (1440 min) via `config/sanctum.php`
  - Register/login responses include `expires_at` (ISO 8601 in IST) and `expires_in` (seconds)
  - API timestamps serialized in Asia/Kolkata (IST) with `+05:30` offset using global `format_ist()` helper
  - Unauthenticated API requests return JSON 401 `{status:false, message:"Unauthenticated.", data:null}` — no redirect
  - 40 total tests passing (38 auth tests + 2 example tests)

### Pending

- Finalize backend architecture.
- Finalize database design.
- Define trading-engine business rules.
- Implement market and instrument management.
- Implement market-data integrations.
- Implement watchlists.
- Implement order management.
- Implement paper-trading execution.
- Implement portfolio, holdings and funds.
- Implement reporting and analytics.

## 11. Scope Boundaries

The initial product is a paper-trading application.

The following are outside the initial scope unless explicitly approved:

- Real brokerage order execution.
- Actual financial transfers.
- Live investment accounts.
- Real-money settlement.
- Production brokerage integrations.

Market-data integrations may use external providers, subject to their availability, capabilities, pricing and licensing.

## 12. Confirmed MVP Decisions (Schema Finalized)

The following decisions are **confirmed** and reflected in the database schema and trading engine specification. No further decisions block MVP implementation.

- **Initial supported stock exchanges**: NSE and BSE proposed, subject to market-data provider support (reference data in `exchanges` table).
- **Initial supported crypto exchanges**: Binance (exchange record seeded; market `SPOT` for Crypto Spot seeded).
- **Market-data providers**: Binance provider seeded (`code: binance`, base_url `https://api.binance.com`, supports `crypto` asset class, REST config with `/api/v3` base path). Stock market-data provider remains pending.
- **Supported order types**: **MARKET only** for MVP. LIMIT, STOP_LOSS, STOP_LOSS_MARKET deferred.
- **Order execution methodology**: Simulated instant market orders (all-or-nothing), atomic transaction with lock ordering.
- **Partial-fill support**: **MVP = No** (all-or-nothing).
- **Trading fees and charges**: **MVP = Zero fees** (`trades.fees = 0`). No fee configuration JSON. Framework deferred.
- **Initial virtual balance and supported currencies**: INR and USDT (USDT if crypto markets require it). Currency codes `VARCHAR(10)`. No implicit FX conversion. Provisioned via ledger `deposit` transaction.
- **Short selling**: **MVP = Not allowed** — sell qty validated ≤ position net_qty. Margin trading deferred.
- **Intraday versus delivery trading behaviour**: Unified `positions` with weighted-average cost. Separate `holdings` deferred.
- **Market-session and holiday handling**: Deferred (`market_sessions`, `market_holidays` tables deferred). Execution rejects stale/unavailable quotes via `markets.quote_freshness_threshold_seconds` (default 5s).
- **Supported portfolio accounting methodology**: Weighted-average cost (moving average) — formulas documented in TRADING_ENGINE.md §8.1.
- **Execution pricing mode**: Per-trading-account `execution_pricing_mode` enum (`BID_ASK` default, `LAST_TRADED_PRICE`) controls MARKET order price selection.
- **Latest quote cache**: `market_quotes` table stores replaceable latest WebSocket quote per instrument+provider (not append-only history). Indexed on receive times for freshness queries.

All blocking decisions resolved. Schema ready for migration generation.

### Phase 1 (Binance Spot Foundation) — Completed 2026-12-10

- **Migrations executed (batch 2)**: `execution_pricing_mode` on `trading_accounts`; `is_tradable`, `market_min_qty`, `market_max_qty`, `market_step_size` on `instruments`; `provider_status`, `last_synced_at`, `sync_status` on `provider_instrument_mappings`; new `market_quotes` table.
- **Seeded (executed & verified)**: Binance exchange (`BINANCE`, country `XX`, active), Crypto Spot market (`SPOT` on BINANCE exchange + crypto asset class, 5s freshness, active), Binance market-data provider (`binance`, `https://api.binance.com`, crypto only).
- **NSE/BSE records preserved** unchanged (inactive, pending stock provider).
- **Composer**: `ext-bcmath` declared as required platform dependency.
- **No crypto instruments or provider mappings seeded** — instrument sync is a subsequent phase.
- **Remaining for later phases**: Order execution against cached quotes (Phase 2C). Binance WebSocket integration and quote ingestion into `market_quotes` completed in Phase 2B (2026-12-25).

### Phase 2A (Binance REST API Integration & Instrument Synchronization) — Completed 2026-12-14

- **Binance REST client** (`app/Services/MarketData/Binance/BinanceRestClient.php`): Public `GET /api/v3/exchangeInfo` with configurable base URL, timeouts (3s connect, 10s request), and retry on 5xx/429/connection errors. No API credentials required.
- **Memory-efficient response parsing**: Extracts and parses each symbol object individually from the ~18MB `exchangeInfo` JSON using bracket counting, early-filtering for USDT/SPOT/TRADING, and keeping only needed fields. Avoids full-array decode that would exceed 128MB PHP memory limit.
- **ExchangeInfo parser** (`BinanceExchangeInfoParser.php`): Extracts eligible USDT Spot symbols with `status=TRADING`. Parses `PRICE_FILTER`, `LOT_SIZE`, `MARKET_LOT_SIZE`, `MIN_NOTIONAL`, `NOTIONAL` filters. Decimal values preserved as strings; BCMath used for all comparisons (scale 18). Does NOT use `baseAssetPrecision`/`quoteAssetPrecision` as substitutes for tick/step filters.
- **Symbol data DTOs** (`Data/BinanceSymbolData.php`, `Data/BinanceFilterData.php`): Typed value objects with precision calculation from tick/step sizes.
- **Sync service** (`BinanceInstrumentSyncService.php`): Creates/updates `instruments` and `provider_instrument_mappings` in DB transactions. Marks instruments `is_tradable=true` only when explicitly curated via CLI.
  - **Provider mapping metadata** (`provider_status`, `sync_status`, `last_synced_at`) is allowed to change during synchronization.
  - **Internal instrument identity and financial history** (`instruments`, `trades`, `positions`, `orders`, and related records) are NEVER deleted or modified solely because a provider symbol is absent from `exchangeInfo`.
  - Instruments with financial history are preserved — only provider mapping metadata is updated.
- **Conservative delisted/suspended handling**: Binance `exchangeInfo` only returns active symbols; cannot distinguish permanent delisting from temporary suspension. Absent symbols are marked provider_status `NOT_FOUND` (non-definitive), not `DELISTED`. `DELISTED` is reserved for manual confirmation only. `--handle-delisted` returns a `review_required` list for manual verification. Does NOT auto-change instrument `status` or `is_tradable`. Never deletes records or modifies instruments with financial history.
- **CLI command** (`binance:sync-instruments`):
  - `--list`: Display all eligible USDT Spot symbols in table format (541 at time of implementation — undated point-in-time observation, not a fixed expected count)
  - `--select=BTCUSDT,ETHUSDT,BNBUSDT,...`: Sync curated subset (comma-separated or repeated `--select` flags)
  - `--dry-run`: Preview without changes
  - `--handle-delisted`: Update provider status for symbols absent from Binance; returns `review_required` list (`NOT_FOUND` for absent symbols, `DELISTED` reserved for manual confirmation)
  - `--all`: Sync all eligible (requires confirmation, not recommended)
- **Curated symbol list** (`config/binance_curated_symbols.php`): Proposed list of 50 liquid, established USDT Spot pairs selected from eligible candidates. Configuration-only — no database change. Not automatically synchronized; requires explicit `--select` invocation with `--dry-run` review first.
- **Configuration** (`config/binance.php`): Base URL, base path, timeouts, quote currencies (`['USDT']`), eligible statuses (`['TRADING']`), market types (`['SPOT']`) — all env-configurable.
- **Models created**: `AssetClass`, `Exchange`, `Market`, `MarketDataProvider`, `Instrument`, `ProviderInstrumentMapping`, `Order`, `Trade`, `Position`, `TradingAccount` (decimal casts on all financial columns).
- **Tests**: 22 new tests in `tests/Feature/BinanceInstrumentSyncTest.php` covering parsing, eligibility filters, REST client (success/error/retry/timeout), sync lifecycle (create/update/skip/preserve), delisted handling (NOT_FOUND vs DELISTED semantics, suspended reinstatement, financial history preservation), curated list validation, dry-run no-changes, precision cap. **All 64 tests passing (42 existing + 22 new), 360 assertions**. No live Binance calls in tests (Http::fake).
- **No migrations created or executed**. No schema changes. No destructive commands run.
- **Actual curated synchronization completed 2026-12-24**: 48 instruments created, 2 pre-existing instruments updated, 50 total instruments and 50 provider mappings in the `tradewise` MySQL database. All 50 instruments marked `is_tradable=true`, `status='active'`. No records deleted or modified in `orders`, `trades`, `positions`, `account_transactions`, or `balance_reservations`.

### Phase 2B (Binance Spot WebSocket Quote Ingestion) — Completed 2026-12-25

- **WebSocket client**: `amphp/websocket-client` v2.0.2 (async WebSocket client based on Amp / Revolt event loop). Replaced incompatible `ratchet/pawl` dependency (psr7 conflict). **No downgrades to existing dependencies**; `guzzlehttp/psr7` remains at 3.6.0.
- **Configuration** (`config/binance_websocket.php`): Combined-stream endpoint URL, 50 curated USDT Spot symbols (100 streams: 50×bookTicker + 50×aggTrade), reconnect backoff/jitter, shutdown grace period (default 30s), buffer capacity (100), idle/ping timeouts, provider code.
- **Model** (`app/Models/MarketQuote.php`): Eloquent model for existing `market_quotes` table (no migration — table already exists). Decimal casts on price/qty columns.
- **Quote DTO** (`app/Services/MarketData/QuoteDto.php`): Immutable decimal-string DTO (symbol, quoteGroup, fields, orderingToken, eventTime, receiveTime, source).
- **Quote Buffer** (`app/Services/MarketData/QuoteBuffer.php`): Bounded coalescing buffer (capacity 100), coalescing key = (instrument_id, quote_group), exact-update removal semantics, retry/backoff support.
- **Quote Repository** (`app/Services/MarketData/QuoteRepository.php`): Atomic conditional upsert using MySQL `INSERT … ON DUPLICATE KEY UPDATE` with row alias (`AS new`), positional `?` placeholders (MySQL PDO rejects repeated named parameters). Bid/ask and last-trade groups update independently via separate CASE conditions gated by flag parameters. Ordering-token columns assigned LAST so every acceptance condition compares against original stored values. NULL-token semantics handled. `COALESCE(last_event_time, 0)` tiebreaker for last-trade ordering. `updated_at` refreshed only on accepted writes.
- **WebSocket Client** (`app/Services/MarketData/Binance/BinanceWebSocketClient.php`): Thin AMPHP wrapper — connect, ping/pong, pause/resume, close, reconnect with backoff.
- **WebSocket Consumer** (`app/Services/MarketData/Binance/BinanceWebSocketConsumer.php`): Message loop — decode, route, validate, map symbol→instrument, delegate to repository/buffer, handle errors.
- **Artisan Command** (`app/Console/Commands/BinanceIngestQuotesCommand.php`): `binance:ingest-quotes` — loads instruments from MySQL, starts consumer, signal handling (SIGTERM/SIGINT), shutdown grace period.
- **Service Provider** (`app/Providers/AppServiceProvider.php`): Container bindings for QuoteRepository + WebSocket client; command registration.
- **Tests**: 25 tests in `tests/Feature/BinanceWebSocketQuoteIngestionTest.php` (23 `@group mysql`, 2 portable). **All 23 MySQL-specific tests pass against MySQL 8.0.46 on `tradewise_test` database (NOT `tradewise`).** 96 assertions.
- **Test Configuration**: `phpunit.mysql.xml` (MySQL config, `tradewise_test` database) and `.env.testing.mysql` (testing env vars) created — separate from the app `tradewise` database.
- **Dependency Report**: `amphp/websocket-client:^2.0` installed (v2.0.2). Transitive deps: `amphp/amp ^3`, `amphp/byte-stream ^2.1`, `revolt/event-loop ^1||^0.2`, all PHP >=8.1 compatible. PHP 8.3.35, Laravel 13.17, ext-bcmath. `composer audit` reports 43 pre-existing advisories across 10 packages (`guzzlehttp/guzzle`, `laravel/framework`, `league/commonmark`, `nesbot/carbon`, `symfony/error-handler`, `symfony/http-foundation`, `symfony/http-kernel`, plus 3 others); **none** are associated with `amphp/websocket-client` or its transitive dependencies, and none are newly introduced by Phase 2B. `guzzlehttp/psr7` NOT downgraded (remains 3.6.0).
- **No migrations**, **no new tables**, **no Redis/queues**, **no schema changes**, **no live ingestion**, **no write to app `tradewise` DB**, **no order/balance/ledger logic modified**.

### Phase 2C (Provider-Independent Quote Retrieval and REST Fallback) — Completed 2026-12-27

- **Interface** (`app/Services/MarketData/QuoteProviderInterface.php`): `getQuote(int $instrumentId, string $pricingMode, string $side): QuoteResult`. Provider-independent; validates pricing mode (`BID_ASK`/`LAST_TRADED_PRICE`) and side (`buy`/`sell`).
- **Implementation** (`app/Services/MarketData/Binance/BinanceQuoteProvider.php`): WebSocket `market_quotes` cache primary source; Binance REST fallback (bookTicker for BID_ASK, ticker/price for LAST_TRADED_PRICE).
- **Result DTO** (`app/Services/MarketData/QuoteResult.php`): Immutable, all decimals as strings, nullable optional fields, distinct local receive timestamp vs provider event timestamp.
- **REST client** (`app/Services/MarketData/Binance/BinanceRestQuoteClient.php`): 2s connect / 5s read timeouts; wraps Laravel HTTP exceptions as `QuoteProviderException`.
- **Circuit breaker** (`app/Services/MarketData/CircuitBreaker.php`): Cache-backed (existing `cache`/`cache_locks` tables, no new migrations, no Redis). CLOSED → OPEN after 5 consecutive failures → 60s cooldown → HALF_OPEN single probe (atomic `add()` lock with TTL). Endpoint-specific (`binance:bookTicker`, `binance:tickerPrice`).
- **Side-specific completeness**: BID_ASK BUY requires valid Ask; BID_ASK SELL requires valid Bid; LAST_TRADED_PRICE requires valid Last. Opposite side missing does NOT invalidate requested-side quote.
- **Freshness**: vs `markets.quote_freshness_threshold_seconds` using `bid_ask_receive_time` (BID_ASK) or `last_receive_time` (LTP); invalid/future receive timestamps rejected.
- **Ephemeral REST results**: never written to `market_quotes`.
- **No PHP floats**: `bccomp()` comparisons at scale 10; no `float`/`double`.
- **Exceptions** (`app/Services/MarketData/Exceptions/*`): `QuoteProviderException`, `QuoteUnavailableException`, `CircuitBreakerOpenException`, `InvalidQuoteException`.
- **Config** (`config/binance.php`): quote endpoints, quote timeouts (2s/5s), circuit breaker settings (5 failures, 60s cooldown).
- **DI** (`app/Providers/AppServiceProvider.php`): singleton bindings for `QuoteProviderInterface`, `CircuitBreaker`, `BinanceRestQuoteClient`.
- **Tests**:
  - Unit: `tests/Unit/QuoteResultTest.php`, `CircuitBreakerTest.php`, `BinanceRestQuoteClientTest.php`, `BinanceQuoteProviderTest.php` — 22 passing.
  - Feature (`@group mysql`): `tests/Feature/BinanceQuoteProviderTest.php` — 11 passing against `tradewise_test`.
- **No migrations**, **no new tables**, **no Redis/queues**, **no live WebSocket startup**, **no order/balance/ledger logic modified**.

### Phase 2D — Market Data Reliability Corrections — Completed 2026-12-29

Reliability corrections applied to the Binance Spot WebSocket quote ingestion path before any live verification. No live Binance connection; no writes to the `tradewise` database; tests target `tradewise_test` only.

- **Database exception classification** (`DatabaseExceptionClassifier.php`): `final` class classifies `QueryException` as `transient` or `permanent`. Transient: SQLSTATE `08S01`/`08003`/`08004`, or `HY000` with MySQL driver codes 2006/2013/1205/1213. Permanent: everything else.
- **Consumer exception handling** (`BinanceWebSocketConsumer::processMessage()`): transient DB exceptions retain the latest valid quote in the buffer and continue reading; logical rejections (`upsertQuote === false`, stale/equal/NULL token) are NOT buffered; permanent DB errors are rethrown as fatal. Logs carry SQLSTATE only — no credentials or connection details.
- **Quote buffer backpressure** (`QuoteBuffer.php`): `resumeThreshold` (default 60% of high water mark, min 1); `atHighWaterMark()`/`belowResumeThreshold()`/`canAccept()`; `drainAndRetry()` returns unpersisted entries after one pass. `add()` throws on hard capacity — **no silent eviction**. Coalescing keeps the higher ordering token per key; bid/ask and last-trade groups independent.
- **Backpressure in message loop**: at high water mark, retry buffered updates once; if still full after retry, hard-fail rather than silently dropping. Pausing `receive()` does not interfere with AMPHP automatic server Ping→Pong handling (verified from installed source).
- **Reconnection**: `QuoteRepository::reloadOrderingTokens()` called after every successful `connect()` so skip-stale tokens reflect current DB state. MySQL remains authoritative.
- **Graceful shutdown** (`flushBufferOnShutdown()`): tracks `persisted`, `rejected` (authoritative no-op — not data loss), and `unpersisted` counters. Exits non-zero when valid buffered updates remain unpersisted.
- **Config** (`config/binance_websocket.php`): added `buffer.resume_threshold` (default 48) and `retry.delay_seconds` (default 1.0).
- **DI** (`AppServiceProvider.php`): bound `DatabaseExceptionClassifier` singleton; wired into consumer; passed resume threshold to `QuoteBuffer`.
- **Tests**: Unit `DatabaseExceptionClassifierTest` — 13 passing. Feature (`@group mysql`): extended `BinanceWebSocketQuoteIngestionTest`. `DatabaseNameCheckTest` — read-only gate asserting `getDatabaseName() === 'tradewise_test'`. MySQL suite: **148/148 passed**. SQLite unit suite: **35/35 passed**.
- **Known limitation**: If the database remains unavailable throughout the shutdown grace period, retained in-memory updates can be lost — delivery is not guaranteed because there is no durable message queue.

