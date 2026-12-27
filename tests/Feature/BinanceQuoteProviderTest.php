<?php

namespace Tests\Feature;

use App\Models\AssetClass;
use App\Models\Exchange;
use App\Models\Instrument;
use App\Models\Market;
use App\Models\MarketDataProvider;
use App\Models\MarketQuote;
use App\Models\ProviderInstrumentMapping;
use App\Services\MarketData\Binance\BinanceQuoteProvider;
use App\Services\MarketData\Binance\BinanceRestQuoteClient;
use App\Services\MarketData\Exceptions\CircuitBreakerOpenException;
use App\Services\MarketData\Exceptions\InvalidQuoteException;
use App\Services\MarketData\Exceptions\QuoteProviderException;
use App\Services\MarketData\Exceptions\QuoteUnavailableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class BinanceQuoteProviderTest extends TestCase
{
    use RefreshDatabase;

    protected int $spotMarketId;

    /**
     * @group mysql
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
        Cache::flush();
    }

    /**
     * @group mysql
     */
    protected function seedReferenceData(): void
    {
        AssetClass::create(['code' => 'stock', 'name' => 'Stock', 'description' => 'Stocks', 'is_active' => true]);
        $crypto = AssetClass::create(['code' => 'crypto', 'name' => 'Cryptocurrency', 'description' => 'Crypto', 'is_active' => true]);

        $binance = Exchange::create([
            'code' => 'BINANCE', 'name' => 'Binance', 'country' => 'XX',
            'timezone' => 'UTC', 'is_active' => true,
        ]);

        $spot = Market::create([
            'exchange_id' => $binance->id,
            'asset_class_id' => $crypto->id,
            'code' => 'SPOT',
            'name' => 'Crypto Spot',
            'quote_freshness_threshold_seconds' => 5,
            'is_active' => true,
        ]);

        MarketDataProvider::create([
            'code' => 'binance',
            'name' => 'Binance Market Data',
            'base_url' => 'https://api.binance.com',
            'supported_asset_classes' => ['crypto'],
            'config' => ['rest' => ['base_path' => '/api/v3']],
            'is_active' => true,
        ]);

        $this->spotMarketId = $spot->id;
    }

    /**
     * @group mysql
     */
    protected function createInstrument(string $symbol): Instrument
    {
        $provider = MarketDataProvider::where('code', 'binance')->first();

        $instrument = Instrument::create([
            'market_id' => $this->spotMarketId,
            'symbol' => $symbol,
            'display_name' => str_replace('USDT', '/USDT', $symbol),
            'base_currency' => substr($symbol, 0, -4),
            'quote_currency' => 'USDT',
            'price_precision' => 2,
            'quantity_precision' => 5,
            'tick_size' => '0.01',
            'quantity_step' => '0.00001',
            'min_order_quantity' => '0.00001',
            'lot_size' => '0.00001',
            'status' => 'active',
            'is_tradable' => true,
        ]);

        ProviderInstrumentMapping::create([
            'instrument_id' => $instrument->id,
            'market_data_provider_id' => $provider->id,
            'provider_symbol' => $symbol,
            'provider_exchange' => 'BINANCE',
            'is_primary' => true,
            'provider_status' => 'TRADING',
            'sync_status' => 'synced',
        ]);

        return $instrument;
    }

    protected function makeProvider(): BinanceQuoteProvider
    {
        $restClient = Mockery::mock(BinanceRestQuoteClient::class);
        return new BinanceQuoteProvider($restClient);
    }

    protected function nowMs(): int
    {
        return (int) (microtime(true) * 1000);
    }

    /**
     * @group mysql
     */
    public function test_cache_hit_returns_websocket_quote_for_bid_ask_buy(): void
    {
        $this->skipIfNotMySQL();

        $instrument = $this->createInstrument('BTCUSDT');

        MarketQuote::create([
            'instrument_id' => $instrument->id,
            'provider_code' => 'binance',
            'bid_price' => '50000.00',
            'bid_quantity' => '0.5',
            'ask_price' => '50001.00',
            'ask_quantity' => '0.3',
            'bid_ask_receive_time' => $this->nowMs(),
        ]);

        $restClient = Mockery::mock(BinanceRestQuoteClient::class);
        $restClient->shouldNotReceive('getBookTicker');
        $restClient->shouldNotReceive('getTickerPrice');

        $provider = new BinanceQuoteProvider($restClient);
        $result = $provider->getQuote($instrument->id, 'BID_ASK', 'buy');

        $this->assertEquals('websocket', $result->source);
        $this->assertEquals('50001.0000000000', $result->executionPrice);
        $this->assertEquals('buy', $result->executionSide);
        $this->assertTrue($result->isFresh);
        $this->assertTrue($result->hasBidAsk());
        $this->assertFalse($result->hasLastPrice());
    }

    /**
     * @group mysql
     */
    public function test_cache_hit_returns_websocket_quote_for_bid_ask_sell(): void
    {
        $this->skipIfNotMySQL();

        $instrument = $this->createInstrument('ETHUSDT');

        MarketQuote::create([
            'instrument_id' => $instrument->id,
            'provider_code' => 'binance',
            'bid_price' => '3000.00',
            'bid_quantity' => '2.0',
            'ask_price' => '3000.50',
            'ask_quantity' => '1.5',
            'bid_ask_receive_time' => $this->nowMs(),
        ]);

        $restClient = Mockery::mock(BinanceRestQuoteClient::class);
        $restClient->shouldNotReceive('getBookTicker');

        $provider = new BinanceQuoteProvider($restClient);
        $result = $provider->getQuote($instrument->id, 'BID_ASK', 'sell');

        $this->assertEquals('websocket', $result->source);
        $this->assertEquals('3000.0000000000', $result->executionPrice);
        $this->assertEquals('sell', $result->executionSide);
        $this->assertTrue($result->isFresh);
    }

    /**
     * @group mysql
     */
    public function test_cache_hit_returns_websocket_quote_for_last_traded_price(): void
    {
        $this->skipIfNotMySQL();

        $instrument = $this->createInstrument('BTCUSDT');

        MarketQuote::create([
            'instrument_id' => $instrument->id,
            'provider_code' => 'binance',
            'last_price' => '50000.50',
            'last_quantity' => '0.01',
            'last_receive_time' => $this->nowMs(),
            'last_event_time' => $this->nowMs(),
        ]);

        $restClient = Mockery::mock(BinanceRestQuoteClient::class);
        $restClient->shouldNotReceive('getTickerPrice');

        $provider = new BinanceQuoteProvider($restClient);
        $result = $provider->getQuote($instrument->id, 'LAST_TRADED_PRICE', 'buy');

        $this->assertEquals('websocket', $result->source);
        $this->assertEquals('50000.5000000000', $result->executionPrice);
        $this->assertTrue($result->isFresh);
        $this->assertTrue($result->hasLastPrice());
        $this->assertFalse($result->hasBidAsk());
    }

    /**
     * @group mysql
     */
    public function test_missing_ask_for_bid_ask_buy_falls_back_to_rest(): void
    {
        $this->skipIfNotMySQL();

        $instrument = $this->createInstrument('BTCUSDT');

        // Bid present but ask missing — incomplete for BUY → REST fallback.
        MarketQuote::create([
            'instrument_id' => $instrument->id,
            'provider_code' => 'binance',
            'bid_price' => '50000.00',
            'bid_quantity' => '0.5',
            'bid_ask_receive_time' => $this->nowMs(),
        ]);

        $restClient = Mockery::mock(BinanceRestQuoteClient::class);
        $restClient->shouldReceive('getBookTicker')->once()->andReturn([
            'bidPrice' => '50002.00',
            'bidQty' => '0.6',
            'askPrice' => '50003.00',
            'askQty' => '0.4',
        ]);
        $restClient->shouldNotReceive('getTickerPrice');

        $provider = new BinanceQuoteProvider($restClient);
        $result = $provider->getQuote($instrument->id, 'BID_ASK', 'buy');

        $this->assertEquals('bookTicker', $result->source);
        $this->assertEquals('50003.00', $result->executionPrice);
        $this->assertTrue($result->isFresh);
    }

    /**
     * @group mysql
     */
    public function test_stale_cache_quote_falls_back_to_rest(): void
    {
        $this->skipIfNotMySQL();

        $instrument = $this->createInstrument('BTCUSDT');

        // Receive time older than 5-second freshness threshold → stale.
        MarketQuote::create([
            'instrument_id' => $instrument->id,
            'provider_code' => 'binance',
            'bid_price' => '50000.00',
            'bid_quantity' => '0.5',
            'ask_price' => '50001.00',
            'ask_quantity' => '0.3',
            'bid_ask_receive_time' => $this->nowMs() - (10 * 1000),
        ]);

        $restClient = Mockery::mock(BinanceRestQuoteClient::class);
        $restClient->shouldReceive('getBookTicker')->once()->andReturn([
            'bidPrice' => '50002.00',
            'bidQty' => '0.6',
            'askPrice' => '50003.00',
            'askQty' => '0.4',
        ]);

        $provider = new BinanceQuoteProvider($restClient);
        $result = $provider->getQuote($instrument->id, 'BID_ASK', 'buy');

        $this->assertEquals('bookTicker', $result->source);
        $this->assertEquals('50003.00', $result->executionPrice);
        $this->assertTrue($result->isFresh);
    }

    /**
     * @group mysql
     */
    public function test_no_market_quote_row_falls_back_to_rest(): void
    {
        $this->skipIfNotMySQL();

        $instrument = $this->createInstrument('BTCUSDT');

        // No market_quotes row at all → cache miss → REST fallback.
        $restClient = Mockery::mock(BinanceRestQuoteClient::class);
        $restClient->shouldReceive('getBookTicker')->once()->andReturn([
            'bidPrice' => '50002.00',
            'bidQty' => '0.6',
            'askPrice' => '50003.00',
            'askQty' => '0.4',
        ]);

        $provider = new BinanceQuoteProvider($restClient);
        $result = $provider->getQuote($instrument->id, 'BID_ASK', 'buy');

        $this->assertEquals('bookTicker', $result->source);
        $this->assertEquals('50003.00', $result->executionPrice);
    }

    /**
     * @group mysql
     */
    public function test_rest_fallback_never_writes_to_market_quotes(): void
    {
        $this->skipIfNotMySQL();

        $instrument = $this->createInstrument('BTCUSDT');

        $this->assertDatabaseCount('market_quotes', 0);

        $restClient = Mockery::mock(BinanceRestQuoteClient::class);
        $restClient->shouldReceive('getBookTicker')->once()->andReturn([
            'bidPrice' => '50002.00',
            'bidQty' => '0.6',
            'askPrice' => '50003.00',
            'askQty' => '0.4',
        ]);

        $provider = new BinanceQuoteProvider($restClient);
        $provider->getQuote($instrument->id, 'BID_ASK', 'buy');

        $this->assertDatabaseCount('market_quotes', 0);
    }

    /**
     * @group mysql
     */
    public function test_invalid_pricing_mode_throws(): void
    {
        $this->skipIfNotMySQL();

        $provider = $this->makeProvider();
        $this->expectException(InvalidQuoteException::class);
        $provider->getQuote(1, 'INVALID_MODE', 'buy');
    }

    /**
     * @group mysql
     */
    public function test_invalid_side_throws(): void
    {
        $this->skipIfNotMySQL();

        $provider = $this->makeProvider();
        $this->expectException(InvalidQuoteException::class);
        $provider->getQuote(1, 'BID_ASK', 'invalid_side');
    }

    /**
     * @group mysql
     */
    public function test_rest_failure_throws_quote_unavailable(): void
    {
        $this->skipIfNotMySQL();

        $instrument = $this->createInstrument('BTCUSDT');

        $restClient = Mockery::mock(BinanceRestQuoteClient::class);
        $restClient->shouldReceive('getBookTicker')->once()->andThrow(
            new QuoteProviderException('Down')
        );

        $provider = new BinanceQuoteProvider($restClient);
        $this->expectException(QuoteUnavailableException::class);
        $provider->getQuote($instrument->id, 'BID_ASK', 'buy');
    }

    /**
     * @group mysql
     */
    public function test_circuit_breaker_open_throws_circuit_breaker_open_exception(): void
    {
        $this->skipIfNotMySQL();

        $instrument = $this->createInstrument('BTCUSDT');

        $restClient = Mockery::mock(BinanceRestQuoteClient::class);
        $restClient->shouldReceive('getBookTicker')->once()->andThrow(
            new CircuitBreakerOpenException('open')
        );

        $provider = new BinanceQuoteProvider($restClient);
        $this->expectException(CircuitBreakerOpenException::class);
        $provider->getQuote($instrument->id, 'BID_ASK', 'buy');
    }

    protected function skipIfNotMySQL(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('MySQL-specific test requires MySQL connection.');
        }
    }
}
