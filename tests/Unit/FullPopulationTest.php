<?php

namespace TheCoder\World\Tests\Unit;

use Illuminate\Support\Facades\DB;
use TheCoder\World\Seeders\WorldLocationTableSeeder;
use TheCoder\World\Tests\TestCase;

class FullPopulationTest extends TestCase
{
    private function population(string $type, string $name, string $countryIso3): ?int
    {
        $table     = config('world.table_name');
        $countryId = DB::table($table)->where('type', 'country')->where('iso_code', $countryIso3)->value('id');

        return DB::table($table)
            ->where('type', $type)
            ->where('country_id', $countryId)
            ->where('english_name', $name)
            ->value('population');
    }

    private function citiesWithPopulation(string $countryIso3): int
    {
        $table     = config('world.table_name');
        $countryId = DB::table($table)->where('type', 'country')->where('iso_code', $countryIso3)->value('id');

        return DB::table($table)->where('type', 'city')->where('country_id', $countryId)->whereNotNull('population')->count();
    }

    public function test_full_population_fills_provinces_and_more_cities()
    {
        $citiesBefore = $this->citiesWithPopulation('IRN');

        // GeoNames' per-country file has the same format as allCountries.zip
        // but is only ~13 MB, so the test doesn't download 400 MB.
        config([
            'world.full_population'          => true,
            'world.full_population_data_url' => 'https://download.geonames.org/export/dump/IR.zip',
        ]);

        try {
            $this->seed(WorldLocationTableSeeder::class);

            $this->assertGreaterThan(10_000_000, $this->population('province', 'Tehran', 'IRN'));
            $this->assertGreaterThan(1_000_000, $this->population('province', 'Isfahan', 'IRN'));
            $this->assertGreaterThan($citiesBefore * 2, $this->citiesWithPopulation('IRN'));
            $this->assertGreaterThan(
                50_000_000,
                DB::table(config('world.table_name'))->where('type', 'country')->where('iso_code', 'IRN')->value('population')
            );

            // Not in the Iran-only file, so no province population.
            $this->assertNull($this->population('region', 'Lazio', 'ITA'));
        } finally {
            config(['world.full_population' => false]);
            $this->seed(WorldLocationTableSeeder::class);
            @unlink(WorldLocationTableSeeder::geoNamesLocalPath('https://download.geonames.org/export/dump/IR.zip'));
        }

        $this->assertNull($this->population('province', 'Tehran', 'IRN'));
        $this->assertSame($citiesBefore, $this->citiesWithPopulation('IRN'));
    }
}
