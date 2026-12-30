<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Binance Spot WebSocket Market Data Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for ingesting Binance Spot public WebSocket market-data
    | streams (combined-stream endpoint) and persisting latest quotes to the
    | market_quotes table. No API credentials are required for public streams.
    |
    */

    'enabled' => env('BINANCE_WS_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Combined-Stream Endpoint
    |--------------------------------------------------------------------------
    |
    | Binance Spot combined-stream WebSocket URL. All stream names are declared
    | in the query string, separated by "/". Stream names are lowercase.
    | Example: wss://stream.binance.com:9443/stream?streams=btcusdt@bookTicker/btcusdt@aggTrade/...
    |
    | Binance documented maximum: 1,024 streams per connection.
    |
    */

    'endpoint' => env('BINANCE_WS_ENDPOINT', 'wss://stream.binance.com:9443/stream'),

    /*
    |--------------------------------------------------------------------------
    | Streams
    |--------------------------------------------------------------------------
    |
    | Per-symbol streams to subscribe to. Each instrument contributes two
    | streams: <symbol>@bookTicker and <symbol>@aggTrade.
    |
    */

    'streams' => [
        'bookTicker' => '@bookTicker',
        'aggTrade' => '@aggTrade',
    ],

    /*
    |--------------------------------------------------------------------------
    | Stream Separator
    |--------------------------------------------------------------------------
    |
    | Combined-stream URLs separate stream names with "/" (not commas).
    |
    */

    'stream_separator' => '/',

    /*
    |--------------------------------------------------------------------------
    | Provider
    |--------------------------------------------------------------------------
    */

    'provider_code' => env('BINANCE_WS_PROVIDER_CODE', 'binance'),

    /*
    |--------------------------------------------------------------------------
    | Connection Lifecycle
    |--------------------------------------------------------------------------
    |
    | Proactively reconnect before the 24-hour Binance connection limit.
    | Binance sends server Ping frames every 20 seconds; AMPHP responds
    | automatically. Client-side pings are not required unless verification
    | shows they are needed.
    |
    */

    'connection' => [
        'max_lifetime_seconds' => env('BINANCE_WS_MAX_LIFETIME_SECONDS', 20 * 60 * 60),
        'ping_interval_seconds' => null,
        'connect_timeout_seconds' => env('BINANCE_WS_CONNECT_TIMEOUT', 10),
        'tls_handshake_timeout_seconds' => env('BINANCE_WS_TLS_HANDSHAKE_TIMEOUT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reconnection Backoff
    |--------------------------------------------------------------------------
    |
    | Exponential backoff with jitter for reconnection attempts.
    |
    */

    'reconnect' => [
        'initial_delay_seconds' => (float) env('BINANCE_WS_RECONNECT_INITIAL_DELAY', 1.0),
        'max_delay_seconds' => (float) env('BINANCE_WS_RECONNECT_MAX_DELAY', 30.0),
        'max_consecutive_attempts' => (int) env('BINANCE_WS_RECONNECT_MAX_ATTEMPTS', 10),
        'jitter_factor' => (float) env('BINANCE_WS_RECONNECT_JITTER', 0.1),
    ],

    /*
    |--------------------------------------------------------------------------
    | Buffer
    |--------------------------------------------------------------------------
    |
    | Bounded coalescing buffer keyed by (instrument_id, quote_group).
    | Capacity defaults to 100 (50 instruments x 2 quote groups).
    |
    */

    'buffer' => [
        'capacity' => (int) env('BINANCE_WS_BUFFER_CAPACITY', 100),
        'high_water_mark' => (int) env('BINANCE_WS_BUFFER_HIGH_WATER_MARK', 80),
        'resume_threshold' => (int) env('BINANCE_WS_BUFFER_RESUME_THRESHOLD', 48),
    ],

    /*
    |--------------------------------------------------------------------------
    | Retry
    |--------------------------------------------------------------------------
    |
    | Delay between buffer drain/retry attempts during backpressure.
    |
    */

    'retry' => [
        'delay_seconds' => (float) env('BINANCE_WS_RETRY_DELAY_SECONDS', 1.0),
    ],

    /*
    |--------------------------------------------------------------------------
    | Shutdown
    |--------------------------------------------------------------------------
    |
    | Configurable shutdown grace period for flushing buffered quotes.
    |
    */

    'shutdown' => [
        'grace_seconds' => (int) env('BINANCE_WS_SHUTDOWN_GRACE_SECONDS', 30),
    ],
];
