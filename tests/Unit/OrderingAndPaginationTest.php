<?php

namespace TheCoder\World\Tests\Unit;

use TheCoder\World\Facades\World;
use TheCoder\World\OrderColumn;
use TheCoder\World\OrderDirection;
use TheCoder\World\Tests\TestCase;

class OrderingAndPaginationTest extends TestCase
{
    public function test_order_by_population_desc_puts_biggest_city_first()
    {
        $this->assertSame('Tehran', World::countries('Iran')->cities()->orderByPopulationDesc()->first()->englishName);
    }

    public function test_order_by_population_asc_puts_null_population_last()
    {
        $cities = World::countries('Iran')->cities()->orderByPopulation()->get();

        $this->assertNotNull($cities->first()->population);
        $this->assertNull($cities->last()->population);

        $known = $cities->pluck('population')->filter(fn($p) => $p !== null)->values()->all();
        $sorted = $known;
        sort($sorted);
        $this->assertSame($sorted, $known);
    }

    public function test_order_by_population_desc_puts_null_population_last()
    {
        $cities = World::countries('Iran')->cities()->orderByPopulationDesc()->get();

        $this->assertNull($cities->last()->population);
    }

    public function test_enum_order_by_matches_shortcut()
    {
        $viaEnum = World::countries()->orderBy(OrderColumn::ENGLISH_NAME, OrderDirection::DESC)->take(5)->get()->pluck('englishName')->all();
        $viaShortcut = World::countries()->orderByEnglishNameDesc()->take(5)->get()->pluck('englishName')->all();

        $this->assertSame($viaShortcut, $viaEnum);
    }

    public function test_order_by_english_name_is_alphabetical()
    {
        $names = World::countries()->orderByEnglishName()->get()->pluck('englishName')->all();
        $sorted = $names;
        sort($sorted, SORT_STRING);

        $this->assertSame($sorted, $names);
    }

    public function test_chained_orders_apply_in_call_order()
    {
        $countries = World::countries()->orderByPriorityDesc()->orderByEnglishName()->get();

        $names = $countries->pluck('englishName')->all();
        $sorted = $names;
        sort($sorted, SORT_STRING);

        // All priorities are equal, so the secondary sort decides.
        $this->assertSame($sorted, $names);
    }

    public function test_order_by_direction_parameter()
    {
        $this->assertSame(
            World::countries()->orderByNativeNameDesc()->first()->id,
            World::countries()->orderByNativeName(OrderDirection::DESC)->first()->id
        );
    }

    public function test_take_and_skip_paginate()
    {
        $all = World::countries()->orderByEnglishName()->get()->pluck('id')->all();

        $page2 = World::countries()->orderByEnglishName()->skip(10)->take(10)->get()->pluck('id')->all();

        $this->assertSame(array_slice($all, 10, 10), $page2);
    }

    public function test_take_limits_results()
    {
        $this->assertCount(3, World::cities()->take(3)->get());
    }

    public function test_negative_take_throws()
    {
        $this->expectException(\InvalidArgumentException::class);
        World::cities()->take(-1);
    }

    public function test_negative_skip_throws()
    {
        $this->expectException(\InvalidArgumentException::class);
        World::cities()->skip(-1);
    }

    public function test_count_ignores_order_take_and_skip()
    {
        $total = World::countries()->count();

        $this->assertSame($total, World::countries()->orderByEnglishName()->skip(10)->take(5)->count());
    }
}
