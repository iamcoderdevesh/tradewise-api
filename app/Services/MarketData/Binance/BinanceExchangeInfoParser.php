<?php

namespace App\Services\MarketData\Binance;

use App\Services\MarketData\Binance\Data\BinanceSymbolData;
use App\Services\MarketData\Binance\Data\BinanceFilterData;
use InvalidArgumentException;

class BinanceExchangeInfoParser
{
    /**
     * Parse the exchangeInfo response and extract eligible USDT spot symbols.
     *
     * @param array $exchangeInfo Raw response from Binance exchangeInfo endpoint
     * @return array<BinanceSymbolData> Eligible symbols with parsed filter data
     */
    public function parseEligibleSymbols(array $exchangeInfo): array
    {
        if (!isset($exchangeInfo['symbols']) || !is_array($exchangeInfo['symbols'])) {
            throw new InvalidArgumentException('Invalid exchangeInfo response: missing or invalid symbols array');
        }

        $eligibleSymbols = [];
        $eligibleQuoteCurrencies = config('binance.quote_currencies', ['USDT']);
        $eligibleStatuses = config('binance.eligible_symbol_statuses', ['TRADING']);
        $eligibleMarketTypes = config('binance.market_types', ['SPOT']);

        foreach ($exchangeInfo['symbols'] as $symbolData) {
            try {
                $parsed = $this->parseSymbol($symbolData, $eligibleQuoteCurrencies, $eligibleStatuses, $eligibleMarketTypes);
                if ($parsed !== null) {
                    $eligibleSymbols[] = $parsed;
                }
            } catch (\Throwable $e) {
                // Log and skip invalid symbols, continue processing others
                \Illuminate\Support\Facades\Log::warning('Failed to parse Binance symbol', [
                    'symbol' => $symbolData['symbol'] ?? 'unknown',
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $eligibleSymbols;
    }

    /**
     * Parse a single symbol from exchangeInfo.
     */
    protected function parseSymbol(
        array $symbolData,
        array $eligibleQuoteCurrencies,
        array $eligibleStatuses,
        array $eligibleMarketTypes
    ): ?BinanceSymbolData {
        // Validate required fields
        if (empty($symbolData['symbol']) || empty($symbolData['status']) || empty($symbolData['baseAsset']) || empty($symbolData['quoteAsset'])) {
            return null;
        }

        $symbol = $symbolData['symbol'];
        $status = $symbolData['status'];
        $baseAsset = $symbolData['baseAsset'];
        $quoteAsset = $symbolData['quoteAsset'];

        // Filter by status
        if (!in_array($status, $eligibleStatuses, true)) {
            return null;
        }

        // Filter by quote currency (USDT initially)
        if (!in_array($quoteAsset, $eligibleQuoteCurrencies, true)) {
            return null;
        }

        // Filter by market type (SPOT only)
        $marketType = $symbolData['marketType'] ?? 'SPOT';
        if (!in_array($marketType, $eligibleMarketTypes, true)) {
            return null;
        }

        // Parse filters
        $filters = $this->parseFilters($symbolData['filters'] ?? []);

        // Validate required filters are present
        if (!isset($filters['price'])) {
            return null;
        }
        if (!isset($filters['lot_size'])) {
            return null;
        }

        return new BinanceSymbolData(
            symbol: $symbol,
            status: $status,
            baseAsset: $baseAsset,
            quoteAsset: $quoteAsset,
            baseAssetPrecision: $symbolData['baseAssetPrecision'] ?? 0,
            quoteAssetPrecision: $symbolData['quoteAssetPrecision'] ?? 0,
            priceFilter: $filters['price'],
            lotSizeFilter: $filters['lot_size'],
            marketLotSizeFilter: $filters['market_lot_size'] ?? null,
            minNotionalFilter: $filters['min_notional'] ?? null,
            notionalFilter: $filters['notional'] ?? null,
        );
    }

    /**
     * Parse filter array from exchangeInfo.
     *
     * @return array<string, BinanceFilterData|null>
     */
    protected function parseFilters(array $filters): array
    {
        $result = [
            'price' => null,
            'lot_size' => null,
            'market_lot_size' => null,
            'min_notional' => null,
            'notional' => null,
        ];

        foreach ($filters as $filter) {
            if (!isset($filter['filterType'])) {
                continue;
            }

            switch ($filter['filterType']) {
                case 'PRICE_FILTER':
                    $result['price'] = new BinanceFilterData(
                        minPrice: $this->safeDecimal($filter['minPrice'] ?? '0'),
                        maxPrice: $this->safeDecimal($filter['maxPrice'] ?? '0'),
                        tickSize: $this->safeDecimal($filter['tickSize'] ?? '0'),
                    );
                    break;

                case 'LOT_SIZE':
                    $result['lot_size'] = new BinanceFilterData(
                        minQty: $this->safeDecimal($filter['minQty'] ?? '0'),
                        maxQty: $this->safeDecimal($filter['maxQty'] ?? '0'),
                        stepSize: $this->safeDecimal($filter['stepSize'] ?? '0'),
                    );
                    break;

                case 'MARKET_LOT_SIZE':
                    $result['market_lot_size'] = new BinanceFilterData(
                        minQty: $this->safeDecimal($filter['minQty'] ?? '0'),
                        maxQty: $this->safeDecimal($filter['maxQty'] ?? '0'),
                        stepSize: $this->safeDecimal($filter['stepSize'] ?? '0'),
                    );
                    break;

                case 'MIN_NOTIONAL':
                    $result['min_notional'] = new BinanceFilterData(
                        minNotional: $this->safeDecimal($filter['minNotional'] ?? '0'),
                    );
                    break;

                case 'NOTIONAL':
                    $result['notional'] = new BinanceFilterData(
                        minNotional: $this->safeDecimal($filter['minNotional'] ?? '0'),
                        maxNotional: $this->safeDecimal($filter['maxNotional'] ?? '0'),
                    );
                    break;
            }
        }

        return $result;
    }

    /**
     * Safely convert a value to a decimal string, preserving precision.
     * Binance sends all filter values as strings in the JSON response,
     * so we primarily handle strings. For non-string numerics, use
     * number_format to avoid float precision loss.
     */
    protected function safeDecimal(mixed $value): string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            // Floats lose precision beyond ~15 digits; Binance sends strings anyway
            return number_format($value, 10, '.', '');
        }
        return '0';
    }
}
