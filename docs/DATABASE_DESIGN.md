# Tradewise — Database Design

## 1. Overview

Tradewise uses MySQL as its primary relational database.

The database must support a configurable multi-asset-class paper-trading platform, initially covering stocks and cryptocurrencies.

The database design must prioritize:

- Data integrity.
- Financial accuracy.
- Referential integrity.
- Auditability.
- Query performance.
- Extensibility.
- Consistent user data isolation.

Avoid unnecessary database complexity while preserving the ability to support additional asset classes and markets.

## 2. Database Design Principles

### 2.1 Naming Conventions

- Use lowercase snake_case for table names.
- Use lowercase snake_case for column names.
- Use plural names for tables.
- Use `id` as the primary key by default.
- Use descriptive foreign-key names, such as `user_id`, `instrument_id` and `exchange_id`.
- Use explicit unique constraints where required.
- Use indexes for frequently queried columns.
- Use Laravel migration conventions.

### 2.2 Primary Keys

Use Laravel's standard primary-key conventions unless a specific domain requirement justifies another approach.

Foreign keys must reference the correct parent records.

Avoid storing redundant identifiers without a clear performance or historical-data justification.

### 2.3 Timestamps

Use Laravel's standard timestamps:

- `created_at`
- `updated_at`

Use UTC for internally stored timestamps.

Market sessions and exchange-specific timestamps must be interpreted using the relevant market timezone.

### 2.4 Soft Deletes

Use soft deletes only where historical retention and business requirements allow them.

Do not soft-delete or cascade-delete financial records in a way that destroys trading history or accounting consistency.

## 3. Financial Data Standards

Financial data requires special handling.

### 3.1 Monetary Values

Use MySQL `DECIMAL(28, 10)` for ledger amounts and balances to support diverse currency precisions (e.g., INR 2dp, USDT 6dp).

Use MySQL `DECIMAL(28, 10)` for execution prices and trade values. Instrument-specific tick size and price precision control validation and rounding; the column scale accommodates the maximum required across all supported instruments.

**Quantity Representation (MVP)**: `DECIMAL(28, 10)` is the single authoritative quantity representation for all MVP assets (INR 2dp, USD 2dp, USDT 6dp, BTC 8dp). Instrument `quantity_precision` (tinyint), `quantity_step` (decimal), and `tick_size` (decimal) govern validation and rounding; database precision (10dp) governs storage. No `BIGINT` raw columns in MVP. Future assets requiring >10dp (e.g., ETH 18dp) will require a separate fixed-point scaling design with `BIGINT` raw columns — not designed in MVP.

Never use MySQL `FLOAT` or `DOUBLE` for financial values.

### 3.2 Quantity and Precision

Instrument quantities use MySQL `DECIMAL(28, 10)`. Instrument-specific quantity step size and precision control validation and rounding; the column scale accommodates the maximum required across all supported instruments.

### 3.3 Application-Level Calculations

Never convert financial values into PHP floats.

Use decimal-safe calculations, preferably through an evaluated decimal arithmetic library or another explicitly approved exact-arithmetic approach.

Keep calculations consistent across orders, trades, funds, positions and portfolios.

### 3.4 Currency

Financial amounts must have an explicitly identifiable currency.

Do not assume that every instrument or account uses INR.

Examples:

- INR.
- USD.
- USDT.
- USDC.
- BTC.
- Other supported currencies.

**Currency Code Storage**: `VARCHAR(10)` (not `CHAR(3)`) to support both ISO 4217 codes (INR, USD, EUR) and digital asset symbols (USDT, USDC, BTC, ETH).

**Initial Approach**: 
- Trading accounts have a primary funding currency (INR for all accounts in MVP, configurable per account in future). Accounts may hold additional currency balances (initially USDT for crypto trading).
- Instruments carry their quote currency (and base currency for crypto pairs).
- Account balances are maintained per currency (e.g., an account may hold INR and USDT balances separately).
- Order validation for buy orders checks available balance in the instrument's quote currency.
- **Deferred**: Cross-currency FX conversion and unified multi-currency portfolio valuation are deferred. Portfolio valuation in the initial version will report values per currency, without automatic conversion.

**No Implicit Conversion**: The engine never performs implicit currency conversion. Every balance, ledger movement, order value, fee, and position valuation is explicitly tagged with its currency. If a user places a buy order for an instrument quoted in USDT but holds only INR, the order is rejected (insufficient USDT balance) unless the user first deposits USDT or converts via an explicit separate operation (out of MVP scope).

Currency conversion must use an explicitly defined exchange-rate source and methodology when required.

## 4. Core Domain Entities

The following are proposed logical entities. They are not a finalized physical database schema.

### 4.1 User and Account Domain

| Entity | Responsibility |
|---|---|
| users | User authentication and identity |
| user_profiles | Additional user information |
| trading_accounts | User's paper-trading account |
| account_balances | Account balance information, if separated from account records |

Each user must have access only to their own authorized trading accounts and related records.

The design should allow multiple trading accounts per user in the future if required.

### 4.2 Market and Instrument Domain

| Entity | Responsibility |
|---|---|
| asset_classes | Stock, crypto and future asset categories |
| exchanges | Exchange master information |
| markets | Market definitions and trading environments |
| instruments | Common tradable instrument master (internal immutable ID as PK, configurable quote/base currencies, tick size, quantity step) |
| instrument_metadata | Optional asset-specific metadata |
| provider_instrument_mappings | Maps internal instruments to provider-specific identifiers (e.g., vendor symbol, exchange token) |
| trading_configurations | Applicable market/instrument trading rules (tick size, quantity step, precision) |
| market_sessions | Trading session definitions |
| market_holidays | Market-specific holidays |
| market_data_providers | Provider configuration and capabilities |

Instrument identity is independent of market-data providers. The `provider_instrument_mappings` table holds the provider-specific identifiers.

Stock examples:

- Exchange: NSE
- Symbol: RELIANCE
- Asset class: Stock
- Quote currency: INR

Crypto examples:

- Exchange: A supported crypto exchange
- Symbol: BTC/USDT
- Asset class: Crypto
- Base currency: BTC
- Quote currency: USDT

Do not assume that every instrument requires a crypto-style base/quote pair or that every asset has the same metadata.

### 4.3 Watchlist Domain

| Entity | Responsibility |
|---|---|
| watchlists | User-defined watchlists |
| watchlist_items | Instruments associated with watchlists |

Watchlists must support user ownership and prevent unintended duplicate instrument entries within the same watchlist.

### 4.4 Order Domain

| Entity | Responsibility |
|---|---|
| orders | User order requests and order lifecycle |
| order_events | Important order lifecycle events |
| order_executions | Execution details and fill records, if execution is separated from trades |

Orders must maintain the information necessary to understand the original request and its subsequent execution history.

### 4.5 Trading Domain

| Entity | Responsibility |
|---|---|
| trades | Executed paper-trading transactions |
| positions | Unified portfolio position model for net quantity, average cost, and realized/unrealized P&L |
| holdings | Reserved for future delivery/investment behavior if required (initially unified under positions) |

The distinction between holdings and positions must be explicitly defined in the trading-engine specification.

Avoid maintaining duplicate representations of the same financial quantity without a clear accounting purpose.

### 4.6 Funds and Ledger Domain

| Entity | Responsibility |
|---|---|
| account_transactions | Auditable financial movements |
| balance_reservations | Reserved funds for eligible pending orders |
| fee_records | Applicable trading charges, if separately maintained |

Use an auditable ledger as the source of truth for financial movements.

A cached account balance may be maintained for performance, but it must reconcile with the underlying ledger.

Avoid updating account balances without corresponding transaction records.

## 5. Asset-Class-Agnostic Instrument Design

The instrument model must support common fields across all supported asset classes.

Potential common attributes:

- Asset class.
- Exchange.
- Market.
- Symbol.
- Display name.
- Instrument identifier.
- Base currency, where applicable.
- Quote currency, where applicable.
- Trading status.
- Price precision.
- Quantity precision.
- Minimum order quantity.
- Quantity step size.
- Minimum order notional.
- Applicable trading configuration.

Additional asset-specific information may be stored in dedicated metadata structures when justified.

Avoid creating separate order, trade, portfolio or funds tables for stocks and crypto merely because their market rules differ.

## 6. Trading Configuration

Trading configuration must support different rules for different markets and instruments.

Potential configurable attributes:

- Supported order types.
- Supported order validity.
- Trading sessions.
- Market timezone.
- Price precision.
- Quantity precision.
- Lot size.
- Minimum order quantity.
- Quantity step size.
- Minimum order notional.
- Trading fees.
- Applicable currency.
- Market availability.
- Trading restrictions.

Configuration must support appropriate defaults and instrument-level overrides.

The exact configuration hierarchy must be designed before implementing migrations.

## 7. Relationships and Integrity

Important relationships include:

- A user can own one or more trading accounts.
- A trading account belongs to a user.
- An exchange can list multiple instruments.
- An asset class can contain multiple instruments.
- An instrument can have applicable trading configurations.
- A user can create multiple watchlists.
- A watchlist can contain multiple instruments.
- A trading account can place multiple orders.
- An order belongs to an instrument.
- An order may generate one or more execution records, depending on partial-fill support.
- Executions generate corresponding trade records.
- Trading activity affects account balances and positions.
- Financial movements must be traceable through account transactions.

Implement appropriate foreign keys, unique constraints and indexes.

## 8. Indexing Strategy

Indexing should follow actual query patterns.

Potential indexing candidates:

- `users.email`
- `trading_accounts.user_id`
- `instruments.symbol`
- `instruments.exchange_id`
- `instruments.asset_class_id`
- `watchlists.user_id`
- `watchlist_items.watchlist_id`
- `orders.trading_account_id`
- `orders.instrument_id`
- `orders.status`
- `trades.trading_account_id`
- `trades.instrument_id`
- `account_transactions.trading_account_id`

Use composite indexes where query patterns justify them.

Avoid adding indexes indiscriminately.

## 9. Historical Data and Auditability

Financial and trading history must be preserved.

Important considerations:

- Do not overwrite original order details after execution.
- Preserve execution prices and quantities.
- Maintain timestamps for important lifecycle events.
- Record applicable fees.
- Maintain traceable balance movements.
- Avoid destructive changes to historical financial records.
- Record relevant configuration snapshots when historical calculations depend on changing market or trading configurations.

Changes to instrument metadata must not silently alter historical trade interpretation.

## 10. Database Migration Standards

- All schema changes must use Laravel migrations.
- Migrations must be version-controlled.
- Use reversible migrations wherever practical.
- Add foreign keys and indexes appropriately.
- Avoid destructive migrations without approval.
- Use seeders for reference/master data.
- Do not place sensitive credentials in seeders.
- Ensure test data does not affect actual development or production data.

## 11. Conceptual Database Schema Proposal

The following tables define the proposed physical schema structure for the initial implementation. All tables use `id` (bigint, unsigned, auto-increment) as primary key unless noted.

### 11.1 User and Account Domain

#### `users`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| email | varchar(255) | Unique, Not Null |
| email_verified_at | timestamp | Nullable |
| password | varchar(255) | Not Null |
| remember_token | varchar(100) | Nullable |
| created_at | timestamp | |
| updated_at | timestamp | |

#### `user_profiles`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| user_id | bigint unsigned | FK → users.id, Unique |
| first_name | varchar(100) | Nullable |
| last_name | varchar(100) | Nullable |
| phone | varchar(20) | Nullable |
| created_at | timestamp | |
| updated_at | timestamp | |

#### `trading_accounts`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| user_id | bigint unsigned | FK → users.id (ON DELETE RESTRICT), Unique (1:1 MVP) |
| status | enum | Not Null, Default 'active' (active, suspended, closed) |
| execution_pricing_mode | enum | Not Null, Default 'BID_ASK' (BID_ASK, LAST_TRADED_PRICE) |
| created_at | timestamp | |
| updated_at | timestamp | |

> **Note**: No `base_currency` column in MVP. Currency balances managed via `account_balances`. Initial virtual balance provisioned via ledger `deposit` transaction.
> **Phase 1 Addition**: `execution_pricing_mode` — controls whether MARKET orders execute against bid/ask (default) or last traded price.

#### `account_balances`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| trading_account_id | bigint unsigned | FK → trading_accounts.id |
| currency | varchar(10) | Not Null (ISO 4217 or digital asset symbol; e.g., INR, USDT) |
| available_balance | decimal(28,10) | Not Null, Default 0 |
| reserved_balance | decimal(28,10) | Not Null, Default 0 |
| created_at | timestamp | |
| updated_at | timestamp | |
| **Unique** | (trading_account_id, currency) | |

### 11.2 Market and Instrument Domain

#### `asset_classes`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| code | varchar(50) | Unique, Not Null (e.g., 'stock', 'crypto') |
| name | varchar(100) | Not Null |
| description | text | Nullable |
| created_at | timestamp | |
| updated_at | timestamp | |

#### `exchanges`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| code | varchar(50) | Unique, Not Null (e.g., 'NSE', 'BSE' — proposed, subject to provider support; crypto exchange pending provider selection) |
| name | varchar(100) | Not Null |
| country | char(2) | Nullable (ISO 3166-1 alpha-2) |
| timezone | varchar(50) | Not Null (e.g., 'Asia/Kolkata', 'UTC') |
| is_active | boolean | Not Null, Default true |
| created_at | timestamp | |
| updated_at | timestamp | |

**Seeded Records (Executed & Verified):**
| code | name | country | timezone | is_active |
|---|---|---|---|---|
| NSE | National Stock Exchange of India | IN | Asia/Kolkata | **false** (pending provider support) |
| BSE | BSE Limited | IN | Asia/Kolkata | **false** (pending provider support) |
| BINANCE | Binance | XX | UTC | **true** |

#### `markets`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| exchange_id | bigint unsigned | FK → exchanges.id (ON DELETE RESTRICT) |
| asset_class_id | bigint unsigned | FK → asset_classes.id (ON DELETE RESTRICT) |
| code | varchar(50) | Not Null (e.g., 'EQ', 'FUTURES', 'SPOT') |
| name | varchar(100) | Not Null |
| quote_freshness_threshold_seconds | smallint unsigned | Not Null, Default 5 (configurable per market; reject quotes older than this threshold) |
| is_active | boolean | Not Null, Default true |
| created_at | timestamp | |
| updated_at | timestamp | |
| **Unique** | (exchange_id, asset_class_id, code) | |

**Seeded Records (Executed & Verified):**
| exchange_id | asset_class_id | code | name | quote_freshness_threshold_seconds | is_active |
|---|---|---|---|---|---|
| NSE (2) | stock (1) | EQ | Equity Market | 5 | **false** (pending provider support) |
| BSE (3) | stock (1) | EQ | Equity Market | 5 | **false** (pending provider support) |
| BINANCE (1) | crypto (2) | SPOT | Crypto Spot | 5 | **true** |

#### `instruments`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| market_id | bigint unsigned | FK → markets.id (authoritative; exchange and asset_class derived via markets) |
| symbol | varchar(50) | Not Null |
| display_name | varchar(150) | Not Null |
| base_currency | varchar(10) | Nullable (required for crypto pairs; ISO 4217 or digital asset symbol) |
| quote_currency | varchar(10) | Not Null (ISO 4217 or digital asset symbol) |
| price_precision | tinyint unsigned | Not Null, Default 2 |
| quantity_precision | tinyint unsigned | Not Null, Default 0 |
| tick_size | decimal(28,10) | Not Null, Default 0.01 |
| quantity_step | decimal(28,10) | Not Null, Default 1 |
| min_order_quantity | decimal(28,10) | Not Null, Default 1 |
| min_order_notional | decimal(28,10) | Nullable |
| lot_size | decimal(28,10) | Not Null, Default 1 |
| status | enum | Not Null, Default 'active' (active, suspended, delisted) |
| is_tradable | boolean | Not Null, Default false |
| market_min_qty | decimal(28,10) | Nullable |
| market_max_qty | decimal(28,10) | Nullable |
| market_step_size | decimal(28,10) | Nullable |
| created_at | timestamp | |
| updated_at | timestamp | |
| **Unique** | (market_id, symbol) | |

**MVP Precision Cap**: `price_precision ≤ 10` AND `quantity_precision ≤ 10` enforced at creation. Values exceeding instrument precision are **rejected** (not silently rounded). Instruments requiring >10dp (e.g., ETH 18dp) are out of MVP scope.

> **Phase 1 Additions**: `is_tradable` (boolean, default false), `market_min_qty`/`market_max_qty`/`market_step_size` (decimal(28,10), nullable) — per-instrument market quantity constraints from provider exchange info.

#### `provider_instrument_mappings`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| instrument_id | bigint unsigned | FK → instruments.id (ON DELETE RESTRICT) |
| market_data_provider_id | bigint unsigned | FK → market_data_providers.id (ON DELETE RESTRICT) |
| provider_symbol | varchar(100) | Not Null (provider-specific identifier) |
| provider_exchange | varchar(50) | Nullable (provider-specific exchange code) |
| is_primary | boolean | Not Null, Default false |
| provider_status | varchar(20) | Nullable |
| last_synced_at | timestamp | Nullable |
| sync_status | enum | Not Null, Default 'pending' (pending, synced, failed) |
| created_at | timestamp | |
| updated_at | timestamp | |
| **Unique** | (instrument_id, market_data_provider_id) | One internal instrument → one mapping per provider |
| **Unique** | (market_data_provider_id, provider_symbol) | One provider symbol → one internal instrument per provider |

> **Phase 1 Additions**: `provider_status` (varchar(20), nullable), `last_synced_at` (timestamp, nullable), `sync_status` (enum: pending/synced/failed, default pending) — provider synchronization tracking.

#### `market_data_providers`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| code | varchar(50) | Unique, Not Null |
| name | varchar(100) | Not Null |
| base_url | varchar(255) | Nullable |
| supported_asset_classes | json | Nullable (array of asset_class codes) |
| config | json | Nullable (provider-specific config) |
| is_active | boolean | Not Null, Default true |
| created_at | timestamp | |
| updated_at | timestamp | |

**Seeded Records (Executed & Verified — Phase 1):**
| code | name | base_url | supported_asset_classes | config | is_active |
|---|---|---|---|---|---|
| binance | Binance Market Data | https://api.binance.com | ["crypto"] | {"rest": {"base_path": "/api/v3"}} | true |

> **Note:** Stock market-data provider remains pending — no stock provider records inserted.

#### `market_quotes` (Phase 1 — Latest Quote Cache)
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| instrument_id | bigint unsigned | FK → instruments.id (ON DELETE RESTRICT) |
| provider_code | varchar(50) | Not Null, Default 'binance' |
| bid_price | decimal(28,10) | Nullable |
| bid_quantity | decimal(28,10) | Nullable |
| ask_price | decimal(28,10) | Nullable |
| ask_quantity | decimal(28,10) | Nullable |
| bid_ask_update_id | bigint unsigned | Nullable |
| bid_ask_receive_time | bigint unsigned | Nullable (provider receive timestamp, ms epoch) |
| bid_ask_source | varchar(30) | Nullable |
| last_price | decimal(28,10) | Nullable |
| last_quantity | decimal(28,10) | Nullable |
| last_event_time | bigint unsigned | Nullable |
| last_trade_time | bigint unsigned | Nullable |
| last_trade_id | bigint unsigned | Nullable |
| last_receive_time | bigint unsigned | Nullable |
| last_source | varchar(30) | Nullable |
| created_at | timestamp | |
| updated_at | timestamp | |
| **Unique** | (instrument_id, provider_code) | One latest quote per instrument+provider |
| **Index** | bid_ask_receive_time | Freshness queries |
| **Index** | last_receive_time | Freshness queries |

> **Purpose**: Replaceable latest WebSocket quote cache (upsert per instrument+provider). **Not append-only financial history.** Stores both bid/ask book-top and last-trade data from the provider.

#### `trading_configurations` (Deferred — Post-MVP)

**Not included in MVP.** Instrument-level trading rules (tick_size, quantity_step, price_precision, quantity_precision, min_order_quantity, min_order_notional, lot_size) are stored directly on the `instruments` table for MVP. The `trading_configurations` table will be added in a future migration when multi-scope configuration overrides (global, asset_class, exchange, market, instrument) are needed.

**MVP Fee Handling**: Fees are zero. No `fee_config` JSON on instruments or trades. `trades.fees` is `DECIMAL(28,10)` default 0. Fee framework deferred.

#### `market_sessions`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| market_id | bigint unsigned | FK → markets.id |
| name | varchar(50) | Not Null (e.g., 'pre_open', 'regular', 'post_close') |
| start_time | time | Not Null |
| end_time | time | Not Null |
| days_of_week | json | Not Null (e.g., [1,2,3,4,5] for Mon-Fri) |
| is_active | boolean | Not Null, Default true |
| created_at | timestamp | |
| updated_at | timestamp | |

#### `market_holidays`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| exchange_id | bigint unsigned | FK → exchanges.id |
| date | date | Not Null |
| description | varchar(255) | Nullable |
| is_trading_holiday | boolean | Not Null, Default true |
| created_at | timestamp | |
| updated_at | timestamp | |
| **Unique** | (exchange_id, date) | |

### 11.3 Watchlist Domain

#### `watchlists`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| user_id | bigint unsigned | FK → users.id |
| name | varchar(100) | Not Null |
| is_default | boolean | Not Null, Default false |
| created_at | timestamp | |
| updated_at | timestamp | |

#### `watchlist_items`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| watchlist_id | bigint unsigned | FK → watchlists.id |
| instrument_id | bigint unsigned | FK → instruments.id |
| sort_order | int | Not Null, Default 0 |
| created_at | timestamp | |
| **Unique** | (watchlist_id, instrument_id) | |

### 11.4 Order Domain

#### `orders` (MVP: MARKET Only)
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| trading_account_id | bigint unsigned | FK → trading_accounts.id (ON DELETE RESTRICT) |
| instrument_id | bigint unsigned | FK → instruments.id (ON DELETE RESTRICT) |
| side | enum | Not Null ('buy', 'sell') |
| order_type | enum | Not Null, Default 'MARKET' (MVP: only MARKET) |
| quantity | decimal(28,10) | Not Null |
| filled_quantity | decimal(28,10) | Not Null, Default 0 |
| remaining_quantity | decimal(28,10) | Not Null, Default 0 |
| average_price | decimal(28,10) | Nullable |
| status | enum | Not Null, Default 'pending' (pending, filled, cancelled, rejected) |
| rejection_reason | varchar(255) | Nullable |
| idempotency_key | varchar(100) | Nullable (client-generated UUID v4; unique per trading_account_id) |
| request_payload_hash | varchar(64) | Nullable (SHA-256 hex of canonical request payload for idempotency validation) |
| created_at | timestamp | |
| updated_at | timestamp | |
| **Unique** | (trading_account_id, idempotency_key) | Client-generated UUID v4, scoped to trading_account_id |
| **Index** | (trading_account_id, status) | |
| **Index** | (instrument_id, status) | |
| **Index** | (idempotency_key) | |

> **MVP Order Lifecycle (MARKET-only instant execution)**:
> 1. **Quote fetch & validation** (outside DB transaction): Retrieve provider quote, validate freshness, validate bid/ask for side. Reject immediately if invalid — no DB state changed.
> 2. **Acceptance Phase** (outside DB transaction): Create `orders` row with `status = 'pending'`, store `idempotency_key` and `request_payload_hash`. Return 201 (or 200 if idempotent replay).
> 3. **Atomic execution transaction**: Lock `account_balances` (buy) and `positions` (sell), revalidate, create reservation (buy), create trade, update order to `filled`, update position, settle reservation, insert ledger, commit.
> 4. **On execution transaction failure**: Full rollback. **No** ledger, balance, reservation, trade, or position changes persisted. The `orders` row (created in step 2) **remains** with `status = 'pending'`. Retry: client resends same `Idempotency-Key` + payload → server finds existing `pending` order → re-attempts execution from step 3. If quote stale/invalid on retry: inside transaction, update `order.status = 'rejected'` with `rejection_reason`, release any reservation, commit. Order becomes terminal.
> 
> **States**: `pending` → `filled` / `rejected` directly. No `open` state. `cancelled` only via separate cancellation endpoint before execution starts.
> 
> **Deferred**: LIMIT, STOP_LOSS, STOP_LOSS_MARKET; DAY/IOC/GTC; price, trigger_price, expires_at; partially_filled; `open` state (for future LIMIT/STOP orders with distinct reservation phase).
>
> **Idempotency Mechanism**:
> - Client sends `Idempotency-Key` header (UUID v4) + request body
> - Server canonicalizes payload: JSON of `{instrument_id, side, quantity, order_type}` with **quantity as exact decimal string** (no float conversion), sorted keys, no whitespace
> - Computes `request_payload_hash` = SHA-256 hex of canonical payload
> - On order creation:
>   - Key not found → create order, store key + hash, return 201
>   - Key exists + hash matches → return existing order (200)
>   - Key exists + hash differs → return 409 Conflict
> - No TTL in MVP (keys persist indefinitely)

#### `order_events`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| order_id | bigint unsigned | FK → orders.id |
| event_type | varchar(50) | Not Null (created, modified, cancelled, rejected, filled, partially_filled) |
| old_status | varchar(50) | Nullable |
| new_status | varchar(50) | Nullable |
| metadata | json | Nullable |
| created_at | timestamp | |

### 11.5 Trading Domain

#### `trades`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| order_id | bigint unsigned | FK → orders.id (ON DELETE RESTRICT) |
| trading_account_id | bigint unsigned | FK → trading_accounts.id (ON DELETE RESTRICT) |
| instrument_id | bigint unsigned | FK → instruments.id (ON DELETE RESTRICT) |
| side | enum | Not Null ('buy', 'sell') |
| quantity | decimal(28,10) | Not Null |
| price | decimal(28,10) | Not Null |
| value | decimal(28,10) | Not Null (quantity × price) |
| fees | decimal(28,10) | Not Null, Default 0 (MVP: zero fees) |
| quote_source | varchar(50) | Not Null (provider code) |
| quote_timestamp | timestamp | Not Null |
| execution_timestamp | timestamp | Not Null, Default current_timestamp |
| configuration_snapshot | json | Not Null (effective instrument config at execution: tick_size, quantity_step, price_precision, quantity_precision) |
| created_at | timestamp | |
| **Unique** | (order_id) | MVP: one trade per order |
| **Index** | (trading_account_id, created_at) | |
| **Index** | (instrument_id, created_at) | |

> **MVP Execution**: Exactly one trade per order (no partial fills). `quantity` equals the full order quantity. `fees` = 0. No `fee_breakdown` JSON. `configuration_snapshot` captures effective instrument config for audit (no fee config in MVP).

#### `positions` (Unified Portfolio Position Model)
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| trading_account_id | bigint unsigned | FK → trading_accounts.id (ON DELETE RESTRICT) |
| instrument_id | bigint unsigned | FK → instruments.id (ON DELETE RESTRICT) |
| net_quantity | decimal(28,10) | Not Null, Default 0 |
| average_entry_price | decimal(28,10) | Nullable |
| realized_pnl | decimal(28,10) | Not Null, Default 0 |
| unrealized_pnl | decimal(28,10) | Not Null, Default 0 |
| last_price | decimal(28,10) | Nullable |
| last_price_at | timestamp | Nullable |
| updated_at | timestamp | |
| **Unique** | (trading_account_id, instrument_id) | |

> **Position Accounting (MVP)**: Weighted-average cost (moving average). No short selling. See Position Accounting section below.
> **Note**: `holdings` table is deferred. If delivery/investment tracking is needed later, a separate `holdings` table with lot-level cost basis (FIFO) can be introduced. The `positions` table tracks net exposure for both intraday and delivery in the MVP.

### 11.6 Funds and Ledger Domain

#### `account_transactions` (Append-Only Ledger)
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| trading_account_id | bigint unsigned | FK → trading_accounts.id (ON DELETE RESTRICT) |
| currency | varchar(10) | Not Null (ISO 4217 or digital asset symbol) |
| delta | decimal(28,10) | Not Null (signed: positive = credit, negative = debit) |
| category | enum | Not Null (trade_settlement, fee, deposit, withdrawal, adjustment) |
| balance_after | decimal(28,10) | Not Null (running balance after this entry, for reconciliation) |
| reference_type | varchar(50) | Nullable (trade, deposit, adjustment) |
| reference_id | bigint unsigned | Nullable |
| posting_key | varchar(100) | Not Null (deterministic idempotency key: `trade:{id}:settlement`, `trade:{id}:fee`, `deposit:{id}`, `adjustment:{id}`) |
| description | varchar(255) | Nullable |
| created_at | timestamp | |
| **Unique** | (trading_account_id, currency, posting_key) | DB-enforced idempotency |
| **Index** | (trading_account_id, currency, created_at) | |

> **Design Note**: The ledger is append-only. Each row records a signed `delta` and the resulting running `balance_after` for that account+currency. `account_balances.available_balance` is the authoritative current balance (updated transactionally with the ledger insert). **Serialization**: `balance_after` computed under `account_balances` row lock (`FOR UPDATE`) for the account/currency before insert — guarantees sequential, non-racy balance calculation. **No `pnl_realized` category**: Realized P&L is a position metric (stored on `positions.realized_pnl`), not a separate cash movement. Sale proceeds credited via `trade_settlement` (credit = notional - fees). No double-counting. Reconciliation: latest `balance_after` per `(account, currency)` = `account_balances.available_balance + account_balances.reserved_balance`.

#### `balance_reservations`
| Column | Type | Constraints |
|---|---|---|
| id | bigint unsigned | PK |
| trading_account_id | bigint unsigned | FK → trading_accounts.id (ON DELETE RESTRICT) |
| currency | varchar(10) | Not Null (ISO 4217 or digital asset symbol) |
| order_id | bigint unsigned | FK → orders.id (ON DELETE RESTRICT) |
| reserved_amount | decimal(28,10) | Not Null |
| status | enum | Not Null, Default 'active' (active, released, settled) |
| created_at | timestamp | |
| updated_at | timestamp | |
| **Unique** | (order_id) | One reservation per MARKET order |
| **Index** | (trading_account_id, status) | |
| **Index** | (trading_account_id, currency) | |

> **Reservation Lifecycle (MVP: BUY orders only)**:
> 1. **active**: Created inside execution transaction after locks acquired. `account_balances.available_balance -= reserved_amount`, `reserved_balance += reserved_amount`.
> 2. **settled**: After trade created, ledger written. `reserved_balance -= reserved_amount` (funds consumed via ledger debit).
> 3. **released**: On cancellation/rejection before execution. `reserved_balance -= reserved_amount`, `available_balance += reserved_amount`.
> 
> **SELL orders**: No `balance_reservations` row. Position quantity validated via `positions` row lock (`FOR UPDATE`) and `net_quantity ≥ order.quantity` check inside execution transaction.
> 
> **Invariant**: Sum of `reserved_amount` for `status = 'active'` = `account_balances.reserved_balance` per `(trading_account_id, currency)`. A reservation is reflected in `reserved_balance` **iff** status = `active`.

---

## 12. Key Relationships and Cardinalities

| Relationship | Cardinality | Notes |
|---|---|---|
| User → Trading Account | 1 : 1 (MVP) | Enforced by unique constraint on `trading_accounts.user_id` |
| Trading Account → Account Balances | 1 : N | One row per currency held |
| Exchange → Markets | 1 : N | |
| Market → Instruments | 1 : N | |
| Instrument → Provider Mappings | 1 : N | One per market data provider |
| Trading Account → Orders | 1 : N | |
| Instrument → Orders | 1 : N | |
| Order → Trades | 1 : 1 (MVP) | MVP: exactly one trade per MARKET order |
| Trade → Position Update | 1 : 1 (effect) | Each trade updates exactly one position row |
| Trading Account → Positions | 1 : N | One position per instrument held |
| Trading Account → Account Transactions | 1 : N | |
| Order → Balance Reservations | 1 : N (or 0) | One per currency involved |

## 13. Foreign Key Deletion Policy (Critical)

**Financial history is never cascade-deleted.** All FKs referencing financial records use `ON DELETE RESTRICT`. Parent records (users, trading_accounts, instruments, exchanges, markets, providers) are deactivated via `status`/`is_active` flags, not deleted.

| Child Table | FK Column | References | On Delete | Rationale |
|-------------|-----------|------------|-----------|-----------|
| `trading_accounts` | `user_id` | `users.id` | **RESTRICT** | Prevent user deletion if accounts exist; deactivate user instead |
| `market_quotes` | `instrument_id` | `instruments.id` | **RESTRICT** | Preserve quote cache integrity |
| `account_balances` | `trading_account_id` | `trading_accounts.id` | **RESTRICT** | Preserve balance history |
| `markets` | `exchange_id` | `exchanges.id` | **RESTRICT** | Reference data integrity |
| `markets` | `asset_class_id` | `asset_classes.id` | **RESTRICT** | Reference data integrity |
| `instruments` | `market_id` | `markets.id` | **RESTRICT** | Preserve instrument history |
| `provider_instrument_mappings` | `instrument_id` | `instruments.id` | **RESTRICT** | Preserve mapping history |
| `provider_instrument_mappings` | `market_data_provider_id` | `market_data_providers.id` | **RESTRICT** | Preserve provider history |
| `orders` | `trading_account_id` | `trading_accounts.id` | **RESTRICT** | Order history immutable |
| `orders` | `instrument_id` | `instruments.id` | **RESTRICT** | Order history immutable |
| `trades` | `order_id` | `orders.id` | **RESTRICT** | Trade history immutable |
| `trades` | `trading_account_id` | `trading_accounts.id` | **RESTRICT** | Trade history immutable |
| `trades` | `instrument_id` | `instruments.id` | **RESTRICT** | Trade history immutable |
| `positions` | `trading_account_id` | `trading_accounts.id` | **RESTRICT** | Position history immutable |
| `positions` | `instrument_id` | `instruments.id` | **RESTRICT** | Position history immutable |
| `account_transactions` | `trading_account_id` | `trading_accounts.id` | **RESTRICT** | Ledger immutable |
| `balance_reservations` | `trading_account_id` | `trading_accounts.id` | **RESTRICT** | Reservation history immutable |
| `balance_reservations` | `order_id` | `orders.id` | **RESTRICT** | Reservation history immutable |

> **Deactivation Pattern**: `users.status`, `trading_accounts.status`, `instruments.status`, `exchanges.is_active`, `markets.is_active`, `market_data_providers.is_active` — all use enum/boolean flags. No hard deletes on entities with financial children.

---

## 13. Financial Data Types and Precision Summary

| Domain | Column Pattern | Type | Notes |
|---|---|---|---|
| Prices (order, trade, position) | `*_price`, `average_*_price`, `last_price`, `tick_size` | `DECIMAL(28, 10)` | Instrument `price_precision` controls rounding |
| Quantities (authoritative) | `*_quantity`, `quantity_step`, `lot_size`, `min_order_quantity`, `net_quantity`, `filled_quantity`, `remaining_quantity` | `DECIMAL(28, 10)` | **Single authoritative representation.** Instrument `quantity_precision` and `quantity_step` govern validation/rounding. Database scale (10dp) governs storage. No `BIGINT` raw columns in MVP. |
| Notional / Value / P&L | `*_value`, `*_pnl`, `min_order_notional` | `DECIMAL(28, 10)` | |
| Ledger Amounts | `delta`, `balance_after`, `available_balance`, `reserved_balance` | `DECIMAL(28, 10)` | Highest precision for cross-currency safety |
| Fees | `fees` | `DECIMAL(28, 10)` | MVP: `fees = 0`. No `fee_breakdown` JSON. |
| Currency Codes | `currency`, `base_currency`, `quote_currency` | `VARCHAR(10)` | Supports ISO 4217 (INR, USD, EUR) and digital assets (USDT, USDC, BTC, ETH). Not restricted to 3 chars. |

> **Precision Rules**: `DECIMAL(28, 10)` = 18 integer digits + 10 decimal places. Sufficient for all MVP currencies (INR, USDT). Instrument-level `price_precision` (tinyint) and `quantity_precision` (tinyint) define valid tick/step increments. Application validates and rounds to instrument precision before persistence. PHP **never** uses `float`/`double` for financial calculations — uses `brick/math` or equivalent decimal library.
>
> **Future ETH/18dp+ Assets**: Will require a separate fixed-point scaling design with `BIGINT` raw columns. Not designed in MVP. Do not add `*_quantity_raw` columns without complete scale definition, overflow handling, and migration strategy.

---

## 14. Position Accounting: Weighted-Average Cost (MVP)

| Event | Formula |
|-------|---------|
| **Buy (increase long)** | `new_avg = ((old_qty × old_avg) + (buy_qty × buy_price)) / (old_qty + buy_qty)` |
| **Sell (reduce long)** | `realized_pnl += (sell_price - avg_entry_price) × sell_qty`<br>`net_qty -= sell_qty`<br>`avg_entry_price` unchanged |
| **Sell (flip to short)** | **Not allowed in MVP** — sell qty validated ≤ position `net_quantity` |
| **Unrealized P&L** | `unrealized_pnl = (last_price - avg_entry_price) × net_qty` (positive for long, negative for short — MVP only long) |
| **Position close (sell all)** | `realized_pnl += (sell_price - avg_entry_price) × net_qty`<br>`net_qty = 0`, `avg_entry_price = NULL` |

All calculations use decimal-safe arithmetic (`brick/math` or equivalent). No PHP `float`/`double`.

---

## 15. Order, Execution, Ledger, and Position Consistency

### 14.1 Atomic Execution Transaction (MVP: MARKET Only)

**Lock Ordering** (to prevent deadlocks): Always lock in this order:
1. `account_balances` (by `trading_account_id`, `currency`) — BUY orders only
2. `positions` (by `trading_account_id`, `instrument_id`) — SELL orders only

**Execution Flow**:
1. **Fetch & Validate Quote** (outside transaction — **MUST NOT hold any database locks**): Retrieve market quote from provider, validate freshness against `markets.quote_freshness_threshold_seconds` (default 5s), validate bid/ask for required side (BUY=Ask, SELL=Bid). If missing/zero/negative → reject immediately without locking.
2. **Begin Transaction**.
3. **Lock** `account_balances` row for quote currency (`FOR UPDATE`) — BUY only.
4. **Lock** `positions` row for instrument (`FOR UPDATE`) — SELL only.
5. **Revalidate Inside Transaction**: quote timestamp still fresh, instrument active, order `pending`, BUY: `available_balance ≥ order value`; SELL: `net_quantity ≥ order quantity`.
6. **Reservation (BUY only)**: Create `balance_reservations` row with `status = 'active'`, `reserved_amount = order value`. Adjust `account_balances`: `available -= reserved_amount`, `reserved += reserved_amount`.
7. **Create Trade Record**: execution price = validated quote, fees = 0, `configuration_snapshot` = instrument + market config (no fee object).
8. **Update Order**: `filled_quantity = quantity`, `remaining_quantity = 0`, `average_price = price`, `status = 'filled'`.
9. **Update Position** (weighted-average cost):
   - BUY: `new_avg = ((old_qty × old_avg) + (buy_qty × buy_price)) / (old_qty + buy_qty)`; `net_qty += buy_qty`
   - SELL: `realized_pnl += (sell_price - avg_entry_price) × sell_qty`; `net_qty -= sell_qty`
10. **Settle Reservation (BUY only)**: `balance_reservations.status = 'settled'`, `account_balances.reserved_balance -= reserved_amount`.
11. **Insert Ledger Entries** (`account_transactions`): trade settlement (BUY debit / SELL credit), fee=0. `balance_after` computed under `account_balances` row lock. `posting_key` for DB-enforced idempotency.
12. **Commit Transaction**.

If any step fails, full rollback. **No** ledger, balance, reservation, trade, or position changes persisted. The `orders` row (created in Acceptance Phase) remains with `status = 'pending'`. Retry: client resends same `Idempotency-Key` + payload → server finds existing `pending` order → re-attempts execution. If quote stale/invalid on retry: inside transaction, update `order.status = 'rejected'` with `rejection_reason`, release any reservation, commit. Order becomes terminal.

### 14.2 Concurrency Control
- `account_balances`: Row-level lock (`FOR UPDATE`) during BUY execution.
- `positions`: Row-level lock (`FOR UPDATE`) during SELL execution.
- `orders`: Optimistic locking via `updated_at` check for cancellation.
- Idempotency keys on `orders` prevent duplicate order creation from client retries.

### 14.3 Balance Reconciliation
- `account_balances.available_balance + account_balances.reserved_balance` = sum of `account_transactions.delta` for that `(account, currency)` (verified via periodic reconciliation).
- Never update `account_balances` without corresponding `account_transactions` entry.
- `balance_after` serialized via `account_balances` row lock before insert.

---

## 17. MVP vs Deferred Tables

### MVP Tables (Required for Initial Paper-Trading Release) — 14 Tables (13 New + 1 Existing `users`)
| Table | Status | Reason |
|---|---|---|
| `users` | **Exists** (Laravel default) | Authentication identity |
| `asset_classes` | **New** | Reference: stock, crypto |
| `exchanges` | **New** | Reference: NSE, BSE (proposed, subject to provider support) |
| `markets` | **New** | Reference: EQ, SPOT, etc. |
| `market_data_providers` | **New** | Provider config (at least one for stocks, one for crypto) |
| `trading_accounts` | **New** | User's paper account (1:1 MVP) |
| `account_balances` | **New** | Multi-currency available/reserved balances |
| `instruments` | **New** | Tradable instrument master with precision/tick config |
| `provider_instrument_mappings` | **New** | Map internal instruments to provider symbols |
| `orders` | **New** | Order placement and lifecycle (MARKET only) |
| `trades` | **New** | Execution records with configuration snapshots |
| `positions` | **New** | Unified portfolio positions (net qty, avg entry, P&L) |
| `account_transactions` | **New** | Append-only ledger with signed deltas |
| `balance_reservations` | **New** | Fund locking for orders |

**Exact new migrations required: 13** (users table already exists from Laravel default migration).

### Deferred Tables (Post-MVP) — 8 Tables
| Table | Deferral Reason |
|---|---|
| `user_profiles` | Not needed for trading; add when profile features built |
| `trading_configurations` | Start with instrument-level config columns on `instruments`; generalize when multi-scope overrides needed |
| `market_sessions` | Not needed for 24/7 crypto; add when stock market hours enforcement built |
| `market_holidays` | Not needed for MVP; add when stock holiday calendar required |
| `order_events` | Audit trail; reconstruct from order status changes initially |
| `watchlists` | Frontend feature; not required for core trading engine |
| `watchlist_items` | Frontend feature; not required for core trading engine |
| `holdings` | Separate delivery tracking; unified `positions` covers MVP |

> **Recommendation**: Generate migrations only for MVP tables. Deferred tables added in subsequent migrations as features require them.

---

## 18. Confirmed MVP Decisions (Schema Finalized)

The following decisions are **confirmed** and reflected in the schema above. No further decisions block migration generation.

1. **One trading account per user** — enforced by unique constraint on `trading_accounts.user_id`.
2. **NSE and BSE** are proposed reference data for `exchanges` table, subject to provider support.
3. **Instrument-level trading configuration** stored on `instruments` table (tick_size, quantity_step, price_precision, quantity_precision, min_order_quantity, min_order_notional, lot_size). `trading_configurations` table deferred.
4. **Market data storage** — deferred decision; not in MVP schema.
5. **Partial fills: MVP = No** — all-or-nothing for instant MARKET orders.
6. **Balance reservation** — required for MARKET buy orders (reserves quote currency).
7. **Supported account currencies**: INR and USDT (USDT required if crypto markets use USDT quote). No implicit FX conversion. Currency codes stored as `VARCHAR(10)`.
8. **Fees: MVP = Zero** — `trades.fees = 0` (DECIMAL). No fee configuration JSON on instruments or trades. Fee framework deferred.
9. **Idempotency**: Client-generated UUID v4 in `Idempotency-Key` header, scoped to `trading_account_id`. Same key + same payload = return original; same key + different payload = 409 Conflict. No TTL in MVP.
10. **Order types: MVP = MARKET only** — LIMIT, STOP_LOSS, STOP_LOSS_MARKET deferred. No validity types (DAY/IOC/GTC). No price/trigger_price columns.
11. **Position accounting: Weighted-average cost** — formulas documented in Section 14. No short selling (sell qty ≤ net_qty).
12. **Quote freshness**: `markets.quote_freshness_threshold_seconds` default 5s, checked against provider quote timestamps.
13. **Currency codes**: `VARCHAR(10)` supporting ISO 4217 and digital asset symbols (USDT, USDC, BTC, ETH).
14. **Instrument relationships**: `instruments` stores only `market_id` (authoritative). Exchange and asset_class derived via `markets` relationship.
15. **Provider mapping uniqueness**: Dual unique constraints — (instrument_id, provider_id) and (provider_id, provider_symbol).
16. **FK deletion policy**: `ON DELETE RESTRICT` on all financial history. Parent entities deactivated via status flags, not deleted.
17. **Initial virtual balances**: Configurable via `PAPER_TRADING_INITIAL_BALANCE` env, provisioned through ledger `account_transactions` (category: `deposit`).

Do not generate production migrations based solely on this conceptual document. First finalize the schema and relationships with the project owner.