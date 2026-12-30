<?php

namespace App\Console\Commands;

use Amp\Cancellation;
use Amp\SignalCancellation;
use Amp\Websocket\Client\WebsocketConnection;
use App\Services\MarketData\Binance\BinanceWebSocketClient;
use App\Services\MarketData\Binance\BinanceWebSocketConsumer;
use App\Services\MarketData\QuoteBuffer;
use App\Services\MarketData\QuoteDto;
use App\Services\MarketData\QuoteRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class BinanceIngestQuotesCommand extends Command
{
    protected $signature = 'binance:ingest-quotes
                            {--dry-run : Build the stream URL and validate config without connecting}';

    protected $description = 'Ingest Binance Spot WebSocket market-data quotes into market_quotes.';

    public function __construct(
        private QuoteRepository $quoteRepository,
        private QuoteBuffer $quoteBuffer,
        private BinanceWebSocketClient $webSocketClient,
        private BinanceWebSocketConsumer $consumer,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $config = config('binance_websocket');

        if (! $config['enabled'] ?? true) {
            $this->error('Binance WebSocket ingestion is disabled in config.');
            return Command::FAILURE;
        }

        $endpoint = $config['endpoint'];
        $providerCode = $config['provider_code'] ?? 'binance';
        $streamSeparator = $config['stream_separator'] ?? '/';

        $instruments = $this->loadInstruments($providerCode);

        if ($instruments === []) {
            $this->error('No active Binance Spot instruments found. Run binance:sync-instruments first.');
            return Command::FAILURE;
        }

        $streamNames = $this->buildStreamNames($instruments, $config['streams'] ?? []);
        $streamUrl = $this->buildStreamUrl($endpoint, $streamNames, $streamSeparator);

        $this->info('Binance Spot WebSocket Quote Ingestion');
        $this->info('======================================');
        $this->line("Instruments: " . count($instruments));
        $this->line("Streams:     " . count($streamNames));
        $this->line("URL:         " . $streamUrl);
        $this->newLine();

        if ($this->option('dry-run')) {
            $this->info('Dry run complete. No connection established.');
            return Command::SUCCESS;
        }

        // Load symbol -> instrumentId mapping into the repository.
        $this->quoteRepository->loadSymbolMap();

        // Set up signal-based cancellation for graceful shutdown.
        $signalCancellation = new SignalCancellation([SIGINT, SIGTERM]);
        $stopRequested = false;
        $signalCancellation->subscribe(function () use (&$stopRequested): void {
            $stopRequested = true;
            $this->info("\nShutdown signal received. Draining buffer...");
        });

        $reconnectConfig = $config['reconnect'] ?? [];
        $maxAttempts = $reconnectConfig['max_consecutive_attempts'] ?? 10;
        $initialDelay = $reconnectConfig['initial_delay_seconds'] ?? 1.0;
        $maxDelay = $reconnectConfig['max_delay_seconds'] ?? 30.0;
        $jitterFactor = $reconnectConfig['jitter_factor'] ?? 0.1;

        $attempt = 0;
        $exitCode = Command::SUCCESS;

        while (!$stopRequested && $attempt < $maxAttempts) {
            $attempt++;

            try {
                $connection = $this->webSocketClient->connect($streamUrl);
                $this->info("Connected to Binance WebSocket (attempt {$attempt}).");

                // Reload ordering tokens from the database after a successful
                // reconnection so the skip-stale optimization reflects current
                // DB state within this process. MySQL remains authoritative.
                $this->quoteRepository->reloadOrderingTokens();

                $this->runConnectionLoop($connection, $signalCancellation, $stopRequested);

                if ($stopRequested) {
                    break;
                }

                $this->warn('Connection closed unexpectedly. Will reconnect...');
            } catch (\Throwable $e) {
                $this->error('Connection failed: ' . $e->getMessage());

                if ($stopRequested || $attempt >= $maxAttempts) {
                    $exitCode = Command::FAILURE;
                    break;
                }

                $delay = min($initialDelay * (2 ** ($attempt - 1)), $maxDelay);
                $delay += $delay * $jitterFactor * (mt_rand() / mt_getrandmax());
                $this->info("Reconnecting in " . number_format($delay, 2) . "s...");
                \Amp\delay($delay);
            }
        }

        // Graceful shutdown: flush buffer during the grace period.
        $flushResult = $this->flushBufferOnShutdown($config);

        if ($stopRequested) {
            $this->info('Shutdown complete.');
        } elseif ($attempt >= $maxAttempts) {
            $this->error('Maximum reconnection attempts reached. Exiting.');
            $exitCode = Command::FAILURE;
        }

        // Exit non-zero if valid retained entries remain unpersisted.
        if ($flushResult['unpersisted'] > 0) {
            $exitCode = Command::FAILURE;
        }

        return $exitCode;
    }

    /**
     * Load active Binance Spot instruments from the database.
     *
     * @return array<int, array{symbol: string, instrument_id: int}>
     */
    private function loadInstruments(string $providerCode): array
    {
        $rows = \Illuminate\Support\Facades\DB::table('instruments as i')
            ->join('provider_instrument_mappings pim', 'pim.instrument_id', '=', 'i.id')
            ->join('market_data_providers mdp', 'mdp.id', '=', 'pim.market_data_provider_id')
            ->join('markets m', 'm.id', '=', 'i.market_id')
            ->where('mdp.code', $providerCode)
            ->where('m.code', 'SPOT')
            ->where('i.is_tradable', true)
            ->select('i.id as instrument_id', 'pim.provider_symbol as symbol')
            ->distinct()
            ->get();

        return array_map(
            fn ($row) => ['symbol' => (string) $row->symbol, 'instrument_id' => (int) $row->instrument_id],
            $rows->all()
        );
    }

    /**
     * Build the list of combined-stream names (lowercase).
     *
     * @return string[]
     */
    private function buildStreamNames(array $instruments, array $streams): array
    {
        $names = [];

        foreach ($instruments as $instrument) {
            $symbol = Str::lower($instrument['symbol']);

            foreach ($streams as $group => $suffix) {
                $names[] = $symbol . $suffix;
            }
        }

        return $names;
    }

    /**
     * Build the combined-stream URL with all streams in the query string.
     */
    private function buildStreamUrl(string $endpoint, array $streamNames, string $separator): string
    {
        $query = 'streams=' . implode($separator, $streamNames);
        return $endpoint . '?' . $query;
    }

    /**
     * Run the message loop for a single connection until it closes or stop is requested.
     */
    private function runConnectionLoop(
        WebsocketConnection $connection,
        Cancellation $cancellation,
        bool &$stopRequested
    ): void {
        $onQuote = function (int $instrumentId, QuoteDto $dto) use (&$stopRequested): bool {
            if ($stopRequested) {
                return false;
            }

            return $this->quoteRepository->upsertQuote($instrumentId, $dto);
        };

        $this->consumer->run($connection, $onQuote, $cancellation);
    }

    /**
     * Flush remaining buffer entries during shutdown grace period.
     *
     * @return array{persisted: int, rejected: int, unpersisted: int}
     */
    private function flushBufferOnShutdown(array $config): array
    {
        $graceSeconds = $config['shutdown']['grace_seconds'] ?? 30;

        $deadline = microtime(true) + $graceSeconds;
        $persisted = 0;
        $rejected = 0;
        $unpersisted = 0;

        $entries = $this->quoteBuffer->drain();

        if (!empty($entries)) {
            $this->info("Flushing " . count($entries) . " buffered quote(s) during shutdown grace period...");

            foreach ($entries as $entry) {
                if (microtime(true) >= $deadline) {
                    break;
                }

                $instrumentId = $this->quoteRepository->instrumentId($entry->symbol);
                if ($instrumentId === null) {
                    $unpersisted++;
                    continue;
                }

                try {
                    $accepted = $this->quoteRepository->upsertQuote($instrumentId, $entry);
                    if ($accepted) {
                        $persisted++;
                    } else {
                        // Authoritative rejection/no-op — not data loss.
                        $rejected++;
                    }
                } catch (\Throwable) {
                    $unpersisted++;
                }
            }
        }

        $remaining = count($entries) - $persisted - $rejected;
        if ($remaining > 0) {
            // Entries remaining because the deadline elapsed or were counted
            // as unpersisted during iteration.
            $this->warn("Shutdown grace period elapsed. {$remaining} quote(s) not persisted.");
        } else {
            $this->info("All buffered quotes persisted during shutdown.");
        }

        $this->info(
            sprintf(
                'Shutdown flush complete: %d persisted, %d rejected (no-op), %d unpersisted.',
                $persisted,
                $rejected,
                $unpersisted
            )
        );

        return [
            'persisted' => $persisted,
            'rejected' => $rejected,
            'unpersisted' => $unpersisted,
        ];
    }
}
