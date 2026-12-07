<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

class AssetClassSeeder extends Seeder
{
    public function run(): void
    {
        $assetClasses = [
            [
                'code' => 'stock',
                'name' => 'Stocks / Equities',
                'description' => 'Equity instruments traded on stock exchanges',
            ],
            [
                'code' => 'crypto',
                'name' => 'Cryptocurrencies',
                'description' => 'Digital assets traded on cryptocurrency exchanges',
            ],
        ];

        $now = Carbon::now();

        foreach ($assetClasses as $assetClass) {
            $existing = DB::table('asset_classes')->where('code', $assetClass['code'])->first();

            if ($existing) {
                DB::table('asset_classes')
                    ->where('code', $assetClass['code'])
                    ->update(array_merge($assetClass, ['updated_at' => $now]));
            } else {
                DB::table('asset_classes')->insert(array_merge($assetClass, [
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
            }
        }
    }
}