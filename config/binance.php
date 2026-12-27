<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Binance Market Data Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for Binance public market data integration.
    | No API credentials required for public endpoints.
    |
    */

    'rest' => [
        'base_url' => env('BINANCE_REST_BASE_URL', 'https://api.binance.com'),
        'base_path' => env('BINANCE_REST_BASE_PATH', '/api/v3'),
        'timeout_seconds' => env('BINANCE_REST_TIMEOUT', 10),
        'connect_timeout_seconds' => env('BINANCE_REST_CONNECT_TIMEOUT', 3),

        /*
        |--------------------------------------------------------------------------
        | Quote REST Endpoint Timeouts (Phase 2C REST fallback)
        |--------------------------------------------------------------------------
        | Distinct from the exchangeInfo timeouts above.
        | 2-second connection timeout, 5-second read timeout.
        */
        'quote_connect_timeout_seconds' => env('BINANCE_REST_QUOTE_CONNECT_TIMEOUT', 2),
        'quote_timeout_seconds' => env('BINANCE_REST_QUOTE_TIMEOUT', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Quote REST Endpoints (Phase 2C REST fallback)
    |--------------------------------------------------------------------------
    */
    'endpoints' => [
        'exchange_info' => '/exchangeInfo',
        'book_ticker' => '/ticker/bookTicker',
        'ticker_price' => '/ticker/price',
    ],

    /*
    |--------------------------------------------------------------------------
    | Circuit Breaker Settings (Phase 2C REST fallback)
    |--------------------------------------------------------------------------
    | 5 failures open the breaker; 60-second cooldown; single probe after cooldown.
    */
    'circuit_breaker' => [
        'failure_threshold' => (int) env('BINANCE_QUOTE_CIRCUIT_FAILURE_THRESHOLD', 5),
        'cooldown_seconds' => (int) env('BINANCE_QUOTE_CIRCUIT_COOLDOWN_SECONDS', 60),
        'lock_ttl_seconds' => (int) env('BINANCE_QUOTE_CIRCUIT_LOCK_TTL_SECONDS', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Supported Quote Currencies
    |--------------------------------------------------------------------------
    | Initially only USDT pairs are considered for Tradewise curation.
    |
    */
    'quote_currencies' => ['USDT'],

    /*
    |--------------------------------------------------------------------------
    | Symbol Status Filter
    |--------------------------------------------------------------------------
    | Only symbols with these statuses are eligible for curation.
    |
    */
    'eligible_symbol_statuses' => ['TRADING'],

    /*
    |--------------------------------------------------------------------------
    | Market Types
    |--------------------------------------------------------------------------
    | Only SPOT market symbols are considered.
    |
    */
    'market_types' => ['SPOT'],
];
