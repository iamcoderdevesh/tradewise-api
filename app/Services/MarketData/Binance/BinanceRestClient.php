<?php

namespace App\Services\MarketData\Binance;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;

class BinanceRestClient
{
    protected string $baseUrl;
    protected string $basePath;
    protected int $timeout;
    protected int $connectTimeout;

    public function __construct()
    {
        $this->baseUrl = config('binance.rest.base_url', 'https://api.binance.com');
        $this->basePath = config('binance.rest.base_path', '/api/v3');
        $this->timeout = config('binance.rest.timeout_seconds', 10);
        $this->connectTimeout = config('binance.rest.connect_timeout_seconds', 3);
    }

    /**
     * Create a configured HTTP client for Binance requests.
     */
    protected function client(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->connectTimeout($this->connectTimeout)
            ->timeout($this->timeout)
            ->acceptJson();
    }

    /**
     * Fetch exchange information from Binance using memory-efficient parsing.
     * Extracts only eligible USDT Spot symbols without loading full response.
     *
     * @throws \Illuminate\Http\Client\ConnectionException
     * @throws \Illuminate\Http\Client\RequestException
     * @throws \JsonException
     */
    public function getExchangeInfo(): array
    {
        $endpoint = $this->basePath . config('binance.endpoints.exchange_info', '/exchangeInfo');

        $response = $this->client()
            ->retry(3, 100, function (\Throwable $exception) {
                return $exception instanceof \Illuminate\Http\Client\ConnectionException
                    || ($exception instanceof \Illuminate\Http\Client\RequestException
                        && ($exception->response?->serverError() || $exception->response?->status() === 429));
            })
            ->get($endpoint)
            ->throw();

        // Parse with memory-efficient extraction - only keep needed fields
        return $this->parseExchangeInfoStream($response->body());
    }

    /**
     * Parse exchangeInfo JSON by extracting and decoding each symbol object individually.
     * This avoids loading the entire symbols array (1400+ symbols with full filter data)
     * into memory at once, which would exceed 128MB limit.
     *
     * @throws \JsonException
     */
    protected function parseExchangeInfoStream(string $json): array
    {
        // Find the "symbols" array in the JSON
        $symbolsKey = '"symbols":';
        $pos = strpos($json, $symbolsKey);

        if ($pos === false) {
            throw new \InvalidArgumentException('Invalid exchangeInfo response: missing "symbols" key');
        }

        // Find the opening bracket of the symbols array
        $arrayStart = strpos($json, '[', $pos);
        if ($arrayStart === false) {
            throw new \InvalidArgumentException('Invalid exchangeInfo response: missing symbols array opening bracket');
        }

        // Find the matching closing bracket by counting nested brackets
        $depth = 0;
        $arrayEnd = -1;
        for ($i = $arrayStart; $i < strlen($json); $i++) {
            $char = $json[$i];
            if ($char === '[') {
                $depth++;
            } elseif ($char === ']') {
                $depth--;
                if ($depth === 0) {
                    $arrayEnd = $i;
                    break;
                }
            }
        }

        if ($arrayEnd === -1) {
            throw new \InvalidArgumentException('Invalid exchangeInfo response: unmatched brackets in symbols array');
        }

        // Extract just the symbols array JSON substring (content without outer brackets)
        $symbolsJson = substr($json, $arrayStart + 1, $arrayEnd - $arrayStart - 1);

        // Now parse each symbol object individually from the array content
        // by finding balanced { } pairs
        $result = [];
        $depth = 0;
        $objStart = -1;
        $len = strlen($symbolsJson);

        for ($i = 0; $i < $len; $i++) {
            $char = $symbolsJson[$i];
            if ($char === '{') {
                if ($depth === 0) {
                    $objStart = $i;
                }
                $depth++;
            } elseif ($char === '}') {
                $depth--;
                if ($depth === 0 && $objStart !== -1) {
                    // Found a complete symbol object
                    $symbolJson = substr($symbolsJson, $objStart, $i - $objStart + 1);
                    try {
                        $symbol = json_decode($symbolJson, true, 512, JSON_THROW_ON_ERROR);
                        if (is_array($symbol)) {
                            // Early filter: only keep USDT, TRADING, SPOT symbols
                            $quoteAsset = $symbol['quoteAsset'] ?? '';
                            $status = $symbol['status'] ?? '';
                            $marketType = $symbol['marketType'] ?? 'SPOT';

                            if ($quoteAsset === 'USDT' && $status === 'TRADING' && $marketType === 'SPOT') {
                                // Extract only the fields we need
                                $result[] = [
                                    'symbol' => $symbol['symbol'] ?? '',
                                    'status' => $status,
                                    'baseAsset' => $symbol['baseAsset'] ?? '',
                                    'quoteAsset' => $quoteAsset,
                                    'baseAssetPrecision' => $symbol['baseAssetPrecision'] ?? 0,
                                    'quoteAssetPrecision' => $symbol['quoteAssetPrecision'] ?? 0,
                                    'filters' => $symbol['filters'] ?? [],
                                    'marketType' => $marketType,
                                ];
                            }
                        }
                    } catch (\JsonException $e) {
                        // Skip malformed symbol objects
                        \Illuminate\Support\Facades\Log::warning('Failed to parse symbol object', [
                            'error' => $e->getMessage(),
                        ]);
                    }
                    $objStart = -1;
                }
            }
        }

        // Explicitly free the large symbols JSON string
        unset($symbolsJson);

        return ['symbols' => $result];
    }
}