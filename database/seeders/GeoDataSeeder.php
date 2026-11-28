<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class GeoDataSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $this->call([
                ProvinceSeeder::class,
                DistrictSeeder::class,
                CitySeeder::class,
            ]);
        });
    }
}
