<?php

namespace TheCoder\World\Tests\Unit;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use TheCoder\World\Tests\TestCase;

class PopulationTest extends TestCase
{
    public function test_population_column_exists()
    {
        $this->assertTrue(Schema::hasColumn(config('world.table_name'), 'population'));
    }

    public function test_countries_have_population()
    {
        $population = DB::table(config('world.table_name'))
            ->where('type', 'country')
            ->where('iso_code', 'IRN')
            ->value('population');

        $this->assertGreaterThan(50_000_000, $population);
    }

    public function test_capital_cities_have_population()
    {
        $table = config('world.table_name');

        foreach (['Tehran' => 'IRN', 'Dhaka' => 'BGD', 'Ankara' => 'TUR'] as $city => $countryIso) {
            $countryId = DB::table($table)->where('type', 'country')->where('iso_code', $countryIso)->value('id');
            $population = DB::table($table)
                ->where('type', 'city')
                ->where('country_id', $countryId)
                ->where('english_name', $city)
                ->value('population');

            $this->assertGreaterThan(1_000_000, $population, "$city should have a population");
        }
    }

    public function test_small_or_unmatched_cities_have_null_population()
    {
        $this->assertGreaterThan(
            0,
            DB::table(config('world.table_name'))->where('type', 'city')->whereNull('population')->count()
        );
    }

    public function test_provinces_and_continents_have_null_population()
    {
        $this->assertSame(
            0,
            DB::table(config('world.table_name'))
                ->whereIn('type', ['continent', 'province', 'region'])
                ->whereNotNull('population')
                ->count()
        );
    }

    public function test_world_returns_population_on_location()
    {
        $tehran = \TheCoder\World\Facades\World::cities()->byEnglishName('Tehran')->first();

        $this->assertNotNull($tehran);
        $this->assertGreaterThan(1_000_000, $tehran->population);
    }
}
