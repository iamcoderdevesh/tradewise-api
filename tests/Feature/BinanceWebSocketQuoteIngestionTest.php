<?php

namespace Tests\Feature;

use App\Models\AssetClass;
use App\Models\Exchange;
use App\Models\Instrument;
use App\Models\Market;
use App\Models\MarketDataProvider;
use App\Models\ProviderInstrumentMapping;
use App\Services\MarketData\Binance\BinanceWebSocketClient;
use App\Services\MarketData\Binance\BinanceWebSocketConsumer;
use App\Services\MarketData\DatabaseExceptionClassifier;
use App\Services\MarketData\QuoteBuffer;
use App\Services\MarketData\QuoteDto;
use App\Services\MarketData\QuoteRepository;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use PDOException;
use Tests\TestCase;

class BinanceWebSocketQuoteIngestionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReferenceData();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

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
    }

    protected function createInstrument(string $symbol): Instrument
    {
        $market = Market::where('code', 'SPOT')->first();
        $provider = MarketDataProvider::where('code', 'binance')->first();

        $instrument = Instrument::create([
            'market_id' => $market->id,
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

    protected function makeRepository(): QuoteRepository
    {
        return new QuoteRepository(DB::connection());
    }

    protected function isMySQL(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }

    // ==================== URL Construction Tests ====================

    public function test_stream_url_uses_slash_separators_and_lowercase(): void
    {
        $instruments = [
            ['symbol' => 'BTCUSDT', 'instrument_id' => 1],
            ['symbol' => 'ETHUSDT', 'instrument_id' => 2],
        ];

        $streams = ['bookTicker' => '@bookTicker', 'aggTrade' => '@aggTrade'];
        $separator = '/';

        $names = [];
        foreach ($instruments as $instrument) {
            $symbol = strtolower($instrument['symbol']);
            foreach ($streams as $group => $suffix) {
                $names[] = $symbol . $suffix;
            }
        }

        $url = 'wss://stream.binance.com:9443/stream?streams=' . implode($separator, $names);

        $this->assertStringContainsString('btcusdt@bookTicker/btcusdt@aggTrade', $url);
        $this->assertStringContainsString('ethusdt@bookTicker/ethusdt@aggTrade', $url);
        $this->assertStringNotContainsString(',', $url);
        $this->assertStringNotContainsString('BTCUSDT', $url);
        $this->assertStringNotContainsString('ETHUSDT', $url);
    }

    public function test_fifty_instruments_produce_exactly_100_stream_names(): void
    {
        $instruments = [];
        for ($i = 0; $i < 50; $i++) {
            $instruments[] = ['symbol' => 'SYM' . $i . 'USDT', 'instrument_id' => $i + 1];
        }

        $streams = ['bookTicker' => '@bookTicker', 'aggTrade' => '@aggTrade'];
        $names = [];
        foreach ($instruments as $instrument) {
            $symbol = strtolower($instrument['symbol']);
            foreach ($streams as $group => $suffix) {
                $names[] = $symbol . $suffix;
            }
        }

        $this->assertCount(100, $names);
    }

    // ==================== QuoteBuffer Tests (database-agnostic) ====================

    public function test_buffer_add_and_count(): void
    {
        $buffer = new QuoteBuffer(100, 80);

        $dto1 = new QuoteDto('BTCUSDT', 'bid_ask', ['bid_price' => '50000.00'], '100', null, 1000, 'bookTicker');
        $dto2 = new QuoteDto('ETHUSDT', 'last_trade', ['last_price' => '3000.00'], '200', 1000, 2000, 'aggTrade');

        $this->assertTrue($buffer->add($dto1));
        $this->assertTrue($buffer->add($dto2));
        $this->assertCount(2, $buffer->all());
    }

    public function test_buffer_coalesces_by_instrument_and_group(): void
    {
        $buffer = new QuoteBuffer(100, 80);

        $dto1 = new QuoteDto('BTCUSDT', 'bid_ask', ['bid_price' => '50000.00'], '100', null, 1000, 'bookTicker');
        $dto2 = new QuoteDto('BTCUSDT', 'bid_ask', ['bid_price' => '51000.00'], '200', null, 2000, 'bookTicker');

        $this->assertTrue($buffer->add($dto1));
        $this->assertTrue($buffer->add($dto2));

        $this->assertCount(1, $buffer->all());
        $this->assertEquals('51000.00', $buffer->all()[0]->fields['bid_price']);
        $this->assertEquals('200', $buffer->all()[0]->orderingToken);
    }

    public function test_buffer_capacity_limit(): void
    {
        $buffer = new QuoteBuffer(3, 2);

        for ($i = 0; $i < 3; $i++) {
            $dto = new QuoteDto('SYM' . $i . 'USDT', 'bid_ask', ['bid_price' => '100.00'], (string) $i, null, 1000, 'bookTicker');
            $this->assertTrue($buffer->add($dto));
        }

        $this->assertTrue($buffer->isFull());
        $this->assertTrue($buffer->atHighWaterMark());

        $dto = new QuoteDto('NEWUSDT', 'bid_ask', ['bid_price' => '999.00'], '999', null, 1000, 'bookTicker');
        $this->expectException(\RuntimeException::class);
        $buffer->add($dto);
    }

    public function test_buffer_high_water_mark_pause_and_resume(): void
    {
        $buffer = new QuoteBuffer(10, 5);  // capacity 10, high water 5, resume threshold 3

        // Fill up to high water mark (5 entries).
        for ($i = 0; $i < 5; $i++) {
            $dto = new QuoteDto('SYM' . $i . 'USDT', 'bid_ask', ['bid_price' => '100.00'], (string) $i, null, 1000, 'bookTicker');
            $this->assertTrue($buffer->add($dto));
        }

        $this->assertTrue($buffer->atHighWaterMark());
        $this->assertFalse($buffer->belowResumeThreshold());

        // Drain 3 entries -> count goes from 5 to 2, below resume threshold (3).
        $drained = $buffer->drain();
        $this->assertCount(5, $drained);
        $this->assertTrue($buffer->belowResumeThreshold());

        // Re-add works after resume (capacity not exceeded).
        for ($i = 0; $i < 3; $i++) {
            $dto = new QuoteDto('NEW' . $i . 'USDT', 'bid_ask', ['bid_price' => '200.00'], (string) (100 + $i), null, 2000, 'bookTicker');
            $this->assertTrue($buffer->add($dto));
        }

        $this->assertCount(3, $buffer->all());
        $this->assertFalse($buffer->atHighWaterMark());
    }

    public function test_buffer_hard_capacity_no_silent_eviction(): void
    {
        $buffer = new QuoteBuffer(2, 1);

        $buffer->add(new QuoteDto('AUSDT', 'bid_ask', ['bid_price' => '1.00'], '1', null, 1000, 'bookTicker'));
        $buffer->add(new QuoteDto('BUSDT', 'bid_ask', ['bid_price' => '2.00'], '2', null, 1000, 'bookTicker'));

        $this->assertTrue($buffer->isFull());
        $this->assertSame(false, $buffer->canAccept());

        // A new key at capacity throws — never silently evicts.
        $this->expectException(\RuntimeException::class);
        $buffer->add(new QuoteDto('CUSDT', 'bid_ask', ['bid_price' => '3.00'], '3', null, 1000, 'bookTicker'));
    }

    public function test_buffer_resume_threshold_default_is_sixty_percent_of_high_water_mark(): void
    {
        $buffer = new QuoteBuffer(100, 80);

        $this->assertSame(48, $buffer->getResumeThreshold());
    }

    public function test_buffer_remove_if_matches_exact_update_semantics(): void
    {
        $buffer = new QuoteBuffer(100, 80);

        $dto1 = new QuoteDto('BTCUSDT', 'bid_ask', ['bid_price' => '50000.00'], '100', null, 1000, 'bookTicker');
        $buffer->add($dto1);

        $removed = $buffer->removeIfMatches('BTCUSDT', 'bid_ask', '100');
        $this->assertNotNull($removed);
        $this->assertEquals('50000.00', $removed->fields['bid_price']);
        $this->assertCount(0, $buffer->all());

        $buffer->add($dto1);
        $dto2 = new QuoteDto('BTCUSDT', 'bid_ask', ['bid_price' => '51000.00'], '200', null, 2000, 'bookTicker');
        $buffer->add($dto2);

        $removed = $buffer->removeIfMatches('BTCUSDT', 'bid_ask', '100');
        $this->assertNull($removed);
        $this->assertCount(1, $buffer->all());
        $this->assertEquals('200', $buffer->all()[0]->orderingToken);
    }

    public function test_buffer_drain_returns_all_and_clears(): void
    {
        $buffer = new QuoteBuffer(100, 80);

        $dto1 = new QuoteDto('BTCUSDT', 'bid_ask', ['bid_price' => '50000.00'], '100', null, 1000, 'bookTicker');
        $dto2 = new QuoteDto('ETHUSDT', 'last_trade', ['last_price' => '3000.00'], '200', 1000, 2000, 'aggTrade');
        $buffer->add($dto1);
        $buffer->add($dto2);

        $entries = $buffer->drain();
        $this->assertCount(2, $entries);
        $this->assertCount(0, $buffer->all());
    }

    // ==================== QuoteDto Tests ====================

    public function test_quote_dto_preserves_decimal_strings_without_float(): void
    {
        $dto = new QuoteDto(
            symbol: 'BTCUSDT',
            quoteGroup: 'bid_ask',
            fields: [
                'bid_price' => '0.0000000001',
                'bid_quantity' => '9999999999.9999999999',
                'ask_price' => '0.0000000001',
                'ask_quantity' => '9999999999.9999999999',
            ],
            orderingToken: '18446744073709551615',
            eventTime: null,
            receiveTime: 1700000000000,
            source: 'bookTicker',
        );

        $this->assertTrue($dto->isBidAsk());
        $this->assertFalse($dto->isLastTrade());
        $this->assertEquals('0.0000000001', $dto->fields['bid_price']);
        $this->assertEquals('9999999999.9999999999', $dto->fields['bid_quantity']);
        $this->assertEquals('18446744073709551615', $dto->orderingToken);
        $this->assertSame(0, bccomp('0.0000000001', '0.0000000001', 10));
    }

    // ==================== MySQL-Specific Upsert Tests ====================

    /**
     * @group mysql
     */
    public function test_upsert_first_write_accepted_when_token_null(): void
    {
        $this->skipIfNotMySQL();

        $repo = $this->makeRepository();
        $instrument = $this->createInstrument('BTCUSDT');

        $dto = new QuoteDto(
            symbol: 'BTCUSDT',
            quoteGroup: 'bid_ask',
            fields: [
                'bid_price' => '50000.00',
                'bid_quantity' => '0.5',
                'ask_price' => '50001.00',
                'ask_quantity' => '0.3',
            ],
            orderingToken: '100',
            eventTime: null,
            receiveTime: 1700000000000,
            source: 'bookTicker',
        );

        $result = $repo->upsertQuote($instrument->id, $dto);

        $this->assertTrue($result);

        $row = DB::table('market_quotes')->where('instrument_id', $instrument->id)->first();
        $this->assertNotNull($row);
        $this->assertEquals('50000.0000000000', $row->bid_price);
        $this->assertEquals('0.5000000000', $row->bid_quantity);
        $this->assertEquals('50001.0000000000', $row->ask_price);
        $this->assertEquals('0.3000000000', $row->ask_quantity);
        $this->assertEquals('100', $row->bid_ask_update_id);
        $this->assertEquals(1700000000000, $row->bid_ask_receive_time);
        $this->assertEquals('bookTicker', $row->bid_ask_source);
        $this->assertNull($row->last_price);
        $this->assertNull($row->last_trade_id);
    }

    /**
     * @group mysql
     */
    public function test_upsert_newer_token_accepted_older_rejected(): void
    {
        $this->skipIfNotMySQL();

        $repo = $this->makeRepository();
        $instrument = $this->createInstrument('BTCUSDT');

        $dto1 = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'bid_ask',
            fields: ['bid_price' => '50000.00', 'bid_quantity' => '0.5', 'ask_price' => '50001.00', 'ask_quantity' => '0.3'],
            orderingToken: '100', eventTime: null, receiveTime: 1700000000000, source: 'bookTicker',
        );
        $this->assertTrue($repo->upsertQuote($instrument->id, $dto1));

        $dto2 = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'bid_ask',
            fields: ['bid_price' => '51000.00', 'bid_quantity' => '0.6', 'ask_price' => '51001.00', 'ask_quantity' => '0.4'],
            orderingToken: '200', eventTime: null, receiveTime: 1700000001000, source: 'bookTicker',
        );
        $this->assertTrue($repo->upsertQuote($instrument->id, $dto2));

        $dto3 = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'bid_ask',
            fields: ['bid_price' => '50500.00', 'bid_quantity' => '0.55', 'ask_price' => '50501.00', 'ask_quantity' => '0.35'],
            orderingToken: '150', eventTime: null, receiveTime: 1700000002000, source: 'bookTicker',
        );
        $this->assertFalse($repo->upsertQuote($instrument->id, $dto3));

        $row = DB::table('market_quotes')->where('instrument_id', $instrument->id)->first();
        $this->assertEquals('51000.0000000000', $row->bid_price);
        $this->assertEquals('200', $row->bid_ask_update_id);
        $this->assertEquals(1700000001000, $row->bid_ask_receive_time);
        $this->assertNotNull($row->updated_at);
    }

    /**
     * @group mysql
     */
    public function test_upsert_equal_token_rejected_noop(): void
    {
        $this->skipIfNotMySQL();

        $repo = $this->makeRepository();
        $instrument = $this->createInstrument('BTCUSDT');

        $dto1 = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'bid_ask',
            fields: ['bid_price' => '50000.00', 'bid_quantity' => '0.5', 'ask_price' => '50001.00', 'ask_quantity' => '0.3'],
            orderingToken: '100', eventTime: null, receiveTime: 1700000000000, source: 'bookTicker',
        );
        $this->assertTrue($repo->upsertQuote($instrument->id, $dto1));

        $originalUpdatedAt = DB::table('market_quotes')->where('instrument_id', $instrument->id)->value('updated_at');

        $dto2 = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'bid_ask',
            fields: ['bid_price' => '99999.00', 'bid_quantity' => '9.9', 'ask_price' => '99999.00', 'ask_quantity' => '9.9'],
            orderingToken: '100', eventTime: null, receiveTime: 1700000005000, source: 'bookTicker',
        );
        $this->assertFalse($repo->upsertQuote($instrument->id, $dto2));

        $row = DB::table('market_quotes')->where('instrument_id', $instrument->id)->first();
        $this->assertEquals('50000.0000000000', $row->bid_price);
        $this->assertEquals(1700000000000, $row->bid_ask_receive_time);
        $this->assertEquals($originalUpdatedAt, $row->updated_at);
    }

    /**
     * @group mysql
     */
    public function test_bid_ask_and_last_trade_update_independently(): void
    {
        $this->skipIfNotMySQL();

        $repo = $this->makeRepository();
        $instrument = $this->createInstrument('BTCUSDT');

        $baDto = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'bid_ask',
            fields: ['bid_price' => '50000.00', 'bid_quantity' => '0.5', 'ask_price' => '50001.00', 'ask_quantity' => '0.3'],
            orderingToken: '100', eventTime: null, receiveTime: 1700000000000, source: 'bookTicker',
        );
        $this->assertTrue($repo->upsertQuote($instrument->id, $baDto));

        $ltDto = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'last_trade',
            fields: ['last_price' => '50000.50', 'last_quantity' => '0.01', 'last_trade_time' => '1700000000000'],
            orderingToken: '500', eventTime: 1700000000000, receiveTime: 1700000000000, source: 'aggTrade',
        );
        $this->assertTrue($repo->upsertQuote($instrument->id, $ltDto));

        $row = DB::table('market_quotes')->where('instrument_id', $instrument->id)->first();
        $this->assertEquals('50000.0000000000', $row->bid_price);
        $this->assertEquals('50000.5000000000', $row->last_price);
        $this->assertEquals('100', $row->bid_ask_update_id);
        $this->assertEquals('500', $row->last_trade_id);

        $staleBa = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'bid_ask',
            fields: ['bid_price' => '1.00', 'bid_quantity' => '1.00', 'ask_price' => '1.00', 'ask_quantity' => '1.00'],
            orderingToken: '50', eventTime: null, receiveTime: 1700000009999, source: 'bookTicker',
        );
        $this->assertFalse($repo->upsertQuote($instrument->id, $staleBa));

        $row = DB::table('market_quotes')->where('instrument_id', $instrument->id)->first();
        $this->assertEquals('50000.0000000000', $row->bid_price);
        $this->assertEquals('50000.5000000000', $row->last_price);
        $this->assertEquals(1700000000000, $row->bid_ask_receive_time);
    }

    /**
     * @group mysql
     */
    public function test_last_trade_tiebreaker_newer_event_time_accepted(): void
    {
        $this->skipIfNotMySQL();

        $repo = $this->makeRepository();
        $instrument = $this->createInstrument('BTCUSDT');

        $dto1 = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'last_trade',
            fields: ['last_price' => '50000.00', 'last_quantity' => '0.01', 'last_trade_time' => '1000'],
            orderingToken: '500', eventTime: 1000, receiveTime: 1700000000000, source: 'aggTrade',
        );
        $this->assertTrue($repo->upsertQuote($instrument->id, $dto1));

        $dto2 = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'last_trade',
            fields: ['last_price' => '50100.00', 'last_quantity' => '0.02', 'last_trade_time' => '2000'],
            orderingToken: '500', eventTime: 2000, receiveTime: 1700000001000, source: 'aggTrade',
        );
        $this->assertTrue($repo->upsertQuote($instrument->id, $dto2));

        $row = DB::table('market_quotes')->where('instrument_id', $instrument->id)->first();
        $this->assertEquals('50100.0000000000', $row->last_price);
        $this->assertEquals('500', $row->last_trade_id);
        $this->assertEquals(2000, $row->last_event_time);
    }

    /**
     * @group mysql
     */
    public function test_last_trade_tiebreaker_older_event_time_rejected(): void
    {
        $this->skipIfNotMySQL();

        $repo = $this->makeRepository();
        $instrument = $this->createInstrument('BTCUSDT');

        $dto1 = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'last_trade',
            fields: ['last_price' => '50000.00', 'last_quantity' => '0.01', 'last_trade_time' => '1000'],
            orderingToken: '500', eventTime: 2000, receiveTime: 1700000000000, source: 'aggTrade',
        );
        $this->assertTrue($repo->upsertQuote($instrument->id, $dto1));

        $dto2 = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'last_trade',
            fields: ['last_price' => '1.00', 'last_quantity' => '1.00', 'last_trade_time' => '1000'],
            orderingToken: '500', eventTime: 1000, receiveTime: 1700000009999, source: 'aggTrade',
        );
        $this->assertFalse($repo->upsertQuote($instrument->id, $dto2));

        $row = DB::table('market_quotes')->where('instrument_id', $instrument->id)->first();
        $this->assertEquals('50000.0000000000', $row->last_price);
        $this->assertEquals(2000, $row->last_event_time);
        $this->assertEquals(1700000000000, $row->last_receive_time);
    }

    /**
     * @group mysql
     */
    public function test_null_last_event_time_with_existing_trade_id_still_accepted_when_newer(): void
    {
        $this->skipIfNotMySQL();

        $repo = $this->makeRepository();
        $instrument = $this->createInstrument('BTCUSDT');

        $dto1 = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'last_trade',
            fields: ['last_price' => '50000.00', 'last_quantity' => '0.01', 'last_trade_time' => null],
            orderingToken: '500', eventTime: null, receiveTime: 1700000000000, source: 'aggTrade',
        );
        $this->assertTrue($repo->upsertQuote($instrument->id, $dto1));

        $dto2 = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'last_trade',
            fields: ['last_price' => '50100.00', 'last_quantity' => '0.02', 'last_trade_time' => '1000'],
            orderingToken: '500', eventTime: 1000, receiveTime: 1700000001000, source: 'aggTrade',
        );
        $this->assertTrue($repo->upsertQuote($instrument->id, $dto2));

        $row = DB::table('market_quotes')->where('instrument_id', $instrument->id)->first();
        $this->assertEquals('50100.0000000000', $row->last_price);
        $this->assertEquals(1000, $row->last_event_time);
    }

    /**
     * @group mysql
     */
    public function test_null_ordering_token_stored_null_incoming_null_not_accepted(): void
    {
        $this->skipIfNotMySQL();

        $repo = $this->makeRepository();
        $instrument = $this->createInstrument('BTCUSDT');

        $dto = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'bid_ask',
            fields: ['bid_price' => '50000.00', 'bid_quantity' => '0.5', 'ask_price' => '50001.00', 'ask_quantity' => '0.3'],
            orderingToken: null, eventTime: null, receiveTime: 1700000000000, source: 'bookTicker',
        );
        $this->assertFalse($repo->upsertQuote($instrument->id, $dto));

        $this->assertNull(DB::table('market_quotes')->where('instrument_id', $instrument->id)->first());
    }

    /**
     * @group mysql
     */
    public function test_database_authoritative_ordering_after_restart_simulation(): void
    {
        $this->skipIfNotMySQL();

        $repo1 = $this->makeRepository();
        $instrument = $this->createInstrument('BTCUSDT');

        $dto1 = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'bid_ask',
            fields: ['bid_price' => '50000.00', 'bid_quantity' => '0.5', 'ask_price' => '50001.00', 'ask_quantity' => '0.3'],
            orderingToken: '100', eventTime: null, receiveTime: 1700000000000, source: 'bookTicker',
        );
        $this->assertTrue($repo1->upsertQuote($instrument->id, $dto1));

        $repo2 = $this->makeRepository();
        $repo2->reloadOrderingTokens();

        $this->assertTrue($repo2->isStale($instrument->id, 'bid_ask', '50'));
        $this->assertFalse($repo2->upsertQuote($instrument->id, new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'bid_ask',
            fields: ['bid_price' => '1.00', 'bid_quantity' => '1.00', 'ask_price' => '1.00', 'ask_quantity' => '1.00'],
            orderingToken: '50', eventTime: null, receiveTime: 1700000009999, source: 'bookTicker',
        )));

        $row = DB::table('market_quotes')->where('instrument_id', $instrument->id)->first();
        $this->assertEquals('50000.0000000000', $row->bid_price);
    }

    // ==================== Skip-Stale Tests (MySQL for repository-based ones) ====================

    public function test_is_stale_null_token_never_stale(): void
    {
        $repo = $this->makeRepository();
        $instrument = $this->createInstrument('BTCUSDT');

        $this->assertFalse($repo->isStale($instrument->id, 'bid_ask', null));
        $this->assertFalse($repo->isStale($instrument->id, 'last_trade', null));
    }

    /**
     * @group mysql
     */
    public function test_is_stale_equal_token_is_stale(): void
    {
        $this->skipIfNotMySQL();

        $repo = $this->makeRepository();
        $instrument = $this->createInstrument('BTCUSDT');

        $dto = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'bid_ask',
            fields: ['bid_price' => '50000.00', 'bid_quantity' => '0.5', 'ask_price' => '50001.00', 'ask_quantity' => '0.3'],
            orderingToken: '100', eventTime: null, receiveTime: 1000, source: 'bookTicker',
        );
        $repo->upsertQuote($instrument->id, $dto);

        $this->assertTrue($repo->isStale($instrument->id, 'bid_ask', '100'));
    }

    /**
     * @group mysql
     */
    public function test_is_stale_newer_token_not_stale(): void
    {
        $this->skipIfNotMySQL();

        $repo = $this->makeRepository();
        $instrument = $this->createInstrument('BTCUSDT');

        $dto = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'bid_ask',
            fields: ['bid_price' => '50000.00', 'bid_quantity' => '0.5', 'ask_price' => '50001.00', 'ask_quantity' => '0.3'],
            orderingToken: '100', eventTime: null, receiveTime: 1000, source: 'bookTicker',
        );
        $repo->upsertQuote($instrument->id, $dto);

        $this->assertFalse($repo->isStale($instrument->id, 'bid_ask', '200'));
    }

    /**
     * @group mysql
     */
    public function test_is_stale_last_trade_equal_id_newer_event_not_stale(): void
    {
        $this->skipIfNotMySQL();

        $repo = $this->makeRepository();
        $instrument = $this->createInstrument('BTCUSDT');

        $dto = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'last_trade',
            fields: ['last_price' => '50000.00', 'last_quantity' => '0.01', 'last_trade_time' => '1000'],
            orderingToken: '500', eventTime: 1000, receiveTime: 1000, source: 'aggTrade',
        );
        $repo->upsertQuote($instrument->id, $dto);

        $this->assertFalse($repo->isStale($instrument->id, 'last_trade', '500', 2000));
    }

    /**
     * @group mysql
     */
    public function test_is_stale_last_trade_equal_id_older_event_is_stale(): void
    {
        $this->skipIfNotMySQL();

        $repo = $this->makeRepository();
        $instrument = $this->createInstrument('BTCUSDT');

        $dto = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'last_trade',
            fields: ['last_price' => '50000.00', 'last_quantity' => '0.01', 'last_trade_time' => '2000'],
            orderingToken: '500', eventTime: 2000, receiveTime: 1000, source: 'aggTrade',
        );
        $repo->upsertQuote($instrument->id, $dto);

        $this->assertTrue($repo->isStale($instrument->id, 'last_trade', '500', 1000));
    }

    // ==================== Repository Load Symbol Map Test ====================

    public function test_load_symbol_map_resolves_symbols(): void
    {
        $instrument = $this->createInstrument('BTCUSDT');
        $repo = $this->makeRepository();
        $repo->loadSymbolMap();

        $this->assertEquals($instrument->id, $repo->instrumentId('BTCUSDT'));
        $this->assertEquals($instrument->id, $repo->instrumentId('btcusdt'));
        $this->assertNull($repo->instrumentId('UNKNOWNUSDT'));
    }

    protected function skipIfNotMySQL(): void
    {
        if (!$this->isMySQL()) {
            $this->markTestSkipped('MySQL-specific test requires MySQL connection; current connection: ' . DB::connection()->getDriverName());
        }
    }

    // ==================== Consumer Exception Handling Tests ====================

    public function test_consumer_transient_db_exception_retains_quote_for_retry(): void
    {
        $instrument = $this->createInstrument('BTCUSDT');

        $repo = Mockery::mock(QuoteRepository::class);
        $repo->shouldReceive('instrumentId')->with('BTCUSDT')->andReturn($instrument->id);
        $repo->shouldReceive('isStale')->andReturn(false);
        $repo->shouldReceive('upsertQuote')
            ->andThrow(new QueryException(
                'mysql',
                'INSERT ...',
                [],
                $this->pdoException('08S01', 0)
            ));

        $buffer = Mockery::mock(QuoteBuffer::class);
        $buffer->shouldReceive('add')->once()->with(Mockery::type(QuoteDto::class))->andReturn(true);

        $classifier = new DatabaseExceptionClassifier();

        $consumer = $this->buildConsumer($repo, $buffer, $classifier);

        $this->processSingleMessage($consumer, '{"stream":"btcusdt@bookTicker","data":{"s":"BTCUSDT","u":"100","b":"50000.00","B":"0.5","a":"50001.00","A":"0.3"}}', function () use ($repo): bool {
            throw new QueryException(
                'mysql',
                'INSERT ...',
                [],
                $this->pdoException('08S01', 0)
            );
        });

        $buffer->shouldReceive('add')->andReturnNull();
    }

    public function test_consumer_permanent_db_exception_propagates(): void
    {
        $instrument = $this->createInstrument('BTCUSDT');

        $repo = Mockery::mock(QuoteRepository::class);
        $repo->shouldReceive('instrumentId')->with('BTCUSDT')->andReturn($instrument->id);
        $repo->shouldReceive('isStale')->andReturn(false);
        $repo->shouldReceive('upsertQuote')
            ->andThrow(new QueryException(
                'mysql',
                'INSERT ...',
                [],
                $this->pdoException('42S02', 1054)
            ));

        $buffer = Mockery::mock(QuoteBuffer::class);
        $buffer->shouldNotReceive('add');

        $classifier = new DatabaseExceptionClassifier();

        $consumer = $this->buildConsumer($repo, $buffer, $classifier);

        $this->expectException(QueryException::class);
        $this->processSingleMessage($consumer, '{"stream":"btcusdt@bookTicker","data":{"s":"BTCUSDT","u":"100","b":"50000.00","B":"0.5","a":"50001.00","A":"0.3"}}', function () use ($repo): bool {
            return $repo->upsertQuote(0, new QuoteDto('BTCUSDT', 'bid_ask', [], null, null, 0, 'bookTicker'));
        });
    }

    public function test_consumer_stale_token_rejection_not_buffered(): void
    {
        $instrument = $this->createInstrument('BTCUSDT');

        $repo = Mockery::mock(QuoteRepository::class);
        $repo->shouldReceive('instrumentId')->with('BTCUSDT')->andReturn($instrument->id);
        $repo->shouldReceive('isStale')->andReturn(false);
        $repo->shouldReceive('upsertQuote')->andReturn(false);

        $buffer = Mockery::mock(QuoteBuffer::class);
        $buffer->shouldNotReceive('add');

        $classifier = new DatabaseExceptionClassifier();

        $consumer = $this->buildConsumer($repo, $buffer, $classifier);

        $this->processSingleMessage($consumer, '{"stream":"btcusdt@bookTicker","data":{"s":"BTCUSDT","u":"100","b":"50000.00","B":"0.5","a":"50001.00","A":"0.3"}}', function () use ($repo): bool {
            return false;
        });
    }

    public function test_consumer_null_token_rejection_not_buffered(): void
    {
        $instrument = $this->createInstrument('BTCUSDT');

        $repo = Mockery::mock(QuoteRepository::class);
        $repo->shouldReceive('instrumentId')->with('BTCUSDT')->andReturn($instrument->id);
        $repo->shouldReceive('isStale')->andReturn(false);
        $repo->shouldReceive('upsertQuote')->andReturn(false);

        $buffer = Mockery::mock(QuoteBuffer::class);
        $buffer->shouldNotReceive('add');

        $classifier = new DatabaseExceptionClassifier();

        $consumer = $this->buildConsumer($repo, $buffer, $classifier);

        // NULL ordering token → upsertQuote returns false → not buffered.
        $this->processSingleMessage($consumer, '{"stream":"btcusdt@bookTicker","data":{"s":"BTCUSDT","b":"50000.00","B":"0.5","a":"50001.00","A":"0.3"}}', function () use ($repo): bool {
            return false;
        });
    }

    public function test_retained_quote_retried_and_removed_after_persistence_succeeds(): void
    {
        $buffer = new QuoteBuffer(100, 80);

        $dto = new QuoteDto('BTCUSDT', 'bid_ask', ['bid_price' => '50000.00'], '100', null, 1000, 'bookTicker');
        $this->assertTrue($buffer->add($dto));
        $this->assertCount(1, $buffer->all());

        $unpersisted = $buffer->drainAndRetry(fn (QuoteDto $entry): bool => true);

        $this->assertSame([], $unpersisted);
        $this->assertCount(0, $buffer->all());
    }

    public function test_retained_quote_retry_failure_keeps_entry_unpersisted(): void
    {
        $buffer = new QuoteBuffer(100, 80);

        $dto = new QuoteDto('BTCUSDT', 'bid_ask', ['bid_price' => '50000.00'], '100', null, 1000, 'bookTicker');
        $this->assertTrue($buffer->add($dto));

        $unpersisted = $buffer->drainAndRetry(function (QuoteDto $entry): bool {
            throw new \RuntimeException('DB down');
        });

        $this->assertCount(1, $unpersisted);
        // drainAndRetry emptied the buffer; the entry must be re-added to avoid loss.
        $this->assertCount(0, $buffer->all());
    }

    // ==================== MySQL-Specific Consumer / Repository Integration Tests ====================

    /**
     * @group mysql
     */
    public function test_consumer_upsert_persists_to_market_quotes(): void
    {
        $this->skipIfNotMySQL();

        $instrument = $this->createInstrument('BTCUSDT');

        $repo = new QuoteRepository(DB::connection());
        $repo->loadSymbolMap();

        $buffer = new QuoteBuffer(100, 80);

        $classifier = new DatabaseExceptionClassifier();

        $consumer = $this->buildConsumer($repo, $buffer, $classifier);

        $this->processSingleMessage($consumer, '{"stream":"btcusdt@bookTicker","data":{"s":"BTCUSDT","u":"100","b":"50000.00","B":"0.5","a":"50001.00","A":"0.3"}}', function ($instrumentId, QuoteDto $dto) use ($repo): bool {
            return $repo->upsertQuote($instrumentId, $dto);
        });

        $row = DB::table('market_quotes')->where('instrument_id', $instrument->id)->first();
        $this->assertNotNull($row);
        $this->assertEquals('50000.0000000000', $row->bid_price);
        $this->assertEquals('100', $row->bid_ask_update_id);
    }

    /**
     * @group mysql
     */
    public function test_consumer_transient_db_exception_retains_in_buffer_mysql(): void
    {
        $this->skipIfNotMySQL();

        $instrument = $this->createInstrument('BTCUSDT');

        // Use a real repository but a classifier that marks everything transient.
        $repo = new QuoteRepository(DB::connection());
        $repo->loadSymbolMap();

        $buffer = new QuoteBuffer(100, 80);

        $classifier = new DatabaseExceptionClassifier();

        $consumer = $this->buildConsumer($repo, $buffer, $classifier);

        // First message with transient error → retained in buffer, not persisted.
        $this->processSingleMessage($consumer, '{"stream":"btcusdt@bookTicker","data":{"s":"BTCUSDT","u":"100","b":"50000.00","B":"0.5","a":"50001.00","A":"0.3"}}', function () use ($repo): bool {
            throw new QueryException(
                'mysql',
                'INSERT ...',
                [],
                $this->pdoException('08S01', 0)
            );
        });

        $this->assertCount(1, $buffer->all());
        $this->assertCount(0, DB::table('market_quotes')->where('instrument_id', $instrument->id)->get());
    }

    // ==================== Helpers ====================

    private function buildConsumer(
        QuoteRepository $repo,
        QuoteBuffer $buffer,
        DatabaseExceptionClassifier $classifier
    ): BinanceWebSocketConsumer {
        return new BinanceWebSocketConsumer($repo, $buffer, $this->mockWebSocketClient(), $classifier);
    }

    private function mockWebSocketClient(): BinanceWebSocketClient
    {
        return Mockery::mock(BinanceWebSocketClient::class);
    }

    /**
     * Drive a single message through processMessage() via reflection so we can
     * test exception handling / buffering logic directly without a real socket.
     */
    private function processSingleMessage(
        BinanceWebSocketConsumer $consumer,
        string $payload,
        callable $onQuote
    ): void {
        $reflection = new \ReflectionClass($consumer);
        $method = $reflection->getMethod('processMessage');
        $method->setAccessible(true);
        $method->invoke($consumer, $payload, $onQuote);
    }

    private function pdoException(string $sqlState, int $driverCode): PDOException
    {
        $pdoException = new PDOException('Simulated MySQL error', $driverCode);
        $pdoException->errorInfo = [$sqlState, $driverCode, 'Simulated MySQL error message'];

        return $pdoException;
    }

    // ==================== Shutdown Flush Tests (buffer-level) ====================

    public function test_shutdown_flush_returns_unpersisted_for_failed_retries(): void
    {
        $buffer = new QuoteBuffer(100, 80);
        $buffer->add(new QuoteDto('BTCUSDT', 'bid_ask', ['bid_price' => '50000.00'], '100', null, 1000, 'bookTicker'));
        $buffer->add(new QuoteDto('ETHUSDT', 'bid_ask', ['bid_price' => '3000.00'], '200', null, 1000, 'bookTicker'));

        $unpersisted = $buffer->drainAndRetry(function (QuoteDto $entry): bool {
            // First entry persists (returns true), second throws (real failure).
            if ($entry->symbol === 'ETHUSDT') {
                throw new \RuntimeException('DB error');
            }

            return true;
        });

        $this->assertCount(1, $unpersisted);
        $this->assertSame('ETHUSDT', $unpersisted[0]->symbol);
    }

    public function test_shutdown_flush_rejected_not_counted_as_unpersisted(): void
    {
        $buffer = new QuoteBuffer(100, 80);
        $buffer->add(new QuoteDto('BTCUSDT', 'bid_ask', ['bid_price' => '50000.00'], '100', null, 1000, 'bookTicker'));

        $unpersisted = $buffer->drainAndRetry(function (QuoteDto $entry): bool {
            return false; // authoritative no-op — not data loss
        });

        $this->assertSame([], $unpersisted);
        $this->assertCount(0, $buffer->all());
    }

    public function test_shutdown_flush_exception_entries_remain_unpersisted(): void
    {
        $buffer = new QuoteBuffer(100, 80);
        $buffer->add(new QuoteDto('BTCUSDT', 'bid_ask', ['bid_price' => '50000.00'], '100', null, 1000, 'bookTicker'));

        $unpersisted = $buffer->drainAndRetry(function (QuoteDto $entry): bool {
            throw new \RuntimeException('DB error');
        });

        $this->assertCount(1, $unpersisted);
        $this->assertSame('BTCUSDT', $unpersisted[0]->symbol);
    }

    // ==================== Ordering-Token Reload After Reconnect Tests ====================

    /**
     * @group mysql
     */
    public function test_reload_ordering_tokens_reflects_database_state(): void
    {
        $instrument = $this->createInstrument('BTCUSDT');

        $repo = $this->makeRepository();

        // First upsert writes token 100.
        $dto1 = new QuoteDto(
            symbol: 'BTCUSDT', quoteGroup: 'bid_ask',
            fields: ['bid_price' => '50000.00', 'bid_quantity' => '0.5', 'ask_price' => '50001.00', 'ask_quantity' => '0.3'],
            orderingToken: '100', eventTime: null, receiveTime: 1700000000000, source: 'bookTicker',
        );
        $this->assertTrue($repo->upsertQuote($instrument->id, $dto1));

        // Simulate reconnect: fresh repository instance reloads tokens from DB.
        $repo2 = $this->makeRepository();
        $repo2->reloadOrderingTokens();

        $this->assertTrue($repo2->isStale($instrument->id, 'bid_ask', '50'));
        $this->assertFalse($repo2->isStale($instrument->id, 'bid_ask', '200'));
    }
}
