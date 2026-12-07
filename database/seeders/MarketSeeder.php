<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

class MarketSeeder extends Seeder
{
    public function run(): void
    {
        // Resolve foreign keys by code, not numeric ID
        $nseId = DB::table('exchanges')->where('code', 'NSE')->value('id');
        $bseId = DB::table('exchanges')->where('code', 'BSE')->value('id');
        $stockAssetClassId = DB::table('asset_classes')->where('code', 'stock')->value('id');

        if (! $nseId || ! $bseId || ! $stockAssetClassId) {
            $this->command?->getOutput()->writeln('<fg=red>ERROR: Required parent records not found. Run AssetClassSeeder and ExchangeSeeder first.</>');
            return;
        }

        $markets = [
            [
                'code' => 'EQ',
                'name' => 'Equity Market',
                'exchange_id' => $nseId,
                'asset_class_id' => $stockAssetClassId,
                'quote_freshness_threshold_seconds' => 5,
                'is_active' => false,
            ],
            [
                'code' => 'EQ',
                'name' => 'Equity Market',
                'exchange_id' => $bseId,
                'asset_class_id' => $stockAssetClassId,
                'quote_freshness_threshold_seconds' => 5,
                'is_active' => false,
            ],
        ];

        $now = Carbon::now();

        foreach ($markets as $market) {
            $existing = DB::table('markets')
                ->where('code', $market['code'])
                ->where('exchange_id', $market['exchange_id'])
                ->first();

            if ($existing) {
                DB::table('markets')
                    ->where('code', $market['code'])
                    ->where('exchange_id', $market['exchange_id'])
                    ->update(array_merge($market, ['updated_at' => $now]));
            } else {
                DB::table('markets')->insert(array_merge($market, [
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
            }
        }
    }
}