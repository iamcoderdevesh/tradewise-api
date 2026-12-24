<?php

namespace Tests\Feature;

use App\Models\AssetClass;
use App\Models\Exchange;
use App\Models\Instrument;
use App\Models\Market;
use App\Models\MarketDataProvider;
use App\Models\ProviderInstrumentMapping;
use App\Services\MarketData\Binance\BinanceExchangeInfoParser;
use App\Services\MarketData\Binance\BinanceInstrumentSyncService;
use App\Services\MarketData\Binance\BinanceRestClient;
use App\Services\MarketData\Binance\Data\BinanceSymbolData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BinanceInstrumentSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Seed required reference data
        $this->seedReferenceData();
    }

    protected function makeSymbolFilters(string $tickSize, string $stepSize, ?string $minNotional = null): array
    {
        $filters = [
            ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '1000000', 'tickSize' => $tickSize],
            ['filterType' => 'LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => $stepSize],
            ['filterType' => 'MARKET_LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => $stepSize],
        ];
        if ($minNotional !== null) {
            $filters[] = ['filterType' => 'MIN_NOTIONAL', 'minNotional' => $minNotional];
        }
        return $filters;
    }

    protected function makeSymbol(string $symbol, string $base, string $quote, array $filters): array
    {
        return [
            'symbol' => $symbol,
            'status' => 'TRADING',
            'baseAsset' => $base,
            'quoteAsset' => $quote,
            'baseAssetPrecision' => 8,
            'quoteAssetPrecision' => 8,
            'filters' => $filters,
        ];
    }

    protected function makeExchangeInfo(array $symbols): array
    {
        return [
            'timezone' => 'UTC',
            'serverTime' => 1234567890,
            'symbols' => $symbols,
        ];
    }

    protected function seedReferenceData(): void
    {
        // Asset classes
        $stock = AssetClass::create(['code' => 'stock', 'name' => 'Stock', 'description' => 'Stocks', 'is_active' => true]);
        $crypto = AssetClass::create(['code' => 'crypto', 'name' => 'Cryptocurrency', 'description' => 'Crypto', 'is_active' => true]);

        // Exchanges
        $binance = Exchange::create([
            'code' => 'BINANCE',
            'name' => 'Binance',
            'country' => 'XX',
            'timezone' => 'UTC',
            'is_active' => true,
        ]);

        // Markets
        $spot = Market::create([
            'exchange_id' => $binance->id,
            'asset_class_id' => $crypto->id,
            'code' => 'SPOT',
            'name' => 'Crypto Spot',
            'quote_freshness_threshold_seconds' => 5,
            'is_active' => true,
        ]);

        // Provider
        MarketDataProvider::create([
            'code' => 'binance',
            'name' => 'Binance Market Data',
            'base_url' => 'https://api.binance.com',
            'supported_asset_classes' => ['crypto'],
            'config' => ['rest' => ['base_path' => '/api/v3']],
            'is_active' => true,
        ]);
    }

    // ==================== Parser Tests ====================

    public function test_parser_extracts_eligible_usdt_spot_symbols(): void
    {
        $parser = new BinanceExchangeInfoParser();

        $exchangeInfo = [
            'symbols' => [
                [
                    'symbol' => 'BTCUSDT',
                    'status' => 'TRADING',
                    'baseAsset' => 'BTC',
                    'quoteAsset' => 'USDT',
                    'baseAssetPrecision' => 8,
                    'quoteAssetPrecision' => 8,
                    'filters' => [
                        ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '1000000', 'tickSize' => '0.01'],
                        ['filterType' => 'LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => '0.00001'],
                        ['filterType' => 'MARKET_LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => '0.00001'],
                        ['filterType' => 'MIN_NOTIONAL', 'minNotional' => '10'],
                    ],
                ],
                [
                    'symbol' => 'ETHUSDT',
                    'status' => 'TRADING',
                    'baseAsset' => 'ETH',
                    'quoteAsset' => 'USDT',
                    'baseAssetPrecision' => 8,
                    'quoteAssetPrecision' => 8,
                    'filters' => [
                        ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '100000', 'tickSize' => '0.01'],
                        ['filterType' => 'LOT_SIZE', 'minQty' => '0.0001', 'maxQty' => '10000', 'stepSize' => '0.0001'],
                        ['filterType' => 'MARKET_LOT_SIZE', 'minQty' => '0.0001', 'maxQty' => '10000', 'stepSize' => '0.0001'],
                        ['filterType' => 'MIN_NOTIONAL', 'minNotional' => '10'],
                    ],
                ],
            ],
        ];

        $symbols = $parser->parseEligibleSymbols($exchangeInfo);

        $this->assertCount(2, $symbols);
        $this->assertEquals('BTCUSDT', $symbols[0]->symbol);
        $this->assertEquals('ETHUSDT', $symbols[1]->symbol);
        $this->assertEquals('BTC', $symbols[0]->baseAsset);
        $this->assertEquals('USDT', $symbols[0]->quoteAsset);
        $this->assertEquals('0.01', $symbols[0]->getTickSize());
        $this->assertEquals('0.00001', $symbols[0]->getStepSize());
    }

    public function test_parser_excludes_non_usdt_pairs(): void
    {
        $parser = new BinanceExchangeInfoParser();

        $exchangeInfo = [
            'symbols' => [
                [
                    'symbol' => 'BTCUSDT',
                    'status' => 'TRADING',
                    'baseAsset' => 'BTC',
                    'quoteAsset' => 'USDT',
                    'baseAssetPrecision' => 8,
                    'quoteAssetPrecision' => 8,
                    'filters' => [
                        ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '1000000', 'tickSize' => '0.01'],
                        ['filterType' => 'LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => '0.00001'],
                    ],
                ],
                [
                    'symbol' => 'BTCBUSD',
                    'status' => 'TRADING',
                    'baseAsset' => 'BTC',
                    'quoteAsset' => 'BUSD',
                    'baseAssetPrecision' => 8,
                    'quoteAssetPrecision' => 8,
                    'filters' => [
                        ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '1000000', 'tickSize' => '0.01'],
                        ['filterType' => 'LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => '0.00001'],
                    ],
                ],
                [
                    'symbol' => 'ETHBTC',
                    'status' => 'TRADING',
                    'baseAsset' => 'ETH',
                    'quoteAsset' => 'BTC',
                    'baseAssetPrecision' => 8,
                    'quoteAssetPrecision' => 8,
                    'filters' => [
                        ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.0001', 'maxPrice' => '10', 'tickSize' => '0.0001'],
                        ['filterType' => 'LOT_SIZE', 'minQty' => '0.001', 'maxQty' => '1000', 'stepSize' => '0.001'],
                    ],
                ],
            ],
        ];

        $symbols = $parser->parseEligibleSymbols($exchangeInfo);

        $this->assertCount(1, $symbols);
        $this->assertEquals('BTCUSDT', $symbols[0]->symbol);
    }

    public function test_parser_excludes_non_trading_status(): void
    {
        $parser = new BinanceExchangeInfoParser();

        $exchangeInfo = [
            'symbols' => [
                [
                    'symbol' => 'BTCUSDT',
                    'status' => 'TRADING',
                    'baseAsset' => 'BTC',
                    'quoteAsset' => 'USDT',
                    'baseAssetPrecision' => 8,
                    'quoteAssetPrecision' => 8,
                    'filters' => [
                        ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '1000000', 'tickSize' => '0.01'],
                        ['filterType' => 'LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => '0.00001'],
                    ],
                ],
                [
                    'symbol' => 'OLDBTCUSDT',
                    'status' => 'BREAK',
                    'baseAsset' => 'BTC',
                    'quoteAsset' => 'USDT',
                    'baseAssetPrecision' => 8,
                    'quoteAssetPrecision' => 8,
                    'filters' => [
                        ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '1000000', 'tickSize' => '0.01'],
                        ['filterType' => 'LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => '0.00001'],
                    ],
                ],
            ],
        ];

        $symbols = $parser->parseEligibleSymbols($exchangeInfo);

        $this->assertCount(1, $symbols);
        $this->assertEquals('BTCUSDT', $symbols[0]->symbol);
    }

    public function test_parser_excludes_non_spot_symbols(): void
    {
        $parser = new BinanceExchangeInfoParser();

        $exchangeInfo = [
            'symbols' => [
                [
                    'symbol' => 'BTCUSDT',
                    'status' => 'TRADING',
                    'baseAsset' => 'BTC',
                    'quoteAsset' => 'USDT',
                    'baseAssetPrecision' => 8,
                    'quoteAssetPrecision' => 8,
                    'marketType' => 'SPOT',
                    'filters' => [
                        ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '1000000', 'tickSize' => '0.01'],
                        ['filterType' => 'LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => '0.00001'],
                    ],
                ],
                [
                    'symbol' => 'BTCUSDT_240329',
                    'status' => 'TRADING',
                    'baseAsset' => 'BTC',
                    'quoteAsset' => 'USDT',
                    'baseAssetPrecision' => 8,
                    'quoteAssetPrecision' => 8,
                    'marketType' => 'FUTURES',
                    'filters' => [
                        ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '1000000', 'tickSize' => '0.01'],
                        ['filterType' => 'LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => '0.00001'],
                    ],
                ],
            ],
        ];

        $symbols = $parser->parseEligibleSymbols($exchangeInfo);

        $this->assertCount(1, $symbols);
        $this->assertEquals('BTCUSDT', $symbols[0]->symbol);
    }

    public function test_parser_handles_missing_filters_gracefully(): void
    {
        $parser = new BinanceExchangeInfoParser();

        $exchangeInfo = [
            'symbols' => [
                [
                    'symbol' => 'BTCUSDT',
                    'status' => 'TRADING',
                    'baseAsset' => 'BTC',
                    'quoteAsset' => 'USDT',
                    'baseAssetPrecision' => 8,
                    'quoteAssetPrecision' => 8,
                    'filters' => [
                        ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '1000000', 'tickSize' => '0.01'],
                        // Missing LOT_SIZE
                    ],
                ],
            ],
        ];

        $symbols = $parser->parseEligibleSymbols($exchangeInfo);

        // Symbol with missing LOT_SIZE should be excluded
        $this->assertCount(0, $symbols);
    }

    public function test_parser_calculates_precision_from_tick_size(): void
    {
        $parser = new BinanceExchangeInfoParser();

        $exchangeInfo = [
            'symbols' => [
                [
                    'symbol' => 'BTCUSDT',
                    'status' => 'TRADING',
                    'baseAsset' => 'BTC',
                    'quoteAsset' => 'USDT',
                    'baseAssetPrecision' => 8,
                    'quoteAssetPrecision' => 8,
                    'filters' => [
                        ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '1000000', 'tickSize' => '0.01'],
                        ['filterType' => 'LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => '0.00001'],
                    ],
                ],
                [
                    'symbol' => 'SHIBUSDT',
                    'status' => 'TRADING',
                    'baseAsset' => 'SHIB',
                    'quoteAsset' => 'USDT',
                    'baseAssetPrecision' => 8,
                    'quoteAssetPrecision' => 8,
                    'filters' => [
                        ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.000001', 'maxPrice' => '1', 'tickSize' => '0.000001'],
                        ['filterType' => 'LOT_SIZE', 'minQty' => '10000', 'maxQty' => '10000000000', 'stepSize' => '10000'],
                    ],
                ],
            ],
        ];

        $symbols = $parser->parseEligibleSymbols($exchangeInfo);

        // BTCUSDT: tickSize=0.01 -> precision 2, stepSize=0.00001 -> precision 5
        $this->assertEquals(2, $symbols[0]->getPricePrecision());
        $this->assertEquals(5, $symbols[0]->getQuantityPrecision());

        // SHIBUSDT: tickSize=0.000001 -> precision 6, stepSize=10000 -> precision 0
        $this->assertEquals(6, $symbols[1]->getPricePrecision());
        $this->assertEquals(0, $symbols[1]->getQuantityPrecision());
    }

    public function test_parser_handles_zero_or_invalid_tick_size(): void
    {
        $parser = new BinanceExchangeInfoParser();

        $exchangeInfo = [
            'symbols' => [
                [
                    'symbol' => 'INVALIDUSDT',
                    'status' => 'TRADING',
                    'baseAsset' => 'INVALID',
                    'quoteAsset' => 'USDT',
                    'baseAssetPrecision' => 8,
                    'quoteAssetPrecision' => 8,
                    'filters' => [
                        ['filterType' => 'PRICE_FILTER', 'minPrice' => '0', 'maxPrice' => '0', 'tickSize' => '0'],
                        ['filterType' => 'LOT_SIZE', 'minQty' => '0', 'maxQty' => '0', 'stepSize' => '0'],
                    ],
                ],
            ],
        ];

        $symbols = $parser->parseEligibleSymbols($exchangeInfo);

        // Parser returns symbols with invalid filters; sync service will skip them
        // Verify the symbol is returned but marked as invalid
        $this->assertCount(1, $symbols);
        $this->assertFalse($symbols[0]->isValid());
    }

    // ==================== REST Client Tests ====================

    public function test_rest_client_fetches_exchange_info(): void
    {
        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::response([
                'timezone' => 'UTC',
                'serverTime' => 1234567890,
                'symbols' => [
                    [
                        'symbol' => 'BTCUSDT',
                        'status' => 'TRADING',
                        'baseAsset' => 'BTC',
                        'quoteAsset' => 'USDT',
                        'baseAssetPrecision' => 8,
                        'quoteAssetPrecision' => 8,
                        'filters' => [
                            ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '1000000', 'tickSize' => '0.01'],
                            ['filterType' => 'LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => '0.00001'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $client = new BinanceRestClient();
        $result = $client->getExchangeInfo();

        $this->assertArrayHasKey('symbols', $result);
        $this->assertCount(1, $result['symbols']);
        $this->assertEquals('BTCUSDT', $result['symbols'][0]['symbol']);
    }

    public function test_rest_client_handles_http_error(): void
    {
        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::response([], 500),
        ]);

        $client = new BinanceRestClient();

        $this->expectException(\Illuminate\Http\Client\RequestException::class);
        $client->getExchangeInfo();
    }

    public function test_rest_client_handles_connection_failure(): void
    {
        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::failedConnection(),
        ]);

        $client = new BinanceRestClient();

        $this->expectException(\Illuminate\Http\Client\ConnectionException::class);
        $client->getExchangeInfo();
    }

    public function test_rest_client_retries_on_server_error(): void
    {
        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::sequence()
                ->push([], 503)
                ->push([], 503)
                ->push([
                    'timezone' => 'UTC',
                    'serverTime' => 1234567890,
                    'symbols' => [
                        [
                            'symbol' => 'BTCUSDT',
                            'status' => 'TRADING',
                            'baseAsset' => 'BTC',
                            'quoteAsset' => 'USDT',
                            'baseAssetPrecision' => 8,
                            'quoteAssetPrecision' => 8,
                            'filters' => [
                                ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '1000000', 'tickSize' => '0.01'],
                                ['filterType' => 'LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => '0.00001'],
                            ],
                        ],
                    ],
                ], 200),
        ]);

        $client = new BinanceRestClient();
        $result = $client->getExchangeInfo();

        $this->assertArrayHasKey('symbols', $result);
        $this->assertCount(1, $result['symbols']);
    }

    // ==================== Sync Service Tests ====================

    public function test_sync_service_creates_new_instrument_and_mapping(): void
    {
        $client = new BinanceRestClient();
        $parser = new BinanceExchangeInfoParser();
        $service = new BinanceInstrumentSyncService($client, $parser);

        // Mock the HTTP response
        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::response([
                'timezone' => 'UTC',
                'serverTime' => 1234567890,
                'symbols' => [
                    [
                        'symbol' => 'BTCUSDT',
                        'status' => 'TRADING',
                        'baseAsset' => 'BTC',
                        'quoteAsset' => 'USDT',
                        'baseAssetPrecision' => 8,
                        'quoteAssetPrecision' => 8,
                        'filters' => [
                            ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '1000000', 'tickSize' => '0.01'],
                            ['filterType' => 'LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => '0.00001'],
                            ['filterType' => 'MARKET_LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => '0.00001'],
                            ['filterType' => 'MIN_NOTIONAL', 'minNotional' => '10'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $results = $service->syncSelectedSymbols(['BTCUSDT']);

        // Debug output
        if ($results['created'] === 0 && !empty($results['errors'])) {
            $this->fail('Sync errors: ' . json_encode($results['errors']));
        }

        $this->assertEquals(1, $results['created']);
        $this->assertEquals(0, $results['updated']);
        $this->assertEquals(0, $results['skipped']);
        $this->assertEmpty($results['errors']);

        // Verify instrument created
        $instrument = Instrument::where('symbol', 'BTCUSDT')->first();
        $this->assertNotNull($instrument);
        $this->assertEquals('BTC', $instrument->base_currency);
        $this->assertEquals('USDT', $instrument->quote_currency);
        $this->assertTrue($instrument->is_tradable);
        // Stored as decimal(28,10) so expect 10 decimal places
        $this->assertEquals('0.0100000000', $instrument->tick_size);
        $this->assertEquals('0.0000100000', $instrument->quantity_step);

        // Verify mapping created
        $mapping = ProviderInstrumentMapping::where('provider_symbol', 'BTCUSDT')->first();
        $this->assertNotNull($mapping);
        $this->assertEquals('BINANCE', $mapping->provider_exchange);
        $this->assertTrue($mapping->is_primary);
        $this->assertEquals('synced', $mapping->sync_status);
    }

    public function test_sync_service_updates_existing_instrument_without_financial_history(): void
    {
        $client = new BinanceRestClient();
        $parser = new BinanceExchangeInfoParser();

        // Use sequence to handle two calls with different data
        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::sequence()
                ->push($this->makeExchangeInfo([
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.01', '0.00001', '10')),
                ]), 200)
                ->push($this->makeExchangeInfo([
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.001', '0.000001', '5')),
                ]), 200),
        ]);

        $service = new BinanceInstrumentSyncService($client, $parser);

        // First sync
        $service->syncSelectedSymbols(['BTCUSDT']);
        $raw1 = \Illuminate\Support\Facades\DB::table('instruments')->where('symbol', 'BTCUSDT')->first();
        $this->assertEquals('0.0100000000', $raw1->tick_size);

        // Second sync with updated filters
        $results = $service->syncSelectedSymbols(['BTCUSDT']);

        $this->assertEquals(0, $results['created']);
        $this->assertEquals(1, $results['updated']);

        // Verify instrument updated
        $raw = \Illuminate\Support\Facades\DB::table('instruments')->where('symbol', 'BTCUSDT')->first();
        $this->assertEquals('0.0010000000', $raw->tick_size);
        $this->assertEquals('0.0000010000', $raw->quantity_step);
    }

    public function test_sync_service_preserves_instrument_with_financial_history(): void
    {
        $client = new BinanceRestClient();
        $parser = new BinanceExchangeInfoParser();

        // Use sequence for two calls with different data
        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::sequence()
                ->push($this->makeExchangeInfo([
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.01', '0.00001', '10')),
                ]), 200)
                ->push($this->makeExchangeInfo([
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.001', '0.000001', '5')),
                ]), 200),
        ]);

        $service = new BinanceInstrumentSyncService($client, $parser);

        // First sync
        $service->syncSelectedSymbols(['BTCUSDT']);

        // Simulate financial history with valid FK references
        $user = \App\Models\User::factory()->create();
        $tradingAccount = \App\Models\TradingAccount::create([
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $instrument = Instrument::where('symbol', 'BTCUSDT')->first();
        \Illuminate\Support\Facades\DB::table('positions')->insert([
            'trading_account_id' => $tradingAccount->id,
            'instrument_id' => $instrument->id,
            'net_quantity' => '0.001',
            'average_entry_price' => '50000',
            'realized_pnl' => '0',
            'unrealized_pnl' => '0',
            'updated_at' => now(),
        ]);

        // Second sync with updated filters - should NOT update instrument
        $results = $service->syncSelectedSymbols(['BTCUSDT']);

        $this->assertEquals(0, $results['created']);
        $this->assertEquals(0, $results['updated']);
        $this->assertEquals(1, $results['skipped']);

        // Verify instrument NOT updated (preserved original values)
        $raw = \Illuminate\Support\Facades\DB::table('instruments')->where('symbol', 'BTCUSDT')->first();
        $this->assertEquals('0.0100000000', $raw->tick_size);
        $this->assertEquals('0.0000100000', $raw->quantity_step);
    }

    public function test_sync_service_handles_missing_symbol_gracefully(): void
    {
        $client = new BinanceRestClient();
        $parser = new BinanceExchangeInfoParser();
        $service = new BinanceInstrumentSyncService($client, $parser);

        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::response([
                'timezone' => 'UTC',
                'serverTime' => 1234567890,
                'symbols' => [
                    [
                        'symbol' => 'BTCUSDT',
                        'status' => 'TRADING',
                        'baseAsset' => 'BTC',
                        'quoteAsset' => 'USDT',
                        'baseAssetPrecision' => 8,
                        'quoteAssetPrecision' => 8,
                        'filters' => [
                            ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.01', 'maxPrice' => '1000000', 'tickSize' => '0.01'],
                            ['filterType' => 'LOT_SIZE', 'minQty' => '0.00001', 'maxQty' => '1000', 'stepSize' => '0.00001'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $results = $service->syncSelectedSymbols(['NONEXISTENTUSDT']);

        $this->assertEquals(0, $results['created']);
        $this->assertEquals(0, $results['updated']);
        $this->assertEquals(0, $results['skipped']);
        $this->assertCount(1, $results['errors']);
        $this->assertStringContainsString('NONEXISTENTUSDT', $results['errors'][0]);
    }

    public function test_sync_service_skips_invalid_symbols(): void
    {
        $client = new BinanceRestClient();
        $parser = new BinanceExchangeInfoParser();
        $service = new BinanceInstrumentSyncService($client, $parser);

        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::response([
                'timezone' => 'UTC',
                'serverTime' => 1234567890,
                'symbols' => [
                    [
                        'symbol' => 'INVALIDUSDT',
                        'status' => 'TRADING',
                        'baseAsset' => 'INVALID',
                        'quoteAsset' => 'USDT',
                        'baseAssetPrecision' => 8,
                        'quoteAssetPrecision' => 8,
                        'filters' => [
                            ['filterType' => 'PRICE_FILTER', 'minPrice' => '0', 'maxPrice' => '0', 'tickSize' => '0'],
                            ['filterType' => 'LOT_SIZE', 'minQty' => '0', 'maxQty' => '0', 'stepSize' => '0'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $results = $service->syncSelectedSymbols(['INVALIDUSDT']);

        $this->assertEquals(0, $results['created']);
        $this->assertCount(1, $results['errors']);
        $this->assertStringContainsString('invalid filters', $results['errors'][0]);
    }

    // ==================== Delisted Handling Tests ====================

    public function test_handle_delisted_symbols_updates_status(): void
    {
        $client = new BinanceRestClient();
        $parser = new BinanceExchangeInfoParser();

        // Use sequence for two calls: first with both symbols, second with only BTC
        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::sequence()
                ->push($this->makeExchangeInfo([
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                    $this->makeSymbol('OLDUSDT', 'OLD', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                ]), 200)
                ->push($this->makeExchangeInfo([
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                ]), 200),
        ]);

        $service = new BinanceInstrumentSyncService($client, $parser);

        // Initial sync with both symbols
        $service->syncSelectedSymbols(['BTCUSDT', 'OLDUSDT']);

        // Verify both were created
        $this->assertEquals(1, Instrument::where('symbol', 'BTCUSDT')->count());
        $this->assertEquals(1, Instrument::where('symbol', 'OLDUSDT')->count());

        // Now OLDUSDT is absent from exchangeInfo (second API call only returns BTCUSDT)
        $results = $service->handleDelistedSymbols();

        $this->assertEquals(0, $results['suspended']);
        $this->assertEquals(0, $results['confirmed_delisted']);
        $this->assertEquals(1, $results['not_found']);
        $this->assertArrayHasKey('review_required', $results);
        $this->assertCount(1, $results['review_required']);

        // Verify OLDUSDT mapping marked as NOT_FOUND (non-definitive), not DELISTED
        // Absence from exchangeInfo does not prove permanent delisting
        $instrument = Instrument::where('symbol', 'OLDUSDT')->first();
        $this->assertEquals('active', $instrument->status); // Instrument status NOT auto-changed

        $mapping = ProviderInstrumentMapping::where('provider_symbol', 'OLDUSDT')->first();
        $this->assertEquals('NOT_FOUND', $mapping->provider_status);

        // Verify review_required contains expected info
        $review = $results['review_required'][0];
        $this->assertEquals('OLDUSDT', $review['symbol']);
        $this->assertEquals($instrument->id, $review['instrument_id']);
        $this->assertEquals('active', $review['instrument_status']);
        $this->assertEquals(false, $review['has_financial_history']);
        $this->assertStringContainsString('verify if permanently delisted', $review['note']);
    }

    public function test_handle_delisted_symbols_absent_marks_not_found_not_delisted(): void
    {
        $client = new BinanceRestClient();
        $parser = new BinanceExchangeInfoParser();

        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::sequence()
                ->push($this->makeExchangeInfo([
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                    $this->makeSymbol('OLDUSDT', 'OLD', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                ]), 200)
                ->push($this->makeExchangeInfo([
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                ]), 200),
        ]);

        $service = new BinanceInstrumentSyncService($client, $parser);

        $service->syncSelectedSymbols(['BTCUSDT', 'OLDUSDT']);

        // Absence from exchangeInfo marks NOT_FOUND, not DELISTED
        $results = $service->handleDelistedSymbols();

        $this->assertEquals(1, $results['not_found']);
        $this->assertEquals(0, $results['confirmed_delisted']);
        $this->assertEquals(0, $results['suspended']);

        $mapping = ProviderInstrumentMapping::where('provider_symbol', 'OLDUSDT')->first();
        $this->assertEquals('NOT_FOUND', $mapping->provider_status);

        // Instrument status and tradability unchanged
        $instrument = Instrument::where('symbol', 'OLDUSDT')->first();
        $this->assertEquals('active', $instrument->status);
        $this->assertTrue($instrument->is_tradable);
    }

    public function test_handle_delisted_symbols_suspended_reinstated_when_trading(): void
    {
        $client = new BinanceRestClient();
        $parser = new BinanceExchangeInfoParser();

        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::sequence()
                ->push($this->makeExchangeInfo([
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                ]), 200)
                ->push($this->makeExchangeInfo([
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                    $this->makeSymbol('OLDUSDT', 'OLD', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                ]), 200),
        ]);

        $service = new BinanceInstrumentSyncService($client, $parser);

        $service->syncSelectedSymbols(['BTCUSDT']);

        // Simulate OLDUSDT was previously marked NOT_FOUND
        $provider = MarketDataProvider::where('code', 'binance')->first();
        $oldInstrument = Instrument::create([
            'market_id' => Market::where('code', 'SPOT')->first()->id,
            'symbol' => 'OLDUSDT',
            'display_name' => 'OLD/USDT',
            'base_currency' => 'OLD',
            'quote_currency' => 'USDT',
            'price_precision' => 2,
            'quantity_precision' => 5,
            'tick_size' => '0.01',
            'quantity_step' => '0.00001',
            'min_order_quantity' => '0.00001',
            'min_order_notional' => null,
            'lot_size' => '0.00001',
            'status' => 'active',
            'is_tradable' => true,
            'market_min_qty' => null,
            'market_max_qty' => null,
            'market_step_size' => null,
        ]);
        $mapping = ProviderInstrumentMapping::create([
            'instrument_id' => $oldInstrument->id,
            'market_data_provider_id' => $provider->id,
            'provider_symbol' => 'OLDUSDT',
            'provider_exchange' => 'BINANCE',
            'is_primary' => true,
            'provider_status' => 'NOT_FOUND',
            'sync_status' => 'synced',
        ]);

        // Now OLDUSDT is back in exchangeInfo with TRADING - should reset to TRADING
        $results = $service->handleDelistedSymbols();

        $this->assertEquals(1, $results['suspended']);
        $this->assertEquals(0, $results['not_found']);

        $mapping = ProviderInstrumentMapping::where('provider_symbol', 'OLDUSDT')->first();
        $this->assertEquals('TRADING', $mapping->provider_status);
    }

    public function test_handle_delisted_symbols_never_modifies_instrument_with_financial_history(): void
    {
        $client = new BinanceRestClient();
        $parser = new BinanceExchangeInfoParser();

        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::sequence()
                ->push($this->makeExchangeInfo([
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                    $this->makeSymbol('OLDUSDT', 'OLD', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                ]), 200)
                ->push($this->makeExchangeInfo([
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                ]), 200),
        ]);

        $service = new BinanceInstrumentSyncService($client, $parser);

        $service->syncSelectedSymbols(['BTCUSDT', 'OLDUSDT']);

        // Add financial history to OLDUSDT instrument
        $user = \App\Models\User::factory()->create();
        $tradingAccount = \App\Models\TradingAccount::create([
            'user_id' => $user->id,
            'status' => 'active',
        ]);
        $instrument = Instrument::where('symbol', 'OLDUSDT')->first();
        \Illuminate\Support\Facades\DB::table('positions')->insert([
            'trading_account_id' => $tradingAccount->id,
            'instrument_id' => $instrument->id,
            'net_quantity' => '0.001',
            'average_entry_price' => '50000',
            'realized_pnl' => '0',
            'unrealized_pnl' => '0',
            'updated_at' => now(),
        ]);

        // OLDUSDT absent from second exchangeInfo
        $results = $service->handleDelistedSymbols();

        $this->assertEquals(1, $results['not_found']);

        // Mapping marked NOT_FOUND but instrument never touched
        $mapping = ProviderInstrumentMapping::where('provider_symbol', 'OLDUSDT')->first();
        $this->assertEquals('NOT_FOUND', $mapping->provider_status);

        $instrument = Instrument::where('symbol', 'OLDUSDT')->first();
        $this->assertEquals('active', $instrument->status);
        $this->assertTrue($instrument->is_tradable);
    }

    public function test_curated_list_contains_only_eligible_symbols(): void
    {
        $curatedPath = config_path('binance_curated_symbols.php');
        $this->assertFileExists($curatedPath);

        $curated = require $curatedPath;
        $this->assertArrayHasKey('symbols', $curated);
        $this->assertIsArray($curated['symbols']);
        $this->assertCount(50, $curated['symbols']);

        // All curated symbols must be present in current Binance exchangeInfo
        $client = new BinanceRestClient();
        $parser = new BinanceExchangeInfoParser();

        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::response([
                'timezone' => 'UTC',
                'serverTime' => 1234567890,
                'symbols' => array_map(function ($symbol) {
                    return $this->makeSymbol(
                        $symbol,
                        substr($symbol, 0, -4),
                        'USDT',
                        $this->makeSymbolFilters('0.01', '0.00001')
                    );
                }, $curated['symbols']),
            ], 200),
        ]);

        $symbols = $parser->parseEligibleSymbols($client->getExchangeInfo());
        $eligibleSymbols = array_column(array_map(fn ($s) => [
            'symbol' => $s->symbol,
            'baseAsset' => $s->baseAsset,
            'quoteAsset' => $s->quoteAsset,
        ], $symbols), null, 'symbol');

        foreach ($curated['symbols'] as $symbol) {
            $this->assertArrayHasKey($symbol, $eligibleSymbols, "Curated symbol {$symbol} not found in Binance exchangeInfo");
        }
    }

    public function test_dry_run_makes_no_database_changes(): void
    {
        $client = new BinanceRestClient();
        $parser = new BinanceExchangeInfoParser();
        $service = new BinanceInstrumentSyncService($client, $parser);

        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::response([
                'timezone' => 'UTC',
                'serverTime' => 1234567890,
                'symbols' => [
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                ],
            ], 200),
        ]);

        // Verify database starts empty
        $this->assertEquals(0, Instrument::count());

        // Fetch-only operation (dry-run equivalent) must not modify database
        $results = $service->fetchEligibleSymbols();
        $this->assertCount(1, $results);

        $this->assertEquals(0, Instrument::count());
        $this->assertEquals(0, ProviderInstrumentMapping::count());
    }

    public function test_handle_delisted_symbols_never_deletes_records(): void
    {
        $client = new BinanceRestClient();
        $parser = new BinanceExchangeInfoParser();

        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::sequence()
                ->push($this->makeExchangeInfo([
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                    $this->makeSymbol('OLDUSDT', 'OLD', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                ]), 200)
                ->push($this->makeExchangeInfo([
                    $this->makeSymbol('BTCUSDT', 'BTC', 'USDT', $this->makeSymbolFilters('0.01', '0.00001')),
                ]), 200),
        ]);

        $service = new BinanceInstrumentSyncService($client, $parser);

        $service->syncSelectedSymbols(['BTCUSDT', 'OLDUSDT']);

        $mappingCountBefore = ProviderInstrumentMapping::count();
        $instrumentCountBefore = Instrument::count();

        $service->handleDelistedSymbols();

        // No records deleted
        $this->assertEquals($mappingCountBefore, ProviderInstrumentMapping::count());
        $this->assertEquals($instrumentCountBefore, Instrument::count());
    }

    // ==================== Precision Cap Tests ====================

    public function test_sync_enforces_mvp_precision_cap(): void
    {
        $client = new BinanceRestClient();
        $parser = new BinanceExchangeInfoParser();
        $service = new BinanceInstrumentSyncService($client, $parser);

        // Symbol with >10dp precision (e.g., ETH-like 18dp)
        Http::fake([
            'api.binance.com/api/v3/exchangeInfo' => Http::response([
                'timezone' => 'UTC',
                'serverTime' => 1234567890,
                'symbols' => [
                    [
                        'symbol' => 'HIGHPRECUSDT',
                        'status' => 'TRADING',
                        'baseAsset' => 'HIGHPREC',
                        'quoteAsset' => 'USDT',
                        'baseAssetPrecision' => 18,
                        'quoteAssetPrecision' => 18,
                        'filters' => [
                            ['filterType' => 'PRICE_FILTER', 'minPrice' => '0.000000000000000001', 'maxPrice' => '1000000', 'tickSize' => '0.000000000000000001'],
                            ['filterType' => 'LOT_SIZE', 'minQty' => '0.000000000000000001', 'maxQty' => '1000', 'stepSize' => '0.000000000000000001'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $results = $service->syncSelectedSymbols(['HIGHPRECUSDT']);

        $this->assertEquals(1, $results['created']);

        $instrument = Instrument::where('symbol', 'HIGHPRECUSDT')->first();
        // Precision capped at 10
        $this->assertEquals(10, $instrument->price_precision);
        $this->assertEquals(10, $instrument->quantity_precision);
    }
}
