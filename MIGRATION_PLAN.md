# Tradewise API — Migration Plan (MVP)

**Status:** Awaiting Approval  
**Date:** 2026-12-06  

---

## Executive Summary

This plan addresses the schema consistency issues identified in the documentation review and presents the finalized MVP table list, migration batches, column types, and constraints for the initial paper-trading release.

### Key Corrections Applied

| Issue | Resolution |
|-------|------------|
| **Quantity representation** | Remove `quantity_raw` BIGINT columns from MVP. `DECIMAL(28,10)` is the single authoritative quantity representation. Instrument `quantity_precision`, `quantity_step`, `tick_size` govern validation/rounding; database precision governs storage. PHP financial calculations use decimal-safe arithmetic only — never floating-point. |
| **Table inventory** | Fixed: 14 MVP tables (13 new + 1 existing `users`), 8 deferred tables. |
| **Deferred configuration** | `trading_configurations` table deferred entirely. Instrument-level config stays on `instruments`. **Fee configuration JSON removed from `instruments`** — MVP fees are zero, `trades.fees = 0` as `DECIMAL(28,10)`. |
| **MVP order types** | **MARKET only** for initial release. LIMIT, STOP_LOSS, STOP_LOSS_MARKET deferred. No validity types (DAY/IOC/GTC) for MARKET-only MVP. |
| **Position accounting** | Weighted-average cost (moving average). No short selling in MVP. Realized P&L on sell against weighted average. Unrealized P&L = (last_price - avg_entry_price) × net_qty. Formulas documented below. |
| **Market sessions** | `market_sessions` and `market_holidays` deferred. Execution rejects stale/unavailable quotes via `markets.quote_freshness_threshold_seconds`. |
| **Provider independence** | `market_data_providers` and `provider_instrument_mappings` are MVP (generic). No provider-specific seed data. |
| **Currency codes** | `VARCHAR(10)` instead of `CHAR(3)` to support ISO 4217 (e.g., INR, USD) and digital asset codes (e.g., USDT, USDC, BTC). |
| **Provider mapping uniqueness** | Dual uniqueness: (1) one internal instrument → one provider mapping per provider, (2) one provider external symbol → one internal instrument per provider. |
| **Instrument relationships** | `instruments` stores **only `market_id`** (authoritative). `exchange_id` and `asset_class_id` removed from `instruments` — derived via `markets` relationship. Consistency guaranteed by FK to `markets`. |
| **Cascade deletion** | Financial history protected: `RESTRICT` on parent deletion for orders, trades, account_transactions, balance_reservations. User/account deactivation via `status` enum, not deletion. |

---

## Final MVP Table List (14 Tables = 13 New Migrations + 1 Existing)

| # | Table | Domain | Status | Dependencies |
|---|-------|--------|--------|--------------|
| 1 | `users` | Auth | **Exists** (Laravel default) | — |
| 2 | `asset_classes` | Market/Instrument | **New** | — |
| 3 | `exchanges` | Market/Instrument | **New** | — |
| 4 | `markets` | Market/Instrument | **New** | `exchanges`, `asset_classes` |
| 5 | `market_data_providers` | Market Data | **New** | — |
| 6 | `trading_accounts` | User/Account | **New** | `users` |
| 7 | `account_balances` | Funds | **New** | `trading_accounts` |
| 8 | `instruments` | Market/Instrument | **New** | `markets` |
| 9 | `provider_instrument_mappings` | Market Data | **New** | `instruments`, `market_data_providers` |
| 10 | `orders` | Order | **New** | `trading_accounts`, `instruments` |
| 11 | `trades` | Trading | **New** | `orders`, `trading_accounts`, `instruments` |
| 12 | `positions` | Portfolio | **New** | `trading_accounts`, `instruments` |
| 13 | `account_transactions` | Funds/Ledger | **New** | `trading_accounts` |
| 14 | `balance_reservations` | Funds/Ledger | **New** | `trading_accounts`, `orders` |

**Exact new migrations required: 13** (users table already exists from Laravel default migration).

---

## Migration Batches & Dependency Order

### Batch 1: Foundation (Reference Data)
```bash
# 1. asset_classes
# 2. exchanges
# 3. markets                    (FK → exchanges, asset_classes)
# 4. market_data_providers
```

### Batch 2: Account & Instrument Core
```bash
# 5. trading_accounts           (FK → users, RESTRICT on user delete)
# 6. account_balances           (FK → trading_accounts, RESTRICT)
# 7. instruments                (FK → markets only — exchange/asset_class derived)
# 8. provider_instrument_mappings (FK → instruments, market_data_providers, RESTRICT)
```

### Batch 3: Trading Core
```bash
# 9. orders                     (FK → trading_accounts, instruments, RESTRICT)
# 10. trades                    (FK → orders, trading_accounts, instruments, RESTRICT)
# 11. positions                 (FK → trading_accounts, instruments, RESTRICT)
```

### Batch 4: Funds & Ledger
```bash
# 12. account_transactions      (FK → trading_accounts, RESTRICT)
# 13. balance_reservations      (FK → trading_accounts, orders, RESTRICT)
```

---

## Complete Column-by-Column Definitions (13 New Tables)

### 1. `asset_classes`
| Column | Laravel Type | Nullable | Default | Constraints |
|--------|--------------|----------|---------|-------------|
| `id` | `bigIncrements` | No | — | PK |
| `code` | `string(50)` | No | — | Unique (`asset_classes_code_unique`) |
| `name` | `string(100)` | No | — | — |
| `description` | `text` | Yes | null | — |
| `created_at` | `timestamp` | No | — | — |
| `updated_at` | `timestamp` | No | — | — |

**Indexes**: `code` (unique)

---

### 2. `exchanges`
| Column | Laravel Type | Nullable | Default | Constraints |
|--------|--------------|----------|---------|-------------|
| `id` | `bigIncrements` | No | — | PK |
| `code` | `string(50)` | No | — | Unique (`exchanges_code_unique`) |
| `name` | `string(100)` | No | — | — |
| `country` | `char(2)` | Yes | null | ISO 3166-1 alpha-2 |
| `timezone` | `string(50)` | No | — | e.g., 'Asia/Kolkata', 'UTC' |
| `is_active` | `boolean` | No | true | — |
| `created_at` | `timestamp` | No | — | — |
| `updated_at` | `timestamp` | No | — | — |

**Indexes**: `code` (unique), `is_active`

---

### 3. `markets`
| Column | Laravel Type | Nullable | Default | Constraints |
|--------|--------------|----------|---------|-------------|
| `id` | `bigIncrements` | No | — | PK |
| `exchange_id` | `foreignId` | No | — | FK → `exchanges.id` (RESTRICT) |
| `asset_class_id` | `foreignId` | No | — | FK → `asset_classes.id` (RESTRICT) |
| `code` | `string(50)` | No | — | — |
| `name` | `string(100)` | No | — | — |
| `quote_freshness_threshold_seconds` | `unsignedSmallInteger` | No | 5 | Max quote age before rejection |
| `is_active` | `boolean` | No | true | — |
| `created_at` | `timestamp` | No | — | — |
| `updated_at` | `timestamp` | No | — | — |

**Unique**: `(exchange_id, asset_class_id, code)` → `markets_exchange_asset_class_code_unique`  
**Indexes**: `is_active`, `exchange_id`, `asset_class_id`

---

### 4. `market_data_providers`
| Column | Laravel Type | Nullable | Default | Constraints |
|--------|--------------|----------|---------|-------------|
| `id` | `bigIncrements` | No | — | PK |
| `code` | `string(50)` | No | — | Unique (`market_data_providers_code_unique`) |
| `name` | `string(100)` | No | — | — |
| `base_url` | `string(255)` | Yes | null | — |
| `supported_asset_classes` | `json` | Yes | null | Array of asset_class codes (e.g., `["stock", "crypto"]`) |
| `config` | `json` | Yes | null | Provider-specific configuration |
| `is_active` | `boolean` | No | true | — |
| `created_at` | `timestamp` | No | — | — |
| `updated_at` | `timestamp` | No | — | — |

**Indexes**: `code` (unique), `is_active`

---

### 5. `trading_accounts`
| Column | Laravel Type | Nullable | Default | Constraints |
|--------|--------------|----------|---------|-------------|
| `id` | `bigIncrements` | No | — | PK |
| `user_id` | `foreignId` | No | — | FK → `users.id` (RESTRICT) |
| `status` | `enum(['active','suspended','closed'])` | No | 'active' | — |
| `created_at` | `timestamp` | No | — | — |
| `updated_at` | `timestamp` | No | — | — |

**Unique**: `user_id` → `trading_accounts_user_id_unique` (1:1 MVP)  
**Indexes**: `user_id`, `status`

> **Note**: No `base_currency` column in MVP. Currency balances managed via `account_balances`. Initial virtual balance provisioned via ledger `deposit` transaction.

---

### 6. `account_balances`
| Column | Laravel Type | Nullable | Default | Constraints |
|--------|--------------|----------|---------|-------------|
| `id` | `bigIncrements` | No | — | PK |
| `trading_account_id` | `foreignId` | No | — | FK → `trading_accounts.id` (RESTRICT) |
| `currency` | `string(10)` | No | — | ISO 4217 or digital asset symbol (e.g., INR, USDT) |
| `available_balance` | `decimal(28,10)` | No | 0 | Funds available for new orders |
| `reserved_balance` | `decimal(28,10)` | No | 0 | Funds locked for pending orders |
| `created_at` | `timestamp` | No | — | — |
| `updated_at` | `timestamp` | No | — | — |

**Unique**: `(trading_account_id, currency)` → `account_balances_account_currency_unique`  
**Indexes**: `trading_account_id`, `currency`

**Semantics**:
- `available_balance` = funds free to reserve for new orders
- `reserved_balance` = sum of `reserved_amount` from `balance_reservations` with status `active`
- **Invariant**: `available_balance + reserved_balance` = running ledger balance (sum of `account_transactions.delta` for this account+currency)
- Updated transactionally with ledger inserts and reservation state changes

---

### 7. `instruments`
| Column | Laravel Type | Nullable | Default | Constraints |
|--------|--------------|----------|---------|-------------|
| `id` | `bigIncrements` | No | — | PK |
| `market_id` | `foreignId` | No | — | FK → `markets.id` (RESTRICT) — **authoritative** |
| `symbol` | `string(50)` | No | — | Exchange-native symbol (e.g., 'RELIANCE', 'BTCUSDT') |
| `display_name` | `string(150)` | No | — | Human-readable name |
| `base_currency` | `string(10)` | Yes | null | Required for crypto pairs (e.g., 'BTC') |
| `quote_currency` | `string(10)` | No | — | ISO 4217 or digital asset symbol (e.g., 'INR', 'USDT') |
| `price_precision` | `unsignedTinyInteger` | No | 2 | Max decimal places for prices (≤ 10 for MVP) |
| `quantity_precision` | `unsignedTinyInteger` | No | 0 | Max decimal places for quantities (≤ 10 for MVP) |
| `tick_size` | `decimal(28,10)` | No | 0.01 | Minimum price increment |
| `quantity_step` | `decimal(28,10)` | No | 1 | Minimum quantity increment |
| `min_order_quantity` | `decimal(28,10)` | No | 1 | Minimum order quantity |
| `min_order_notional` | `decimal(28,10)` | Yes | null | Minimum order value (quote currency) |
| `lot_size` | `decimal(28,10)` | No | 1 | Lot size (stocks) or 1 (crypto) |
| `status` | `enum(['active','suspended','delisted'])` | No | 'active' | — |
| `created_at` | `timestamp` | No | — | — |
| `updated_at` | `timestamp` | No | — | — |

**Unique**: `(market_id, symbol)` → `instruments_market_symbol_unique`  
**Indexes**: `market_id`, `status`, `quote_currency`

**Precision Rules (MVP)**:
- `price_precision` ≤ 10, `quantity_precision` ≤ 10 — enforced at application layer
- Values exceeding instrument precision are **rejected** (not silently rounded)
- `DECIMAL(28,10)` storage accommodates max 10dp; tick/step validation uses instrument config

---

### 8. `provider_instrument_mappings`
| Column | Laravel Type | Nullable | Default | Constraints |
|--------|--------------|----------|---------|-------------|
| `id` | `bigIncrements` | No | — | PK |
| `instrument_id` | `foreignId` | No | — | FK → `instruments.id` (RESTRICT) |
| `market_data_provider_id` | `foreignId` | No | — | FK → `market_data_providers.id` (RESTRICT) |
| `provider_symbol` | `string(100)` | No | — | Provider-specific symbol (e.g., 'NSE:RELIANCE', 'BINANCE:BTCUSDT') |
| `provider_exchange` | `string(50)` | Yes | null | Provider-specific exchange code |
| `is_primary` | `boolean` | No | false | Primary mapping for this instrument/provider |
| `created_at` | `timestamp` | No | — | — |
| `updated_at` | `timestamp` | No | — | — |

**Unique Constraints**:
1. `(instrument_id, market_data_provider_id)` → `provider_mappings_instrument_provider_unique` (one internal instrument → one mapping per provider)
2. `(market_data_provider_id, provider_symbol)` → `provider_mappings_provider_symbol_unique` (one provider symbol → one internal instrument per provider)

**Indexes**: `instrument_id`, `market_data_provider_id`, `provider_symbol`, `is_primary`

> **Exchange collision prevention**: `provider_symbol` includes provider-specific exchange context (e.g., `NSE:RELIANCE` vs `BSE:RELIANCE`). The dual uniqueness ensures no ambiguity within a single provider.

---

### 9. `orders` (MVP: MARKET Only)
| Column | Laravel Type | Nullable | Default | Constraints |
|--------|--------------|----------|---------|-------------|
| `id` | `bigIncrements` | No | — | PK |
| `trading_account_id` | `foreignId` | No | — | FK → `trading_accounts.id` (RESTRICT) |
| `instrument_id` | `foreignId` | No | — | FK → `instruments.id` (RESTRICT) |
| `side` | `enum(['buy','sell'])` | No | — | — |
| `order_type` | `enum(['MARKET'])` | No | 'MARKET' | MVP: only MARKET |
| `quantity` | `decimal(28,10)` | No | — | Order quantity (validated against instrument precision/step) |
| `filled_quantity` | `decimal(28,10)` | No | 0 | Executed quantity |
| `remaining_quantity` | `decimal(28,10)` | No | 0 | `quantity - filled_quantity` |
| `average_price` | `decimal(28,10)` | Yes | null | VWAP of fills (MVP: single fill = execution price) |
| `status` | `enum(['pending','filled','cancelled','rejected'])` | No | 'pending' | — |
| `rejection_reason` | `string(255)` | Yes | null | Populated when status = 'rejected' |
| `idempotency_key` | `string(100)` | Yes | null | Client UUID v4; see idempotency section |
| `request_payload_hash` | `string(64)` | Yes | null | SHA-256 hex of canonical request payload for idempotency validation |
| `created_at` | `timestamp` | No | — | — |
| `updated_at` | `timestamp` | No | — | — |

**Unique**: `(trading_account_id, idempotency_key)` → `orders_account_idempotency_unique`  
**Indexes**: `(trading_account_id, status)`, `(instrument_id, status)`, `idempotency_key`

**Order Lifecycle (MARKET-only instant execution)**:
1. **Quote fetch & validation** (outside any DB transaction): Retrieve provider quote, validate freshness (≤ `markets.quote_freshness_threshold_seconds`), validate bid/ask availability for side. Reject immediately if invalid/stale — no DB state changed.
2. **Acceptance Phase** (outside DB transaction):
   - Create `orders` row with `status = 'pending'`, store `idempotency_key` and `request_payload_hash`.
   - Return 201 (or 200 if idempotent replay).
3. **Atomic execution transaction**:
   - Lock `account_balances` (buy: quote currency; sell: not needed for cash) and `positions` (sell only) via `FOR UPDATE`
   - Revalidate: instrument active, order still `pending`, sufficient `available_balance` (buy) or `net_quantity ≥ quantity` (sell), quote still fresh
   - Create `balance_reservations` row with `status = 'active'` (for buy orders; not used for sells)
   - Adjust `account_balances`: buy → `available -= reserved_amount`, `reserved += reserved_amount`
   - Create `trade` record with execution price, fees=0, configuration_snapshot
   - Update `order`: `filled_quantity = quantity`, `remaining_quantity = 0`, `average_price = price`, `status = 'filled'`
   - Update `position`: weighted-average cost buy / realized P&L sell
   - Settle reservation: `balance_reservations.status = 'settled'`, `account_balances.reserved -= reserved_amount`
   - Insert `account_transactions` ledger entries (trade settlement debit/credit, fee=0)
   - Commit
4. **On execution transaction failure**: Full rollback. **No** ledger, balance, reservation, trade, or position changes persisted.
   - The `orders` row (created in Acceptance Phase, step 2) **remains** with `status = 'pending'`.
   - Retry: client resends same `Idempotency-Key` + payload → server finds existing `pending` order → re-attempts execution from step 3.
   - If quote is stale/invalid on retry: inside transaction, update `order.status = 'rejected'` with `rejection_reason`, release any reservation, commit. Order becomes terminal.

> **No `open` state for MARKET-only MVP** — instant execution goes directly from `pending` to `filled`/`rejected` in one transaction. `cancelled` only if user cancels before execution starts (separate cancellation endpoint with own locking).

**Idempotency Mechanism**:
- Client sends `Idempotency-Key` header (UUID v4) + request body
- Server canonicalizes payload: JSON of `{instrument_id, side, quantity, order_type}` with **quantity as exact decimal string** (no float conversion), sorted keys, no whitespace
- Computes `request_payload_hash` = SHA-256 hex of canonical payload
- On order creation:
  - Key not found → create order, store key + hash, return 201
  - Key exists + hash matches → return existing order (200)
  - Key exists + hash differs → return 409 Conflict
- No TTL in MVP (keys persist indefinitely)

**Deferred Columns**: `validity`, `price`, `trigger_price`, `expires_at` — not used for MARKET-only MVP.

---

### 10. `trades`
| Column | Laravel Type | Nullable | Default | Constraints |
|--------|--------------|----------|---------|-------------|
| `id` | `bigIncrements` | No | — | PK |
| `order_id` | `foreignId` | No | — | FK → `orders.id` (RESTRICT) |
| `trading_account_id` | `foreignId` | No | — | FK → `trading_accounts.id` (RESTRICT) |
| `instrument_id` | `foreignId` | No | — | FK → `instruments.id` (RESTRICT) |
| `side` | `enum(['buy','sell'])` | No | — | — |
| `quantity` | `decimal(28,10)` | No | — | Executed quantity (= order.quantity for MVP) |
| `price` | `decimal(28,10)` | No | — | Execution price (validated quote) |
| `value` | `decimal(28,10)` | No | — | `quantity × price` (notional) |
| `fees` | `decimal(28,10)` | No | 0 | MVP: zero fees |
| `quote_source` | `string(50)` | No | — | Provider code (from `market_data_providers.code`) |
| `quote_timestamp` | `timestamp` | No | — | Quote timestamp from provider |
| `execution_timestamp` | `timestamp` | No | `CURRENT_TIMESTAMP` | Server execution time |
| `configuration_snapshot` | `json` | No | — | Effective instrument config at execution (see below) |
| `created_at` | `timestamp` | No | — | — |

**Unique**: `order_id` → `trades_order_id_unique` (MVP: one trade per order)  
**Indexes**: `(trading_account_id, created_at)`, `(instrument_id, created_at)`

**Configuration Snapshot (JSON)** — captured at execution for audit:
```json
{
  "instrument": {
    "tick_size": "0.01",
    "quantity_step": "1",
    "price_precision": 2,
    "quantity_precision": 0,
    "min_order_quantity": "1",
    "lot_size": "1"
  },
  "market": {
    "quote_freshness_threshold_seconds": 5
  }
}
```
> No `fees` object in MVP (zero fees). `configuration_snapshot` ensures historical trade interpretation remains correct if instrument config changes later.

**Execution Evidence Stored**:
- Quote source (`quote_source`) + quote timestamp (`quote_timestamp`) — from validated provider quote
- Execution timestamp (`execution_timestamp`) — server time at commit
- Executed quantity/price/notional (`quantity`, `price`, `value`)
- Fees (`fees` = 0 for MVP)
- Configuration snapshot (instrument + market rules at execution time)

---

### 11. `positions`
| Column | Laravel Type | Nullable | Default | Constraints |
|--------|--------------|----------|---------|-------------|
| `id` | `bigIncrements` | No | — | PK |
| `trading_account_id` | `foreignId` | No | — | FK → `trading_accounts.id` (RESTRICT) |
| `instrument_id` | `foreignId` | No | — | FK → `instruments.id` (RESTRICT) |
| `net_quantity` | `decimal(28,10)` | No | 0 | Net position (positive = long, negative not allowed in MVP) |
| `average_entry_price` | `decimal(28,10)` | Yes | null | Weighted-average cost (null when flat) |
| `realized_pnl` | `decimal(28,10)` | No | 0 | Cumulative realized P&L |
| `unrealized_pnl` | `decimal(28,10)` | No | 0 | Current unrealized P&L |
| `last_price` | `decimal(28,10)` | Yes | null | Last mark price for unrealized calc |
| `last_price_at` | `timestamp` | Yes | null | Timestamp of last_price |
| `updated_at` | `timestamp` | No | — | — |

**Unique**: `(trading_account_id, instrument_id)` → `positions_account_instrument_unique`  
**Indexes**: `trading_account_id`, `instrument_id`, `net_quantity`

**Accounting (Weighted-Average Cost)**:
- **Buy**: `new_avg = ((old_qty × old_avg) + (buy_qty × buy_price)) / (old_qty + buy_qty)`
- **Sell**: `realized_pnl += (sell_price - avg_entry_price) × sell_qty`; `net_qty -= sell_qty`; `avg_entry_price` unchanged
- **Short sell**: Rejected (validated: sell_qty ≤ net_qty)
- **Unrealized**: `unrealized_pnl = (last_price - avg_entry_price) × net_qty`
- **Close all**: `realized_pnl += (sell_price - avg_entry_price) × net_qty`; `net_qty = 0`; `avg_entry_price = NULL`

---

### 12. `account_transactions` (Append-Only Ledger)
| Column | Laravel Type | Nullable | Default | Constraints |
|--------|--------------|----------|---------|-------------|
| `id` | `bigIncrements` | No | — | PK |
| `trading_account_id` | `foreignId` | No | — | FK → `trading_accounts.id` (RESTRICT) |
| `currency` | `string(10)` | No | — | ISO 4217 or digital asset symbol |
| `delta` | `decimal(28,10)` | No | — | Signed: positive = credit, negative = debit |
| `category` | `enum(['trade_settlement','fee','deposit','withdrawal','adjustment'])` | No | — | — |
| `balance_after` | `decimal(28,10)` | No | — | Running balance after this entry |
| `reference_type` | `string(50)` | Yes | null | `trade`, `deposit`, `adjustment` |
| `reference_id` | `unsignedBigInteger` | Yes | null | FK to reference entity |
| `posting_key` | `string(100)` | No | — | Deterministic idempotency key (see below) |
| `description` | `string(255)` | Yes | null | Human-readable description |
| `created_at` | `timestamp` | No | — | — |

**Unique**: `(trading_account_id, currency, posting_key)` → `account_transactions_posting_key_unique`  
**Indexes**: `(trading_account_id, currency, created_at)`, `category`

**Ledger Semantics**:
- **Append-only**: No updates, no deletes. Every financial movement = new row.
- **Signed delta**: Credit = positive, Debit = negative.
- **Running balance**: `balance_after` = previous row's `balance_after` + `delta` (or `delta` if first row).
- **Per-account/per-currency**: Balance calculated by summing deltas for `(trading_account_id, currency)`.
- **Serialization**: `balance_after` computed under `account_balances` row lock (`FOR UPDATE`) for the account/currency before insert — guarantees sequential, non-racy balance calculation.
- **Idempotency (DB-enforced)**: `posting_key` is a deterministic, non-null string per financial event:
  - Trade settlement: `trade:{trade_id}:settlement`
  - Fee: `trade:{trade_id}:fee`
  - Deposit: `deposit:{deposit_id}` (external reference)
  - Adjustment: `adjustment:{adjustment_id}`
  - Unique constraint on `(trading_account_id, currency, posting_key)` prevents duplicate ledger entries at DB level.
- **No `pnl_realized` category**: Realized P&L is a **position metric** (stored on `positions.realized_pnl`), not a separate cash movement. Sale proceeds are credited via `trade_settlement` (credit = notional - fees). No double-counting.
- **Reconciliation**: Latest `balance_after` per `(account, currency)` must equal `account_balances.available_balance + account_balances.reserved_balance`.
- **Categories**:
  - `trade_settlement`: Buy (debit = notional + fees) / Sell (credit = notional - fees)
  - `fee`: Debit (MVP: always 0)
  - `deposit`: Credit (initial virtual balance, simulated top-ups)
  - `withdrawal`: Debit (simulated withdrawals)
  - `adjustment`: Manual corrections (audit trail required)

---

### 13. `balance_reservations`
| Column | Laravel Type | Nullable | Default | Constraints |
|--------|--------------|----------|---------|-------------|
| `id` | `bigIncrements` | No | — | PK |
| `trading_account_id` | `foreignId` | No | — | FK → `trading_accounts.id` (RESTRICT) |
| `currency` | `string(10)` | No | — | Matches order's instrument quote_currency |
| `order_id` | `foreignId` | No | — | FK → `orders.id` (RESTRICT) |
| `reserved_amount` | `decimal(28,10)` | No | — | Amount reserved (order value + fees) |
| `status` | `enum(['active','released','settled'])` | No | 'active' | — |
| `created_at` | `timestamp` | No | — | — |
| `updated_at` | `timestamp` | No | — | — |

**Unique**: `order_id` → `balance_reservations_order_id_unique` (one reservation per MARKET order)  
**Indexes**: `(trading_account_id, status)`, `(trading_account_id, currency)`

**Lifecycle States** (MVP: buy orders only; sells use position lock):
| State | When | Effect on `account_balances` |
|-------|------|------------------------------|
| `active` | Inside execution TX after locks acquired (buy only) | `available_balance -= reserved_amount`; `reserved_balance += reserved_amount` |
| `settled` | After trade created, ledger written | `reserved_balance -= reserved_amount` (funds consumed via ledger debit) |
| `released` | On cancellation/rejection before execution | `reserved_balance -= reserved_amount`; `available_balance += reserved_amount` |

**Reconciliation Invariant**:
- Sum of `reserved_amount` for `status = 'active'` = `account_balances.reserved_balance` per `(trading_account_id, currency)`
- No double-counting: a reservation is reflected in `reserved_balance` **iff** status = `active`
- **Sell orders**: No `balance_reservations` row. Position quantity validated via `positions` row lock (`FOR UPDATE`) and `net_quantity ≥ order.quantity` check inside execution transaction.

---

## Foreign Key Deletion Policy (Critical)

**Financial history is never cascade-deleted.** All FKs referencing financial records use `ON DELETE RESTRICT`. Parent records deactivated via `status`/`is_active` flags.

| Child Table | FK Column | References | On Delete |
|-------------|-----------|------------|-----------|
| `trading_accounts` | `user_id` | `users.id` | **RESTRICT** |
| `account_balances` | `trading_account_id` | `trading_accounts.id` | **RESTRICT** |
| `markets` | `exchange_id` | `exchanges.id` | **RESTRICT** |
| `markets` | `asset_class_id` | `asset_classes.id` | **RESTRICT** |
| `instruments` | `market_id` | `markets.id` | **RESTRICT** |
| `provider_instrument_mappings` | `instrument_id` | `instruments.id` | **RESTRICT** |
| `provider_instrument_mappings` | `market_data_provider_id` | `market_data_providers.id` | **RESTRICT** |
| `orders` | `trading_account_id` | `trading_accounts.id` | **RESTRICT** |
| `orders` | `instrument_id` | `instruments.id` | **RESTRICT** |
| `trades` | `order_id` | `orders.id` | **RESTRICT** |
| `trades` | `trading_account_id` | `trading_accounts.id` | **RESTRICT** |
| `trades` | `instrument_id` | `instruments.id` | **RESTRICT** |
| `positions` | `trading_account_id` | `trading_accounts.id` | **RESTRICT** |
| `positions` | `instrument_id` | `instruments.id` | **RESTRICT** |
| `account_transactions` | `trading_account_id` | `trading_accounts.id` | **RESTRICT** |
| `balance_reservations` | `trading_account_id` | `trading_accounts.id` | **RESTRICT** |
| `balance_reservations` | `order_id` | `orders.id` | **RESTRICT** |

---

## Unique Constraints Summary

| Table | Columns | Constraint Name |
|-------|---------|-----------------|
| `users` | `email` | `users_email_unique` |
| `trading_accounts` | `user_id` | `trading_accounts_user_id_unique` |
| `asset_classes` | `code` | `asset_classes_code_unique` |
| `exchanges` | `code` | `exchanges_code_unique` |
| `markets` | `exchange_id`, `asset_class_id`, `code` | `markets_exchange_asset_class_code_unique` |
| `instruments` | `market_id`, `symbol` | `instruments_market_symbol_unique` |
| `market_data_providers` | `code` | `market_data_providers_code_unique` |
| `provider_instrument_mappings` | `instrument_id`, `market_data_provider_id` | `provider_mappings_instrument_provider_unique` |
| `provider_instrument_mappings` | `market_data_provider_id`, `provider_symbol` | `provider_mappings_provider_symbol_unique` |
| `account_balances` | `trading_account_id`, `currency` | `account_balances_account_currency_unique` |
| `orders` | `trading_account_id`, `idempotency_key` | `orders_account_idempotency_unique` |
| `trades` | `order_id` | `trades_order_id_unique` |
| `positions` | `trading_account_id`, `instrument_id` | `positions_account_instrument_unique` |
| `account_transactions` | `trading_account_id`, `currency`, `posting_key` | `account_transactions_posting_key_unique` |
| `balance_reservations` | `order_id` | `balance_reservations_order_id_unique` |

---

## Key Indexes (Query Pattern Driven)

| Table | Columns | Type |
|-------|---------|------|
| `orders` | `trading_account_id`, `status` | Composite |
| `orders` | `instrument_id`, `status` | Composite |
| `trades` | `trading_account_id`, `created_at` | Composite |
| `trades` | `instrument_id`, `created_at` | Composite |
| `account_transactions` | `trading_account_id`, `currency`, `created_at` | Composite |
| `balance_reservations` | `trading_account_id`, `status` | Composite |
| `balance_reservations` | `order_id` | Single |
| `instruments` | `status` | Single |
| `instruments` | `market_id` | Single |
| `market_data_providers` | `is_active` | Single |
| `provider_instrument_mappings` | `provider_symbol` | Single |

---

## Financial Column Types & Precision

| Domain | Columns | Type | Rationale |
|--------|---------|------|-----------|
| **Prices** | `*_price`, `average_*_price`, `last_price`, `tick_size` | `DECIMAL(28, 10)` | Covers INR (2dp), USD (2dp), USDT (6dp), BTC (8dp). Instrument `price_precision` controls rounding. |
| **Quantities** | `*_quantity`, `quantity_step`, `lot_size`, `min_order_quantity`, `net_quantity`, `filled_quantity`, `remaining_quantity` | `DECIMAL(28, 10)` | **Single authoritative representation.** Instrument `quantity_precision` and `quantity_step` govern validation/rounding. Database scale (10dp) governs storage. No `BIGINT` raw columns in MVP. |
| **Notional / Value / P&L** | `*_value`, `*_pnl`, `min_order_notional` | `DECIMAL(28, 10)` | |
| **Ledger Amounts** | `delta`, `balance_after`, `available_balance`, `reserved_balance` | `DECIMAL(28, 10)` | Highest precision for cross-currency safety. |
| **Fees** | `fees` | `DECIMAL(28, 10)` | MVP: `fees = 0`. No `fee_breakdown` JSON. |
| **Currency Codes** | `currency`, `base_currency`, `quote_currency` | `VARCHAR(10)` | Supports ISO 4217 (INR, USD, EUR) and digital assets (USDT, USDC, BTC, ETH). Not restricted to 3 chars. |

> **Precision Rules**: `DECIMAL(28, 10)` = 18 integer digits + 10 decimal places. Sufficient for all MVP currencies (INR, USDT). Instrument-level `price_precision` (tinyint) and `quantity_precision` (tinyint) define valid tick/step increments. **Application validates and rejects values exceeding instrument precision** — no silent rounding. PHP **never** uses `float`/`double` for financial calculations — uses `brick/math` or equivalent decimal library.
>
> **MVP Instrument Precision Cap**: `price_precision ≤ 10` AND `quantity_precision ≤ 10` enforced at instrument creation. Instruments requiring >10dp (e.g., ETH 18dp) are out of MVP scope and require a separate fixed-point design with `BIGINT` raw columns.

---

## Position Accounting: Weighted-Average Cost (MVP)

| Event | Formula |
|-------|---------|
| **Buy (increase long)** | `new_avg = ((old_qty × old_avg) + (buy_qty × buy_price)) / (old_qty + buy_qty)` |
| **Sell (reduce long)** | `realized_pnl += (sell_price - avg_entry_price) × sell_qty`<br>`net_qty -= sell_qty`<br>`avg_entry_price` unchanged |
| **Sell (flip to short)** | **Not allowed in MVP** — sell qty validated ≤ `net_qty` |
| **Unrealized P&L** | `unrealized_pnl = (last_price - avg_entry_price) × net_qty` (positive for long, negative for short — MVP only long) |
| **Position close (sell all)** | `realized_pnl += (sell_price - avg_entry_price) × net_qty`<br>`net_qty = 0`, `avg_entry_price = NULL` |

All calculations use decimal-safe arithmetic (`brick/math` or equivalent). No PHP `float`/`double`.

---

## Idempotency Mechanism (Detailed)

**Client Responsibility**: Generate UUID v4, send in `Idempotency-Key` header with request body.

**Server Validation**:
1. Canonicalize request payload: JSON of `{instrument_id, side, quantity, order_type}` (sorted keys, no whitespace)
2. Compute `request_payload_hash` = SHA-256 hex of canonical payload
3. Check `orders` table for existing row with same `trading_account_id` + `idempotency_key`
   - Not found → Insert new order with `idempotency_key` + `request_payload_hash`
   - Found + hash matches → Return existing order (200 OK)
   - Found + hash differs → Return 409 Conflict ("Idempotency key reused with different payload")

**No TTL** in MVP. Keys persist indefinitely. Client must use new key for new orders.

---

## Initial Virtual Balance & Currencies

**MVP Currencies**: INR (primary), USDT (for crypto quote currency).

**Provisioning**: 
- Configurable via `PAPER_TRADING_INITIAL_BALANCE` env (e.g., `1000000` = ₹10,00,000)
- On user registration + trading account creation:
  - Insert `account_transactions` row: `category = 'deposit'`, `delta = +initial_balance`, `currency = 'INR'`, `balance_after = initial_balance`
  - Insert `account_balances` row: `available_balance = initial_balance`, `reserved_balance = 0`, `currency = 'INR'`
- USDT balance starts at 0. User must simulate USDT deposit via separate `deposit` transaction if trading crypto pairs quoted in USDT.

**No implicit FX conversion**. Orders require available balance in instrument's `quote_currency`.

---

## Provider Mapping Identifiers — Exchange Collision Prevention

- `provider_symbol` **includes provider-specific exchange context** (e.g., `NSE:RELIANCE`, `BSE:RELIANCE`, `BINANCE:BTCUSDT`)
- Unique constraint `(market_data_provider_id, provider_symbol)` ensures **within a single provider**, each external symbol maps to exactly one internal instrument
- Different providers can use the same `provider_symbol` value (e.g., two providers both have `BTCUSDT`) — no cross-provider collision
- `provider_exchange` column captures provider's exchange code separately for debugging/filtering

---

## Existing `users` Table Confirmation

**Verified**: Laravel default migration `0001_01_01_000000_create_users_table.php` exists and has run (batch 1). Columns: `id`, `name`, `email`, `email_verified_at`, `password`, `remember_token`, `created_at`, `updated_at`. Plus `password_reset_tokens` and `sessions` tables.

**No duplicate `users` migration will be created.** The 13 new migrations start from `asset_classes`.

---

## Intentionally Deferred Tables & Columns

### Deferred Tables (8 tables — future migrations)
| Table | Deferral Reason |
|-------|-----------------|
| `user_profiles` | Not needed for trading; add when profile features built |
| `trading_configurations` | Start with instrument-level config columns on `instruments`; generalize when multi-scope overrides needed |
| `market_sessions` | Not needed for 24/7 crypto; add when stock market hours enforcement built |
| `market_holidays` | Not needed for MVP; add when stock holiday calendar required |
| `order_events` | Audit trail; reconstruct from order status changes initially |
| `watchlists` | Frontend feature; not required for core trading engine |
| `watchlist_items` | Frontend feature; not required for core trading engine |
| `holdings` | Separate delivery tracking; unified `positions` covers MVP |

### Deferred Columns on MVP Tables
| Table | Column | Deferral Reason |
|-------|--------|-----------------|
| `instruments` | `fee_config` (JSON) | MVP fees = 0; fee framework deferred |
| `trades` | `fee_breakdown` (JSON) | MVP fees = 0; JSON column deferred |
| `trading_accounts` | `base_currency` override | MVP: single INR base per account; multi-currency via `account_balances` |
| `orders` | `validity` (enum) | MARKET-only MVP executes instantly; no DAY/IOC/GTC needed |
| `orders` | `price`, `trigger_price` | Not used for MARKET orders |

### Deferred Order Types
| Order Type | Status |
|------------|--------|
| MARKET | **MVP** |
| LIMIT | Deferred |
| STOP_LOSS | Deferred |
| STOP_LOSS_MARKET | Deferred |

---

## Confirmed MVP Decisions (All Documented)

- [x] **One trading account per user** — enforced by unique constraint on `trading_accounts.user_id`.
- [x] **NSE and BSE** are proposed reference data for `exchanges` table, subject to provider support.
- [x] **Provider-independent schema** — `market_data_providers` and `provider_instrument_mappings` are generic. Crypto provider and pairs remain external integration decisions.
- [x] **Initial virtual balances** — configurable via env (`PAPER_TRADING_INITIAL_BALANCE`), provisioned through ledger `account_transactions` (category: `deposit`).
- [x] **Quote freshness default** — `markets.quote_freshness_threshold_seconds` default 5s, checked against provider quote timestamps.
- [x] **No short selling** — sell quantity validated ≤ position `net_quantity`.
- [x] **Weighted-average cost accounting** — formulas documented above.
- [x] **No idempotency TTL** — same key + same payload returns original order; same key + different payload returns 409 Conflict. Keys persist indefinitely.
- [x] **MARKET orders execute immediately or reject** — no validity types, no order book. `orders.validity`, `orders.price`, `orders.trigger_price` columns deferred.
- [x] **No implicit currency conversion** — orders require available balance in instrument's `quote_currency`. Cross-currency FX deferred.
- [x] **No fee configuration framework for MVP** — `trades.fees = 0` (`DECIMAL(28,10)`). `fee_breakdown` JSON and `instruments.fee_config` JSON deferred.
- [x] **Instrument precision cap** — `price_precision ≤ 10` and `quantity_precision ≤ 10` enforced; values exceeding rejected.
- [x] **Existing `users` table confirmed** — no duplicate migration.
- [x] **FK RESTRICT on all financial history** — no cascade deletes.

---

## Remaining Ambiguity (None Blocking)

No remaining ambiguity blocks schema approval. All 13 migrations are fully defined with column-by-column specifications, constraints, indexes, and business rule documentation.

---

## Approval Checklist

- [ ] 13 new migrations confirmed (users table exists)
- [ ] Migration batch order confirmed
- [ ] Column-by-column definitions for all 13 tables confirmed
- [ ] Financial column types (`DECIMAL(28,10)` + `VARCHAR(10)` currency) confirmed
- [ ] Single authoritative quantity representation confirmed (no `BIGINT` raw)
- [ ] FK `RESTRICT` deletion policy confirmed for all financial history
- [ ] Instrument → Market only (no duplicate exchange/asset_class on instruments) confirmed
- [ ] Provider mapping dual uniqueness confirmed (including provider_symbol with exchange context)
- [ ] MARKET-only order type confirmed (no validity, price, trigger_price columns)
- [ ] Idempotency mechanism confirmed (request_payload_hash + SHA-256 canonicalization)
- [ ] Instrument precision cap (≤10dp) confirmed with rejection (not silent rounding)
- [ ] Account balance + ledger semantics confirmed (signed delta, running balance, append-only, reconciliation invariant)
- [ ] Reservation lifecycle confirmed (pending/active/released/settled + reserved_balance reconciliation)
- [ ] Trade execution evidence confirmed (quote source/timestamp, qty/price/notional, fees, config snapshot)
- [ ] Weighted-average position accounting formulas confirmed
- [ ] No short selling confirmed
- [ ] No fee framework in MVP confirmed
- [ ] Initial virtual balance currencies (INR + USDT via ledger deposit) confirmed
- [ ] Deferred tables/columns list confirmed

---

**Next Steps After Approval:**
1. ~~Generate 13 migrations in batch order~~ ✅ **Completed**
2. Create models with relationships (derived exchange/asset_class via Market)
3. Add enum casts for status fields
4. ~~Create seeders for reference data (asset_classes, exchanges, markets)~~ ✅ **Completed & Executed**
5. Implement order placement + MARKET execution flow

---

## Reference Data Seeding Milestone (2026-12-07) — **COMPLETED**

### Seeders Created & Executed

| Seeder | Status | Records | Notes |
|---|---|---|---|
| `AssetClassSeeder` | ✅ Executed | 2 | `stock`, `crypto` — both `is_active = true` |
| `ExchangeSeeder` | ✅ Executed | 2 | `NSE`, `BSE` — both `is_active = false` (pending provider support) |
| `MarketSeeder` | ✅ Executed | 2 | `NSE+stock+EQ`, `BSE+stock+EQ` — both `is_active = false`, freshness 5s |

### Registration
- All three seeders registered in `DatabaseSeeder` in dependency order:
  1. `AssetClassSeeder`
  2. `ExchangeSeeder`
  3. `MarketSeeder`

### Implementation Details
- Idempotent seeding using explicit `first()` + `update`/`insert` pattern
- Correct timestamp handling: `created_at` set only on insert, `updated_at` refreshed on both insert and update
- FK resolution by stable codes (`code` columns), not numeric IDs
- No provider records seeded — provider selection pending

### Verified Database State
- `asset_classes`: 2 rows (stock, crypto)
- `exchanges`: 2 rows (NSE, BSE) — inactive
- `markets`: 2 rows (EQ for NSE, EQ for BSE) — inactive
- `market_data_providers`: 0 rows — empty

---

## Phase 1: Binance Spot Foundation Milestone (2026-12-10) — **COMPLETED**

### Migrations Created & Executed (Batch 2)

| Migration | Table | Columns Added / Table Created |
|---|---|---|
| `2026_12_10_110842_add_execution_pricing_mode_to_trading_accounts_table` | `trading_accounts` | `execution_pricing_mode` enum(BID_ASK, LAST_TRADED_PRICE) default 'BID_ASK' |
| `2026_12_10_110848_add_market_columns_to_instruments_table` | `instruments` | `is_tradable` bool default false, `market_min_qty` decimal(28,10) nullable, `market_max_qty` decimal(28,10) nullable, `market_step_size` decimal(28,10) nullable |
| `2026_12_10_110859_add_provider_status_to_provider_instrument_mappings_table` | `provider_instrument_mappings` | `provider_status` varchar(20) nullable, `last_synced_at` timestamp nullable, `sync_status` enum(pending/synced/failed) default 'pending' |
| `2026_12_10_110926_create_market_quotes_table` | `market_quotes` (new) | 19 columns: id, instrument_id (FK RESTRICT), provider_code default 'binance', bid/ask/last price/qty/timestamp fields, created_at/updated_at. Indexes: unique(instrument_id, provider_code), idx(bid_ask_receive_time), idx(last_receive_time) |

### Seeders Created & Executed

| Seeder | Status | Records | Notes |
|---|---|---|---|
| `BinanceFoundationSeeder` | ✅ Executed | 3 entities | Binance exchange, Crypto Spot market, Binance market-data provider |

### BinanceFoundationSeeder Details
- **Exchange**: `BINANCE` / `Binance` / country `XX` / timezone `UTC` / `is_active = true`
- **Market**: `SPOT` / `Crypto Spot` / exchange_id→Binance / asset_class_id→crypto / `quote_freshness_threshold_seconds = 5` / `is_active = true`
- **Market Data Provider**: `binance` / `Binance Market Data` / `base_url = https://api.binance.com` / `supported_asset_classes = ["crypto"]` / `config = {"rest": {"base_path": "/api/v3"}}` / `is_active = true`
- **Idempotent**: Uses upsert-by-unique-code pattern; safe to rerun
- **Dependencies**: Registered in `DatabaseSeeder` after `MarketSeeder`
- **NSE/BSE preserved**: Unchanged (inactive, pending stock provider)

### Composer Dependency
- `ext-bcmath` declared as required platform dependency in `composer.json` (no `composer update` executed per instructions)

### Verified Database State (Post Phase 1)
- `exchanges`: 3 rows (NSE inactive, BSE inactive, **BINANCE active**)
- `markets`: 3 rows (NSE EQ inactive, BSE EQ inactive, **BINANCE SPOT active**)
- `market_data_providers`: 1 row (**binance active**, crypto only)
- `trading_accounts`: `execution_pricing_mode` column present with default `BID_ASK`
- `instruments`: 4 new market constraint columns present with correct defaults/nullability
- `provider_instrument_mappings`: 3 new sync tracking columns present with correct defaults
- `market_quotes`: Table created with all 19 columns, FK (RESTRICT), unique + 2 indexes

### Remaining for Subsequent Phases
- Binance WebSocket integration (quote stream → `market_quotes` upserts)
- Order execution engine reading from `market_quotes` with `execution_pricing_mode` logic
- No instruments or provider mappings seeded in Phase 1

---

## Phase 2A: Binance REST Integration & Instrument Sync (2026-12-14) — **COMPLETED**

### Implementation (No Migrations — No Schema Changes)

| Component | File | Purpose |
|---|---|---|
| Config | `config/binance.php` | Base URL, timeouts, quote currencies, eligible statuses, market types |
| REST Client | `app/Services/MarketData/Binance/BinanceRestClient.php` | Public `GET /api/v3/exchangeInfo` with retry on 5xx/429/connection errors |
| Parser | `app/Services/MarketData/Binance/BinanceExchangeInfoParser.php` | Eligibility filtering (USDT Spot, TRADING) + filter parsing (PRICE_FILTER, LOT_SIZE, MARKET_LOT_SIZE, MIN_NOTIONAL, NOTIONAL) |
| DTOs | `app/Services/MarketData/Binance/Data/BinanceSymbolData.php`, `BinanceFilterData.php` | Decimal-safe value objects with precision calculation |
| Sync Service | `app/Services/MarketData/Binance/BinanceInstrumentSyncService.php` | DB-transactional create/update of `instruments` + `provider_instrument_mappings`; preserves financial history |
| CLI Command | `app/Console/Commands/BinanceInstrumentSyncCommand.php` | `binance:sync-instruments` with `--list`, `--select`, `--dry-run`, `--handle-delisted`, `--all` |
| Models | `app/Models/{AssetClass,Exchange,Market,MarketDataProvider,Instrument,ProviderInstrumentMapping,Order,Trade,Position,TradingAccount}.php` | Eloquent models with decimal casts |

### Memory-Efficient Response Parsing

Binance `exchangeInfo` returns ~18MB raw JSON (1400+ symbols). Full decode exceeds 128MB PHP limit.
Solution: `BinanceRestClient::parseExchangeInfoStream()` extracts `symbols` array substring, parses each symbol object individually via bracket counting, early-filters for USDT/SPOT/TRADING, and keeps only required fields. Peak memory stays under 128MB.

### CLI Workflow

```bash
# 1. List eligible USDT Spot symbols (~541 at implementation time — undated point-in-time count)
php artisan binance:sync-instruments --list

# 2. Preview sync (no changes) — comma-separated or repeated flags
php artisan binance:sync-instruments --select=BTCUSDT,ETHUSDT,BNBUSDT --dry-run
php artisan binance:sync-instruments --select=BTCUSDT --select=ETHUSDT --dry-run

# 3. Sync curated subset (marks is_tradable=true)
php artisan binance:sync-instruments --select=BTCUSDT,ETHUSDT,BNBUSDT

# 4. Handle delisted/suspended symbols — conservative, review-required approach
php artisan binance:sync-instruments --handle-delisted
```

### Lifecycle Handling

| Scenario | Behavior |
|---|---|
| New eligible symbol | Creates `instruments` + `provider_instrument_mappings` with `is_tradable=true`, `sync_status='synced'` |
| Existing symbol, changed filters | Updates instrument trading config (tick_size, quantity_step, etc.) if no financial history |
| Existing instrument with trades/positions | Skips instrument update; only updates mapping metadata (`provider_status`, `last_synced_at`) |
| Symbol absent from exchangeInfo | Marks `provider_instrument_mappings.provider_status='NOT_FOUND'`; adds to `review_required` list. `DELISTED` reserved for manual confirmation only. Does NOT auto-change instrument `status` or `is_tradable`. Manual review required to distinguish delisted vs suspended. |
| Duplicate sync (idempotent) | Returns 'updated' or 'skipped' without creating duplicates |

**Important distinction:** Provider mapping metadata (`provider_status`, `sync_status`, `last_synced_at`) is allowed to change during synchronization. The prohibition is against deleting historical records or changing Tradewise instrument `status`/`is_tradable` solely because a provider symbol is absent from `exchangeInfo`. Internal instrument identity and financial history (`instruments`, `trades`, `positions`, `orders`) are never deleted or modified solely due to provider absence.

### Delisted/Suspended Limitation

Binance `exchangeInfo` only returns currently active symbols. No historical delisting registry, no suspension vs delisting distinction. Current implementation:
- Marks provider status `NOT_FOUND` for absent symbols (non-definitive — absence does not prove permanent delisting)
- Reserves `DELISTED` for manual confirmation only
- Returns `review_required` array with instrument ID, status, financial history flag, and note
- Never deletes records or modifies instruments with financial history
- Manual review required to confirm permanent delisting vs temporary suspension before setting `DELISTED`

### Curated Symbol List

`config/binance_curated_symbols.php` contains a proposed list of 50 liquid, established USDT Spot pairs selected from eligible candidates. It is configuration-only — no database table or schema change. The list is a proposal for review, not authorization to synchronize.

### Test Results

- **64 tests passing** (42 existing auth/example + 22 new Binance sync tests), **360 assertions**
- All tests use `Http::fake()` — no live Binance calls
- Coverage: parsing, eligibility, filters, precision, REST errors/retries, sync lifecycle, delisted handling (NOT_FOUND vs DELISTED semantics, suspended reinstatement, financial history preservation), curated list validation, dry-run no-changes

### Current Database State

- **50 instruments**, **50 provider mappings** — curated synchronization completed 2026-12-24 (48 created, 2 pre-existing updated).
- Phase 1 seed data intact (Binance exchange, SPOT market, Binance market-data provider).
- Financial history tables (`orders`, `trades`, `positions`, `account_transactions`, `balance_reservations`) unchanged — 0 records each.