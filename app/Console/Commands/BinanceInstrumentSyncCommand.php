<?php

namespace App\Console\Commands;

use App\Services\MarketData\Binance\BinanceInstrumentSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class BinanceInstrumentSyncCommand extends Command
{
    protected $signature = 'binance:sync-instruments
                            {--list : List all eligible USDT spot symbols from Binance}
                            {--select=* : Comma-separated list of symbols to sync (e.g., --select=BTCUSDT,ETHUSDT)}
                            {--all : Sync all eligible symbols (not recommended, use --select for curation)}
                            {--handle-delisted : Update status for delisted/suspended symbols}
                            {--dry-run : Show what would be synced without making changes}';

    protected $description = 'Sync Binance Spot USDT instruments to Tradewise. Use --list to review eligible symbols, then --select to sync curated subset.';

    public function __construct(
        protected BinanceInstrumentSyncService $syncService
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->info('Binance Instrument Synchronization');
        $this->info('===================================');

        if ($this->option('list')) {
            return $this->listEligibleSymbols();
        }

        if ($this->option('handle-delisted')) {
            return $this->handleDelisted();
        }

        $selected = $this->option('select');
        // Handle both multiple --select flags and comma-separated string
        if (is_string($selected)) {
            $selected = array_map('trim', explode(',', $selected));
        } elseif (is_array($selected)) {
            // Already an array from multiple --select flags
            // Could be array of strings OR array with one comma-separated string
            if (count($selected) === 1 && is_string($selected[0]) && str_contains($selected[0], ',')) {
                $selected = array_map('trim', explode(',', $selected[0]));
            } else {
                $selected = array_map('trim', $selected);
            }
        }
        $syncAll = $this->option('all');
        $dryRun = $this->option('dry-run');

        if (empty($selected) && !$syncAll) {
            $this->error('No symbols selected. Use --select=BTCUSDT,ETHUSDT or --all (not recommended).');
            $this->info('First run with --list to see eligible symbols.');
            return Command::FAILURE;
        }

        if ($syncAll) {
            $this->warn('WARNING: --all will sync ALL eligible USDT spot symbols.');
            $this->warn('This is not recommended for production. Use --select for curated sync.');

            if (!$this->confirm('Are you sure you want to sync all eligible symbols?')) {
                $this->info('Cancelled.');
                return Command::SUCCESS;
            }

            $selected = array_column($this->syncService->fetchEligibleSymbols(), 'symbol');
        }

        if ($dryRun) {
            return $this->dryRun($selected);
        }

        return $this->syncSelected($selected);
    }

    protected function listEligibleSymbols(): int
    {
        $this->info('Fetching eligible Binance USDT Spot symbols...');

        try {
            $symbols = $this->syncService->fetchEligibleSymbols();

            if (empty($symbols)) {
                $this->warn('No eligible symbols found.');
                return Command::SUCCESS;
            }

            $this->info("Found " . count($symbols) . " eligible USDT Spot symbols:\n");

            $this->syncService->displayEligibleSymbols($symbols);

            $this->newLine();
            $this->info('To sync a curated subset, run:');
            $this->line('  php artisan binance:sync-instruments --select=BTCUSDT,ETHUSDT,BNBUSDT');
            $this->newLine();
            $this->info('Or for dry-run (no changes):');
            $this->line('  php artisan binance:sync-instruments --select=BTCUSDT,ETHUSDT --dry-run');

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Failed to fetch exchange info: ' . $e->getMessage());
            Log::error('Binance exchangeInfo fetch failed', ['error' => $e->getMessage()]);
            return Command::FAILURE;
        }
    }

    protected function dryRun(array $selected): int
    {
        $this->info('DRY RUN - No changes will be made');
        $this->info('==================================');

        $eligibleSymbols = $this->syncService->fetchEligibleSymbols();
        $eligibleMap = array_combine(
            array_column($eligibleSymbols, 'symbol'),
            $eligibleSymbols
        );

        $this->table(
            ['Symbol', 'Base', 'Quote', 'Tick Size', 'Step Size', 'Min Qty', 'Valid', 'Action'],
            array_map(function ($symbol) use ($eligibleMap) {
                $binance = $eligibleMap[$symbol] ?? null;
                if (!$binance) {
                    return [$symbol, 'N/A', 'N/A', 'N/A', 'N/A', 'N/A', '✗', 'NOT FOUND'];
                }
                return [
                    $binance->symbol,
                    $binance->baseAsset,
                    $binance->quoteAsset,
                    $binance->getTickSize(),
                    $binance->getStepSize(),
                    $binance->getMinQty(),
                    $binance->isValid() ? '✓' : '✗',
                    $binance->isValid() ? 'Would sync' : 'Invalid filters',
                ];
            }, $selected)
        );

        return Command::SUCCESS;
    }

    protected function syncSelected(array $selected): int
    {
        $this->info("Syncing " . count($selected) . " selected symbols...");
        $this->newLine();

        try {
            $results = $this->syncService->syncSelectedSymbols($selected);

            $this->info('Sync Complete');
            $this->info('=============');
            $this->line("Created:   {$results['created']}");
            $this->line("Updated:   {$results['updated']}");
            $this->line("Skipped:   {$results['skipped']}");
            $this->line("Errors:    " . count($results['errors']));

            if (!empty($results['errors'])) {
                $this->newLine();
                $this->error('Errors encountered:');
                foreach ($results['errors'] as $error) {
                    $this->line("  - {$error}");
                }
                return Command::FAILURE;
            }

            $this->newLine();
            $this->info('Next steps:');
            $this->line('  - Run php artisan binance:sync-instruments --handle-delisted to update delisted symbols');
            $this->line('  - Verify instruments in database: php artisan tinker --execute="App\Models\Instrument::whereHas(\'market\', fn(\$q) => \$q->where(\'code\', \'SPOT\"))->get([\'symbol\', \'is_tradable\', \'market_min_qty\'])"');

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Sync failed: ' . $e->getMessage());
            Log::error('Binance instrument sync failed', ['error' => $e->getMessage()]);
            return Command::FAILURE;
        }
    }

    protected function handleDelisted(): int
    {
        $this->info('Checking for delisted/suspended symbols...');

        try {
            $results = $this->syncService->handleDelistedSymbols();

            $this->info('Delisted/suspended handling complete');
            $this->info('================================');
            $this->line("Not Found: {$results['not_found']}");
            $this->line("Suspended: {$results['suspended']}");
            $this->line("Confirmed Delisted: {$results['confirmed_delisted']}");

            if (!empty($results['review_required'])) {
                $this->newLine();
                $this->warn("Review required for {$results['not_found']} symbol(s) absent from Binance:");
                foreach ($results['review_required'] as $review) {
                    $this->line("  - {$review['symbol']} (instrument ID {$review['instrument_id']}, status: {$review['instrument_status']})");
                    $this->line("    {$review['note']}");
                }
            }

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Failed to handle delisted symbols: ' . $e->getMessage());
            Log::error('Delisted handling failed', ['error' => $e->getMessage()]);
            return Command::FAILURE;
        }
    }
}
