<?php

namespace TheCoder\World\Tests\Unit;

use Illuminate\Support\Facades\DB;
use TheCoder\World\Tests\TestCase;

class CapitalsTest extends TestCase
{
    private function capitalsOf(string $countryIso3): array
    {
        $table     = config('world.table_name');
        $countryId = DB::table($table)->where('type', 'country')->where('iso_code', $countryIso3)->value('id');

        return DB::table($table)
            ->where('type', 'city')
            ->where('country_id', $countryId)
            ->where('is_capital', true)
            ->pluck('english_name')
            ->all();
    }

    public function test_united_states_has_a_single_capital()
    {
        $this->assertSame(['Washington D.C.'], $this->capitalsOf('USA'));
    }

    public function test_poland_has_a_single_capital()
    {
        $this->assertSame(['Warsaw'], $this->capitalsOf('POL'));
    }

    public function test_capital_spelled_differently_in_source_data_is_found()
    {
        // dr5hn's country capital names don't match its city names for these.
        $this->assertCount(1, $this->capitalsOf('BRA'));
        $this->assertCount(1, $this->capitalsOf('CMR'));
    }

    public function test_no_country_has_more_than_one_capital_from_geonames()
    {
        $table = config('world.table_name');

        $countriesWithMany = DB::table($table)
            ->where('type', 'city')
            ->where('is_capital', true)
            ->groupBy('country_id')
            ->havingRaw('count(*) > 1')
            ->pluck('country_id')
            ->all();

        $this->assertSame([], $countriesWithMany);
    }
}
