# Tradewise — Project Context & Session Handover

**Last Updated:** 2026-12-29 (Phase 2D reliability corrections complete)

---

## 1. Project Overview

- **Application:** Tradewise — a paper-trading platform inspired by Zerodha Kite.
- **Frontend:** Flutter (mobile application).
- **Backend:** Laravel 13 (PHP 8.4+), REST API under `/api/v1`.
- **Database:** MySQL 8.0+.
- **Authentication:** Laravel Sanctum token-based API (Bearer tokens).
- **Scope:** Paper-trading only — no real brokerage execution, real-money transfers, or production brokerage integrations.
- **MVP Asset Classes:** Stocks / Equities, Cryptocurrencies.
- **MVP Order Types:** MARKET only (LIMIT, STOP_LOSS, STOP_LOSS_MARKET deferred).
- **Architecture:** Modular monolith with domain-oriented organization.

---

## 2. Architecture & Technology Decisions

| Decision | Detail |
|---|---|
| **Architecture** | Modular monolith; logical domains (Auth, Markets, Instruments, Orders, Trading Engine, Trades, Positions, Funds, Transactions, Reports, Watchlists). |
| **API Structure** | Versioned REST at `/api/v1`; Sanctum Bearer tokens; Form Requests for validation; API Resources for responses. |
| **Financial Calculations** | Decimal-safe only (`brick/math` or equivalent); **never** PHP `float`/`double`. |
| **Currency Handling** | `VARCHAR(10)` currency codes (supports ISO 4217 + digital symbols: INR, USD, USDT, BTC, etc.). No implicit FX conversion. |
| **Monetary Storage** | `DECIMAL(28,10)` for all prices, quantities, notional, P&L, ledger amounts, fees. |
| **FK Policy** | All financial history FKs use `ON DELETE RESTRICT`; parent entities deactivated via status flags. |
| **Idempotency** | Client UUID v4 in `Idempotency-Key` header, scoped to `trading_account_id`; SHA-256 payload hash; no TTL in MVP. |
| **Quote Validation** | Server-side only; freshness threshold per market (`markets.quote_freshness_threshold_seconds`, default 5s); BUY=Ask, SELL=Bid; no fallback to LTP. |
| **Concurrency** | Row-level locks (`FOR UPDATE`) on `account_balances` (buy) and `positions` (sell); lock ordering: balances → positions. |
| **Quote Retrieval** (Phase 2C) | Provider-independent `QuoteProviderInterface`; WebSocket `market_quotes` cache primary; Binance REST fallback (bookTicker for BID_ASK, ticker/price for LAST_TRADED_PRICE); side-specific completeness; endpoint-specific circuit breakers (5 failures → 60s cooldown → single probe); REST results ephemeral (never written to `market_quotes`); all decimals as strings. |
| **Seeders** | Reference data via seeders (`asset_classes`, `exchanges`, `markets`, `market_data_providers`); **3 executed** (asset_classes, exchanges, markets). Provider seeders pending provider selection. |

---

## 3. Approved Business & Trading Rules (MVP)

### Order Lifecycle & Types
- **MARKET orders only** — instant simulated execution (all-or-nothing).
- States: `pending` → `filled` / `rejected` directly (no `open` state). `cancelled` via separate endpoint before execution.
- Idempotent creation: same key + same payload → 200 (return original); same key + different payload → 409.

### Execution Rules
- Quote fetch & validation **outside** DB transaction.
- Atomic execution transaction: lock → revalidate → reserve (buy) → create trade → update order → update position → settle reservation → insert ledger → commit.
- On failure: full rollback; `orders` row stays `pending` for retry.
- Stale/invalid quote on retry → `rejected` inside transaction.

### Balance & Ledger
- **Multi-currency balances** per trading account (`account_balances`: available + reserved).
- **Append-only ledger** (`account_transactions`): signed `delta`, running `balance_after`, deterministic `posting_key` for DB-enforced idempotency.
- BUY orders: reservation → settlement debit.
- SELL orders: no reservation; position quantity validated via `positions` lock.
- Fees: **MVP = Zero** (`trades.fees = 0`); no fee config JSON.

### Position Calculations
- **Unified `positions` table** (intraday + delivery); separate `holdings` deferred.
- **Weighted-average cost (moving average):**
  - Buy: `new_avg = ((old_qty × old_avg) + (buy_qty × buy_price)) / (old_qty + buy_qty)`
  - Sell: `realized_pnl += (sell_price - avg_entry_price) × sell_qty`; `net_qty -= sell_qty`
- **No short selling** — sell qty validated ≤ `net_quantity`.
- Unrealized P&L: `(last_price - avg_entry_price) × net_qty`.

### Decimal Precision & Currency
- `DECIMAL(28,10)` single authoritative representation for quantities (cap: `price_precision ≤ 10`, `quantity_precision ≤ 10`).
- Instrument-level `tick_size`, `quantity_step`, `min_order_quantity` govern validation/rounding.
- Currency codes `VARCHAR(10)` (INR, USDT initial; USDT required if crypto markets use USDT quote).

### Idempotency
- Orders: `orders.idempotency_key` + `request_payload_hash` (unique per `trading_account_id`).
- Ledger: `account_transactions.posting_key` unique per `(trading_account_id, currency, posting_key)`.
- Reservations: one per order (`balance_reservations.order_id` unique).

### Other MVP Constraints
- No market sessions/holidays enforcement (tables deferred); quote freshness threshold handles staleness.
- No partial fills.
- No slippage simulation.
- No cross-currency FX conversion.
- Initial virtual balance via `PAPER_TRADING_INITIAL_BALANCE` env, provisioned as ledger `deposit`.

---

## 4. Database Status

### 13 New Tables (All Executed & Verified)
| # | Table | Purpose |
|---|---|---|
| 1 | `asset_classes` | Reference: stock, crypto |
| 2 | `exchanges` | Reference: NSE, BSE (proposed, subject to provider support) |
| 3 | `markets` | Market definitions (EQ, SPOT, etc.) with quote freshness threshold |
| 4 | `market_data_providers` | Provider config & capabilities (generic, asset-class-agnostic) |
| 5 | `trading_accounts` | User's paper-trading account (1:1 MVP via unique `user_id`) |
| 6 | `account_balances` | Multi-currency available/reserved balances |
| 7 | `instruments` | Tradable instrument master with precision/tick config |
| 8 | `provider_instrument_mappings` | Internal → provider symbol mapping (dual unique constraints) |
| 9 | `orders` | Order placement & lifecycle (MARKET only, idempotency keys) |
| 10 | `trades` | Execution records with configuration snapshots |
| 11 | `positions` | Unified portfolio positions (net qty, avg entry, realized/unrealized P&L) |
| 12 | `account_transactions` | Append-only ledger with signed deltas & running balance |
| 13 | `balance_reservations` | Fund locking for BUY orders |

### Existing Table (Unmodified)
- `users` (Laravel default migration)

### Reference Data Status (Executed & Verified)
| Table | Rows | Status | Notes |
|---|---|---|---|
| `asset_classes` | 2 | **Seeded** | `stock`, `crypto` — both active |
| `exchanges` | 2 | **Seeded** | `NSE`, `BSE` — **inactive** (pending provider support) |
| `markets` | 2 | **Seeded** | `NSE+stock+EQ`, `BSE+stock+EQ` — **inactive**, freshness threshold 5s |
| `market_data_providers` | 0 | **Empty** | Provider selection pending |

### Verification
- All 13 migrations executed successfully.
- Full schema verification via `verify_schema.php` reported **passed** (all tables created with correct columns, indexes, FKs, constraints).
- **Index-name correction:** `account_transactions` uses composite unique `account_transactions_posting_key_unique` on `(trading_account_id, currency, posting_key)` — matches design spec.

---

## 5. Completed Work

- Architecture and database design finalized (documented in `docs/PROJECT_CONTEXT.md`, `docs/DATABASE_DESIGN.md`, `docs/TRADING_ENGINE.md`).
- Laravel Sanctum installed and configured.
- Project documentation established as authoritative reference.
- All 13 MVP migrations generated and executed.
- Reference data seeders created and executed: `AssetClassSeeder`, `ExchangeSeeder`, `MarketSeeder`.
- `AssetClassSeeder`: 2 records (`stock`, `crypto`).
- `ExchangeSeeder`: 2 records (`NSE`, `BSE`) — **inactive**.
- `MarketSeeder`: 2 records (`NSE+stock+EQ`, `BSE+stock+EQ`) — **inactive**, freshness threshold 5s.
- Seeders registered in `DatabaseSeeder` in dependency order.
- Seeders use idempotent logic preserving `created_at` while refreshing `updated_at`.
- **Authentication APIs implemented and tested (2026-12-07):**
  - `POST /api/v1/register` — user registration, returns Bearer token
  - `POST /api/v1/login` — user login, returns Bearer token
  - `POST /api/v1/logout` — revokes current token
  - `GET /api/v1/me` — returns authenticated user
  - `PATCH /api/v1/me` — updates name and email
  - Rate limiting: 3 req/min (register), 5 req/min (login) by IP
  - User model: added `HasApiTokens` trait for Sanctum
  - Tests: 15 feature tests covering all endpoints, validation, auth, rate limiting — **all passing**

- **Auth API Standardization & Enhancements (2026-12-08):**
  - Standardized JSON response envelope: `{status, message, data, errors?}` for all API endpoints
  - Centralized exception handling in `bootstrap/app.php`: auth, validation, rate-limit, not-found, server errors
  - Removed nested `user` key from register/login/profile responses; user fields + token fields returned directly in `data`
  - Sanctum token expiration set to 24 hours (1440 min) via `config/sanctum.php`
  - Register/login responses include `expires_at` (ISO 8601 in IST) and `expires_in` (seconds)
  - API timestamps serialized in Asia/Kolkata (IST) with `+05:30` offset using global `format_ist()` helper
  - Unauthenticated API requests return JSON 401 `{status:false, message:"Unauthenticated.", data:null}` — no redirect
  - Deleted `UserResource` (no longer used)
  - Tests: 23 AuthApiTest + 15 AuthTest = 38 auth tests passing; 40 total tests passing

- **Phase 2A — Binance REST Integration & Instrument Synchronization (completed 2026-12-24):**
  - Binance REST client, parser, DTOs, sync service, CLI command, and curated symbol list implemented
  - Memory-efficient exchangeInfo parsing (~18MB response, stays under 128MB PHP limit)
  - Curated list of 50 USDT Spot pairs synchronized to `tradewise` MySQL database
  - 48 instruments created, 2 pre-existing instruments updated (50 total)
  - 50 provider mappings created/updated, all `sync_status='synced'`
  - All 50 instruments marked `is_tradable=true`, `status='active'`
  - Delisted handling: absent symbols marked `NOT_FOUND` (non-definitive), `DELISTED` reserved for manual confirmation
  - No records deleted or modified in `orders`, `trades`, `positions`, `account_transactions`, `balance_reservations`
  - All 64 tests passing (360 assertions), no live Binance calls in tests

- **Phase 2C — Provider-Independent Quote Retrieval and REST Fallback (completed 2026-12-27):**
  - `QuoteProviderInterface`, `BinanceQuoteProvider`, `BinanceRestQuoteClient`, `QuoteResult`, `CircuitBreaker`, provider exceptions
  - WebSocket `market_quotes` cache primary source; REST fallback (bookTicker for BID_ASK, ticker/price for LAST_TRADED_PRICE)
  - Side-specific completeness (BUY=Ask/SELL=Bid for BID_ASK; Last for LAST_TRADED_PRICE); freshness vs `markets.quote_freshness_threshold_seconds`
  - Endpoint-specific circuit breakers (5 failures → 60s cooldown → single half-open probe), cache-backed (existing `cache`/`cache_locks` tables)
  - REST results ephemeral — never written to `market_quotes`; all decimals as strings
  - `config/binance.php` quote endpoints/timeouts/breaker settings; `AppServiceProvider` bindings
  - Unit tests: 22 passing (QuoteResult, CircuitBreaker incl. HALF_OPEN probe, BinanceRestQuoteClient, BinanceQuoteProvider validation)
  - MySQL feature tests: 11 passing against `tradewise_test` (cache hit all modes/sides, REST fallback miss/incomplete/stale, no writes to market_quotes, invalid mode/side, REST failure→QuoteUnavailableException, circuit breaker open→CircuitBreakerOpenException)
  - SQLite suite: 114 tests (90 passed, 24 skipped), no regressions

- **Phase 2D — Market Data Reliability Corrections (completed 2026-12-29):**
  - Reliability corrections applied to the Binance Spot WebSocket quote ingestion path before any live verification. No live Binance connection; no writes to the `tradewise` database; tests target `tradewise_test` only.
  - **Database exception classification** (`DatabaseExceptionClassifier.php`): `final` class classifies `QueryException` as `transient` or `permanent`. Transient: SQLSTATE `08S01`/`08003`/`08004`, or `HY000` with MySQL driver codes 2006/2013/1205/1213. Permanent: everything else. Chain unwrapping included.
  - **Consumer exception handling** (`BinanceWebSocketConsumer::processMessage()`): transient DB exceptions retain the latest valid quote in the buffer and continue reading; logical rejections (`upsertQuote === false`, stale/equal/NULL token) are NOT buffered; permanent DB errors are rethrown as fatal. Logs carry SQLSTATE only — no credentials or connection details.
  - **Quote buffer backpressure** (`QuoteBuffer.php`): `resumeThreshold` (default 60% of high water mark, min 1); `atHighWaterMark()`/`belowResumeThreshold()`/`canAccept()`; `drainAndRetry()` returns unpersisted entries after one pass. `add()` throws on hard capacity — **no silent eviction**. Coalescing keeps the higher ordering token per key; bid/ask and last-trade groups independent.
  - **Backpressure in message loop**: at high water mark, retry buffered updates once; if still full after retry, hard-fail rather than silently dropping. Pausing `receive()` does not interfere with AMPHP automatic server Ping→Pong handling (verified from installed source).
  - **Reconnection**: `QuoteRepository::reloadOrderingTokens()` called after every successful `connect()` so skip-stale tokens reflect current DB state. MySQL remains authoritative.
  - **Graceful shutdown** (`flushBufferOnShutdown()`): tracks `persisted`, `rejected` (authoritative no-op — not data loss), and `unpersisted` counters. Exits non-zero when valid buffered updates remain unpersisted.
  - **Config** (`config/binance_websocket.php`): added `buffer.resume_threshold` (default 48) and `retry.delay_seconds` (default 1.0).
  - **DI** (`AppServiceProvider.php`): bound `DatabaseExceptionClassifier` singleton; wired into consumer; passed resume threshold to `QuoteBuffer`.
  - **Tests**: Unit `DatabaseExceptionClassifierTest` — 13 passing. Feature (`@group mysql`): extended `BinanceWebSocketQuoteIngestionTest` — transient retention, permanent propagation, stale/equal/NULL non-buffering, drainAndRetry, buffer backpressure, hard capacity no-eviction, ordering-token reload. `DatabaseNameCheckTest` — read-only gate asserting `getDatabaseName() === 'tradewise_test'`. MySQL suite: **148/148 passed**. SQLite unit suite: **35/35 passed**.
  - **Known limitation**: If the database remains unavailable throughout the shutdown grace period, retained in-memory updates can be lost — delivery is not guaranteed because there is no durable message queue.

---

## 6. Current Project Stage

**Auth APIs Standardized — Next: Eloquent Models & Market/Instrument APIs**

Reference data seeders completed and executed:
1. ✅ `asset_classes` — `stock`, `crypto` (active)
2. ✅ `exchanges` — `NSE`, `BSE` (**inactive**, pending provider support)
3. ✅ `markets` — `NSE+stock+EQ`, `BSE+stock+EQ` (**inactive**, freshness 5s)
4. ⏳ `market_data_providers` — **deferred** (provider selection pending)

Auth APIs completed & standardized:
1. ✅ `POST /api/v1/register` — user registration, returns Bearer token with 24h expiration
2. ✅ `POST /api/v1/login` — user login, returns Bearer token with 24h expiration
3. ✅ `POST /api/v1/logout` — revokes current token
4. ✅ `GET /api/v1/me` — returns authenticated user
5. ✅ `PATCH /api/v1/me` — updates name and email
6. ✅ Standardized response envelope, token expiration, IST timestamps, unauthenticated JSON 401

**Status:** 3 seeders + 5 auth endpoints + standardization layer generated, executed, and tested (40 tests passing). Crypto exchange/market setup and market-data provider selection remain deferred.

---

## 7. Pending Work (Next Stages)

| Stage | Description |
|---|---|
| **Eloquent Models** | Create models & relationships for all 13 tables. |
| **Market/Instrument APIs** | CRUD for exchanges, markets, instruments, provider mappings. |
| **Market Data Integration** | Provider abstraction, quote fetching, freshness validation. |
| **Watchlists** | User watchlist CRUD (deferred from MVP core). |
| **Order Management** | Order placement (idempotent), validation, status, cancellation. |
| **Trading Engine** | Atomic MARKET execution, balance reservation, trade generation, position updates, ledger. |
| **Portfolio & Funds** | Balance queries, position valuation, P&L, account transactions. |
| **Reports & Analytics** | Trade history, portfolio performance, realized/unrealized P&L. |

---

## 8. Critical Development Rules

- **Do not change** existing approved decisions without explicit user approval.
- **Documentation is source of truth** — `docs/PROJECT_CONTEXT.md`, `docs/DATABASE_DESIGN.md`, `docs/TRADING_ENGINE.md` are authoritative.
- **Never invent** business rules, financial calculations, provider configs, or seed records.
- **Do not modify migrations** after execution without explicit approval.
- **Never execute destructive DB commands** without explicit approval.
- **Distinguish code generation approval from execution approval** — separate steps.
- **Keep tasks narrowly scoped** — avoid unnecessary full-project audits.
- **Report undocumented decisions as UNDECIDED** — do not assume.
- **No real-money trading** — paper trading only unless explicitly approved.

---

## 9. Canonical Documentation

The following files remain the **authoritative source** for architecture, business rules, and database design:

| File | Purpose |
|---|---|
| `docs/PROJECT_CONTEXT.md` | Product requirements, scope, modules, architecture, confirmed MVP decisions. |
| `docs/DATABASE_DESIGN.md` | Database conventions, entities, relationships, full schema, financial data standards, position accounting formulas, FK policies. |
| `docs/TRADING_ENGINE.md` | Trading rules, order execution, funds management, position calculations, fees, atomicity, concurrency, idempotency, testing requirements. |
| `README.md` | Project setup and development instructions. |

**`TRADEWISE_CONTEXT.md`** (this file) is a **navigation & handover summary** — not a replacement for detailed documentation. It captures session state, completed work, and pending items for continuity across Claude Code sessions.

---

## 10. Undecided / Open Items (UNDECIDED)

| Item | Status |
|---|---|
| Specific market-data provider selection (stock & crypto) | **UNDECIDED** — provider evaluation pending. |
| Crypto exchange reference data | **UNDECIDED** — pending provider selection. |
| Initial virtual balance amount (`PAPER_TRADING_INITIAL_BALANCE`) | **UNDECIDED** — env var exists, value not set. |
| `user_profiles` table implementation timing | **UNDECIDED** — deferred per DATABASE_DESIGN.md. |
| Future fee framework design | **UNDECIDED** — deferred post-MVP. |

---

*End of TRADEWISE_CONTEXT.md*