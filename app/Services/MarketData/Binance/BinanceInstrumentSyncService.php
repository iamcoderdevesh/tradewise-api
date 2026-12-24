<?php

namespace App\Services\MarketData\Binance;

use App\Models\Instrument;
use App\Models\Market;
use App\Models\MarketDataProvider;
use App\Models\ProviderInstrumentMapping;
use App\Services\MarketData\Binance\Data\BinanceSymbolData;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BinanceInstrumentSyncService
{
    public function __construct(
        protected BinanceRestClient $restClient,
        protected BinanceExchangeInfoParser $parser
    ) {}

    /**
     * Fetch and return all eligible USDT spot symbols from Binance.
     *
     * @return array<BinanceSymbolData>
     */
    public function fetchEligibleSymbols(): array
    {
        $exchangeInfo = $this->restClient->getExchangeInfo();
        return $this->parser->parseEligibleSymbols($exchangeInfo);
    }

    /**
     * Display eligible symbols in a table format for curation review.
     */
    public function displayEligibleSymbols(array $symbols): void
    {
        $headers = ['Symbol', 'Base', 'Quote', 'Status', 'Tick Size', 'Step Size', 'Min Qty', 'Max Qty', 'Market Step', 'Min Notional', 'Valid'];

        $rows = array_map(fn ($s) => [
            $s->symbol,
            $s->baseAsset,
            $s->quoteAsset,
            $s->status,
            $s->getTickSize(),
            $s->getStepSize(),
            $s->getMinQty(),
            $s->getMaxQty(),
            $s->getMarketStepSize() ?? 'N/A',
            $s->getMinNotional() ?? 'N/A',
            $s->isValid() ? '✓' : '✗',
        ], $symbols);

        $this->outputTable($headers, $rows);
    }

    /**
     * Synchronize selected symbols into Tradewise instruments.
     *
     * @param array<string> $selectedSymbols Array of Binance symbols (e.g., ['BTCUSDT', 'ETHUSDT'])
     * @return array{created: int, updated: int, skipped: int, errors: array<string>}
     */
    public function syncSelectedSymbols(array $selectedSymbols): array
    {
        $eligibleSymbols = $this->fetchEligibleSymbols();
        $eligibleMap = array_combine(
            array_column($eligibleSymbols, 'symbol'),
            $eligibleSymbols
        );

        $results = [
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'errors' => [],
        ];

        // Get the Binance SPOT market and provider
        $market = Market::where('code', 'SPOT')
            ->whereHas('exchange', fn ($q) => $q->where('code', 'BINANCE'))
            ->firstOrFail();

        $provider = MarketDataProvider::where('code', 'binance')->firstOrFail();

        foreach ($selectedSymbols as $symbol) {
            try {
                if (!isset($eligibleMap[$symbol])) {
                    $results['errors'][] = "Symbol {$symbol} not found in eligible Binance symbols";
                    continue;
                }

                $binanceSymbol = $eligibleMap[$symbol];

                if (!$binanceSymbol->isValid()) {
                    $results['errors'][] = "Symbol {$symbol} has invalid filters (zero tick size or step size)";
                    continue;
                }

                $syncResult = $this->syncSingleSymbol($binanceSymbol, $market, $provider);

                if ($syncResult === 'created') {
                    $results['created']++;
                } elseif ($syncResult === 'updated') {
                    $results['updated']++;
                } else {
                    $results['skipped']++;
                }
            } catch (\Throwable $e) {
                Log::error('Failed to sync symbol', [
                    'symbol' => $symbol,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
                $results['errors'][] = "{$symbol}: {$e->getMessage()}";
            }
        }

        return $results;
    }

    /**
     * Sync a single Binance symbol to Tradewise instrument and mapping.
     *
     * @return string 'created' | 'updated' | 'skipped'
     */
    protected function syncSingleSymbol(
        BinanceSymbolData $binanceSymbol,
        Market $market,
        MarketDataProvider $provider
    ): string {
        return DB::transaction(function () use ($binanceSymbol, $market, $provider) {
            // Check if mapping already exists
            $existingMapping = ProviderInstrumentMapping::where('market_data_provider_id', $provider->id)
                ->where('provider_symbol', $binanceSymbol->symbol)
                ->first();

            if ($existingMapping) {
                // Update existing mapping and instrument
                $instrument = $existingMapping->instrument;

                // Don't overwrite if instrument has historical trades/positions
                if ($this->instrumentHasFinancialHistory($instrument)) {
                    // Only update provider mapping metadata, not instrument trading rules
                    $existingMapping->update([
                        'provider_status' => $binanceSymbol->status,
                        'last_synced_at' => Carbon::now(),
                        'sync_status' => 'synced',
                    ]);
                    return 'skipped';
                }

                // Update instrument trading configuration from provider
                $instrument->update($this->buildInstrumentAttributesForUpdate($binanceSymbol));

                $existingMapping->update([
                    'provider_status' => $binanceSymbol->status,
                    'last_synced_at' => Carbon::now(),
                    'sync_status' => 'synced',
                ]);

                return 'updated';
            }

            // Check if instrument already exists by market_id + symbol
            $existingInstrument = Instrument::where('market_id', $market->id)
                ->where('symbol', $binanceSymbol->symbol)
                ->first();

            if ($existingInstrument) {
                // Create new mapping to existing instrument
                ProviderInstrumentMapping::create([
                    'instrument_id' => $existingInstrument->id,
                    'market_data_provider_id' => $provider->id,
                    'provider_symbol' => $binanceSymbol->symbol,
                    'provider_exchange' => 'BINANCE',
                    'is_primary' => true,
                    'provider_status' => $binanceSymbol->status,
                    'last_synced_at' => Carbon::now(),
                    'sync_status' => 'synced',
                ]);

                // Update instrument if no financial history
                if (!$this->instrumentHasFinancialHistory($existingInstrument)) {
                    $existingInstrument->update($this->buildInstrumentAttributes($binanceSymbol, $market));
                }

                return 'created';
            }

            // Create new instrument and mapping
            $instrument = Instrument::create($this->buildInstrumentAttributes($binanceSymbol, $market));

            ProviderInstrumentMapping::create([
                'instrument_id' => $instrument->id,
                'market_data_provider_id' => $provider->id,
                'provider_symbol' => $binanceSymbol->symbol,
                'provider_exchange' => 'BINANCE',
                'is_primary' => true,
                'provider_status' => $binanceSymbol->status,
                'last_synced_at' => Carbon::now(),
                'sync_status' => 'synced',
            ]);

            return 'created';
        });
    }

    /**
     * Build instrument attributes from Binance symbol data (for new instruments).
     */
    protected function buildInstrumentAttributes(BinanceSymbolData $symbol, Market $market): array
    {
        $pricePrecision = $symbol->getPricePrecision();
        $quantityPrecision = $symbol->getQuantityPrecision();

        // Enforce MVP precision cap (≤ 10)
        if ($pricePrecision > 10) {
            $pricePrecision = 10;
        }
        if ($quantityPrecision > 10) {
            $quantityPrecision = 10;
        }

        return [
            'market_id' => $market->id,
            'symbol' => $symbol->symbol,
            'display_name' => $symbol->baseAsset . '/' . $symbol->quoteAsset,
            'base_currency' => $symbol->baseAsset,
            'quote_currency' => $symbol->quoteAsset,
            'price_precision' => $pricePrecision,
            'quantity_precision' => $quantityPrecision,
            'tick_size' => $symbol->getTickSize(),
            'quantity_step' => $symbol->getStepSize(),
            'min_order_quantity' => $symbol->getMinQty(),
            'min_order_notional' => $symbol->getMinNotional(),
            'lot_size' => $symbol->getStepSize(),
            'status' => 'active',
            'is_tradable' => true, // Mark as tradable since explicitly curated
            'market_min_qty' => $symbol->getMarketMinQty(),
            'market_max_qty' => $symbol->getMarketMaxQty(),
            'market_step_size' => $symbol->getMarketStepSize(),
        ];
    }

    /**
     * Build instrument attributes for update (only trading config, not identity fields).
     */
    protected function buildInstrumentAttributesForUpdate(BinanceSymbolData $symbol): array
    {
        $pricePrecision = $symbol->getPricePrecision();
        $quantityPrecision = $symbol->getQuantityPrecision();

        // Enforce MVP precision cap (≤ 10)
        if ($pricePrecision > 10) {
            $pricePrecision = 10;
        }
        if ($quantityPrecision > 10) {
            $quantityPrecision = 10;
        }

        return [
            'price_precision' => $pricePrecision,
            'quantity_precision' => $quantityPrecision,
            'tick_size' => $symbol->getTickSize(),
            'quantity_step' => $symbol->getStepSize(),
            'min_order_quantity' => $symbol->getMinQty(),
            'min_order_notional' => $symbol->getMinNotional(),
            'lot_size' => $symbol->getStepSize(),
            'market_min_qty' => $symbol->getMarketMinQty(),
            'market_max_qty' => $symbol->getMarketMaxQty(),
            'market_step_size' => $symbol->getMarketStepSize(),
        ];
    }

    /**
     * Check if instrument has associated financial history (trades, positions, orders).
     */
    protected function instrumentHasFinancialHistory(Instrument $instrument): bool
    {
        return $instrument->trades()->exists()
            || $instrument->positions()->exists()
            || $instrument->orders()->exists();
    }

    /**
     * Handle delisted/suspended symbols - update provider_status but preserve instrument.
     *
     * IMPORTANT LIMITATION: Binance's exchangeInfo endpoint only returns currently
     * active trading symbols. It does not provide a historical delisting registry.
     * A symbol absent from exchangeInfo could mean:
     * - Permanently delisted
     * - Temporarily suspended (maintenance, regulatory, etc.)
     * - Never existed (edge case)
     *
     * Because absence from exchangeInfo does not prove permanent delisting,
     * absent symbols are marked with provider_status 'NOT_FOUND' (non-definitive).
     * The definitive 'DELISTED' status is reserved for manual confirmation only.
     * This method does NOT change Tradewise instruments.status or is_tradable.
     * Instruments with financial history are NEVER modified.
     * Never deletes instruments or provider mappings.
     */
    public function handleDelistedSymbols(): array
    {
        $provider = MarketDataProvider::where('code', 'binance')->firstOrFail();

        // Get all existing Binance mappings
        $mappings = ProviderInstrumentMapping::where('market_data_provider_id', $provider->id)
            ->with('instrument')
            ->get();

        $currentSymbols = array_column($this->fetchEligibleSymbols(), 'symbol');
        $currentSet = array_flip($currentSymbols);

        $results = [
            'not_found' => 0,
            'suspended' => 0,
            'confirmed_delisted' => 0,
            'review_required' => [],
        ];

        foreach ($mappings as $mapping) {
            if (!isset($currentSet[$mapping->provider_symbol])) {
                // Symbol absent from latest exchangeInfo - non-definitive status
                // Could be permanently delisted, temporarily suspended, or edge case
                // Mark as NOT_FOUND for manual review - do NOT infer permanent delisting
                $mapping->update([
                    'provider_status' => 'NOT_FOUND',
                    'last_synced_at' => Carbon::now(),
                    'sync_status' => 'synced',
                ]);
                $results['not_found']++;

                // Add to review list with instrument info
                $results['review_required'][] = [
                    'symbol' => $mapping->provider_symbol,
                    'instrument_id' => $mapping->instrument->id,
                    'instrument_status' => $mapping->instrument->status,
                    'has_financial_history' => $this->instrumentHasFinancialHistory($mapping->instrument),
                    'note' => 'Absent from Binance exchangeInfo - verify if permanently delisted or temporarily suspended before setting DELISTED',
                ];

                // Do NOT automatically update instrument status - requires manual confirmation
                // Instruments with financial history must never be modified
            } else {
                // Symbol exists in current exchangeInfo
                if ($mapping->provider_status !== 'TRADING') {
                    // Symbol exists but provider status was not TRADING - reset to TRADING
                    $mapping->update([
                        'provider_status' => 'TRADING',
                        'last_synced_at' => Carbon::now(),
                        'sync_status' => 'synced',
                    ]);
                    $results['suspended']++;
                }
            }
        }

        return $results;
    }

    /**
     * Output a simple table to console.
     */
    protected function outputTable(array $headers, array $rows): void
    {
        // Calculate column widths
        $widths = array_map('strlen', $headers);
        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $widths[$i] = max($widths[$i], strlen((string)$cell));
            }
        }

        // Print header
        $line = '|';
        foreach ($headers as $i => $header) {
            $line .= ' ' . str_pad($header, $widths[$i]) . ' |';
        }
        echo $line . "\n";

        // Print separator
        $sep = '|';
        foreach ($widths as $w) {
            $sep .= str_repeat('-', $w + 2) . '|';
        }
        echo $sep . "\n";

        // Print rows
        foreach ($rows as $row) {
            $line = '|';
            foreach ($row as $i => $cell) {
                $line .= ' ' . str_pad((string)$cell, $widths[$i]) . ' |';
            }
            echo $line . "\n";
        }
    }
}