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
    ],

    /*
    |--------------------------------------------------------------------------
    | Exchange Info Endpoint
    |--------------------------------------------------------------------------
    */
    'endpoints' => [
        'exchange_info' => '/exchangeInfo',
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
