<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BinanceFoundationSeeder extends Seeder
{
    public function run(): void
    {
        $now = Carbon::now();

        $exchange = [
            'code' => 'BINANCE',
            'name' => 'Binance',
            'country' => 'XX',
            'timezone' => 'UTC',
            'is_active' => true,
        ];

        $existingExchange = DB::table('exchanges')->where('code', 'BINANCE')->first();
        if ($existingExchange) {
            DB::table('exchanges')
                ->where('code', 'BINANCE')
                ->update(array_merge($exchange, ['updated_at' => $now]));
        } else {
            DB::table('exchanges')->insert(array_merge($exchange, [
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        }

        $binanceExchangeId = DB::table('exchanges')->where('code', 'BINANCE')->value('id');
        $cryptoAssetClassId = DB::table('asset_classes')->where('code', 'crypto')->value('id');

        if (! $binanceExchangeId || ! $cryptoAssetClassId) {
            $this->command?->getOutput()->writeln('<fg=red>ERROR: Required parent records not found. Run AssetClassSeeder and ExchangeSeeder first.</>');

            return;
        }

        $market = [
            'code' => 'SPOT',
            'name' => 'Crypto Spot',
            'exchange_id' => $binanceExchangeId,
            'asset_class_id' => $cryptoAssetClassId,
            'quote_freshness_threshold_seconds' => 5,
            'is_active' => true,
        ];

        $existingMarket = DB::table('markets')
            ->where('code', 'SPOT')
            ->where('exchange_id', $binanceExchangeId)
            ->first();

        if ($existingMarket) {
            DB::table('markets')
                ->where('code', 'SPOT')
                ->where('exchange_id', $binanceExchangeId)
                ->update(array_merge($market, ['updated_at' => $now]));
        } else {
            DB::table('markets')->insert(array_merge($market, [
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        }

        $provider = [
            'code' => 'binance',
            'name' => 'Binance Market Data',
            'base_url' => 'https://api.binance.com',
            'supported_asset_classes' => json_encode(['crypto']),
            'config' => json_encode([
                'rest' => [
                    'base_path' => '/api/v3',
                ],
            ]),
            'is_active' => true,
        ];

        $existingProvider = DB::table('market_data_providers')->where('code', 'binance')->first();
        if ($existingProvider) {
            DB::table('market_data_providers')
                ->where('code', 'binance')
                ->update(array_merge($provider, ['updated_at' => $now]));
        } else {
            DB::table('market_data_providers')->insert(array_merge($provider, [
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        }
    }
}