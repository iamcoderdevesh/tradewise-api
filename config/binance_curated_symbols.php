<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Curated Binance USDT Spot Symbols for Phase 2A Synchronization
    |--------------------------------------------------------------------------
    |
    | This is a PROPOSED curated list of Binance USDT Spot pairs intended for
    | initial instrument synchronization. It is NOT automatically synchronized.
    |
    | To sync these symbols, run:
    |   php artisan binance:sync-instruments --select=BTCUSDT,ETHUSDT,BNBUSDT,... --dry-run
    |
    | Selection criteria (informational only — liquidity not verified from API):
    | - Established, liquid markets suitable for paper trading
    | - No leveraged tokens or unsuitable products
    | - All symbols verified present in current Binance exchangeInfo response
    |
    | Total count: 50 symbols
    */

    'symbols' => [
        // Tier 1 — major assets
        'BTCUSDT',
        'ETHUSDT',
        'BNBUSDT',
        'ADAUSDT',
        'XRPUSDT',
        'SOLUSDT',
        'DOGEUSDT',
        'DOTUSDT',
        'TRXUSDT',
        'LTCUSDT',

        // Tier 2 — established majors
        'BCHUSDT',
        'ETCUSDT',
        'LINKUSDT',
        'VETUSDT',
        'ZECUSDT',
        'DASHUSDT',
        'ATOMUSDT',
        'ALGOUSDT',
        'NEOUSDT',
        'QTUMUSDT',

        // Tier 3 — established mid-caps
        'ONTUSDT',
        'IOTAUSDT',
        'XLMUSDT',
        'TRBUSDT',
        'AAVEUSDT',
        'UNIUSDT',
        'COMPUSDT',
        'CRVUSDT',
        'SUSHIUSDT',
        'FILUSDT',

        // Tier 4 — additional established pairs
        'NEARUSDT',
        'INJUSDT',
        'AXSUSDT',
        'EGLDUSDT',
        'RUNEUSDT',
        'KSMUSDT',
        'CELOUSDT',
        'ROSEUSDT',
        'GRTUSDT',
        '1INCHUSDT',

        // Tier 5 — remaining curated pairs
        'BELUSDT',
        'CTKUSDT',
        'AUDIOUSDT',
        'DIAUSDT',
        'UMAUSDT',
        'MANAUSDT',
        'SANDUSDT',
        'CHRUSDT',
        'THETAUSDT',
        'ENJUSDT',
    ],

    /*
    |--------------------------------------------------------------------------
    | Selection Notes & Limitations
    |--------------------------------------------------------------------------
    |
    | - Symbols were selected from the 541 eligible USDT Spot candidates
    |   returned by Binance's exchangeInfo endpoint at implementation time.
    | - The count (~50) is a recommendation, not a limit. Add or remove
    |   symbols as curation decisions are made.
    | - Liquidity/volume ranking is NOT available from the current
    |   implementation (exchangeInfo does not return 24h volume).
    |   Selection reflects established market presence, not verified volume.
    | - This file is configuration only — no database table or schema change
    |   is required. Edit symbols directly here before running sync.
    | - No symbols are automatically made tradable. Sync requires explicit
    |   --select invocation with --dry-run for review first.
    */

];