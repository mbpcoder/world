<?php

namespace TheCoder\World\Tests\Unit;

use Illuminate\Support\Facades\DB;
use TheCoder\World\Seeders\WorldLocationTableSeeder;
use TheCoder\World\Tests\TestCase;

class ExtraDataTest extends TestCase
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

    public function test_extra_fills_provinces_more_cities_and_country_area()
    {
        $citiesBefore = $this->citiesWithPopulation('IRN');

        // GeoNames' per-country file has the same format as allCountries.zip
        // but is only ~13 MB, so the test doesn't download 400 MB.
        config([
            'world.extra'          => true,
            'world.extra_data_url' => 'https://download.geonames.org/export/dump/IR.zip',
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

            // Country area from GeoNames shapes (all countries, not only Iran).
            $iran = \TheCoder\World\Facades\World::countries()->byEnglishName('Iran')->first();
            $this->assertNotNull($iran->area);
            $this->assertNotEmpty($iran->area->polygons);
            // Points are stored "lat lng": Iran lies around 25-40N, 44-63E.
            $point = $iran->area->polygons[0]->getPoints()[0];
            $this->assertGreaterThan(24, $point->getLatitude());
            $this->assertLessThan(41, $point->getLatitude());
            $this->assertGreaterThan(43, $point->getLongitude());

            // Not in the Iran-only file, so no province population.
            $this->assertNull($this->population('region', 'Lazio', 'ITA'));
        } finally {
            config(['world.extra' => false]);
            $this->seed(WorldLocationTableSeeder::class);

            // A normal re-seed keeps existing areas.
            $this->assertNotNull(
                DB::table(config('world.table_name'))->where('type', 'country')->where('iso_code', 'IRN')->value('area')
            );
            DB::table(config('world.table_name'))->update(['area' => null]);
            @unlink(WorldLocationTableSeeder::geoNamesLocalPath('https://download.geonames.org/export/dump/IR.zip'));
        }

        $this->assertNull($this->population('province', 'Tehran', 'IRN'));
        $this->assertSame($citiesBefore, $this->citiesWithPopulation('IRN'));
    }

    public function test_extra_area_is_fill_only_unless_overwriting()
    {
        $table  = config('world.table_name');
        $custom = 'MULTIPOLYGON(((1 2,3 4,5 6,1 2)))';
        $area   = fn(string $iso3) => DB::table($table)->where('type', 'country')->where('iso_code', $iso3)->value('area');

        DB::table($table)->where('type', 'country')->where('iso_code', 'IRQ')->update(['area' => $custom]);

        config([
            'world.extra'          => true,
            'world.extra_data_url' => 'https://download.geonames.org/export/dump/IR.zip',
        ]);

        try {
            $this->seed(WorldLocationTableSeeder::class);

            $this->assertSame($custom, $area('IRQ'), 'an existing area is kept');
            $this->assertNotNull($area('IRN'), 'an empty area is filled');

            config(['world.overwrite' => true]);
            $this->seed(WorldLocationTableSeeder::class);

            $this->assertNotNull($area('IRQ'));
            $this->assertNotSame($custom, $area('IRQ'), 'overwrite replaces it');
        } finally {
            config(['world.extra' => false, 'world.overwrite' => false]);
            $this->seed(WorldLocationTableSeeder::class);
            DB::table($table)->update(['area' => null]);
            @unlink(WorldLocationTableSeeder::geoNamesLocalPath('https://download.geonames.org/export/dump/IR.zip'));
        }
    }
}
