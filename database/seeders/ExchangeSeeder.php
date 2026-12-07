<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

class ExchangeSeeder extends Seeder
{
    public function run(): void
    {
        $exchanges = [
            [
                'code' => 'NSE',
                'name' => 'National Stock Exchange of India',
                'country' => 'IN',
                'timezone' => 'Asia/Kolkata',
                'is_active' => false,
            ],
            [
                'code' => 'BSE',
                'name' => 'BSE Limited',
                'country' => 'IN',
                'timezone' => 'Asia/Kolkata',
                'is_active' => false,
            ],
        ];

        $now = Carbon::now();

        foreach ($exchanges as $exchange) {
            $existing = DB::table('exchanges')->where('code', $exchange['code'])->first();

            if ($existing) {
                DB::table('exchanges')
                    ->where('code', $exchange['code'])
                    ->update(array_merge($exchange, ['updated_at' => $now]));
            } else {
                DB::table('exchanges')->insert(array_merge($exchange, [
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
            }
        }
    }
}