<?php

namespace TheCoder\World\Tests\Unit;

use Illuminate\Support\Facades\DB;
use TheCoder\World\Facades\World;
use TheCoder\World\Seeders\WorldLocationTableSeeder;
use TheCoder\World\Tests\TestCase;

class UserEditsTest extends TestCase
{
    private function table()
    {
        return DB::table(config('world.table_name'));
    }

    private function tehranCity(): object
    {
        $iranId = $this->table()->where('type', 'country')->where('iso_code', 'IRN')->value('id');

        return $this->table()->where('type', 'city')->where('country_id', $iranId)->where('english_name', 'Tehran')->first();
    }

    /**
     * Hash a row the way the seeder does, for city rows.
     */
    private function cityHash(array $values): string
    {
        $seeder  = new \ReflectionClass(WorldLocationTableSeeder::class);
        $columns = array_values(array_intersect(
            $seeder->getConstant('HASHED_COLUMNS'),
            $seeder->getConstant('CITY_UPDATE_COLUMNS')
        ));

        return $seeder->getMethod('seedHash')->invoke(new WorldLocationTableSeeder(), $values, $columns);
    }

    private function reseed(bool $overwrite = false): void
    {
        config(['world.overwrite' => $overwrite]);
        try {
            $this->seed(WorldLocationTableSeeder::class);
        } finally {
            config(['world.overwrite' => false]);
        }
    }

    public function test_every_seeded_city_hash_matches_its_stored_values()
    {
        // If normalization differed between written and read values, every
        // row would look edited and stop receiving updates.
        $mismatches = 0;
        $this->table()->where('type', 'city')->orderBy('id')->chunk(5000, function ($rows) use (&$mismatches) {
            foreach ($rows as $row) {
                if ($row->seed_hash === null || $row->seed_hash !== $this->cityHash((array) $row)) {
                    $mismatches++;
                }
            }
        });

        $this->assertSame(0, $mismatches);
    }

    public function test_unedited_row_gets_source_updates()
    {
        $tehran = $this->tehranCity();

        // Pretend the previous seed wrote "Old name": value and hash agree, so not edited.
        $values = array_merge((array) $tehran, ['english_name' => 'Old name']);
        $this->table()->where('id', $tehran->id)->update(['english_name' => 'Old name', 'seed_hash' => $this->cityHash($values)]);

        $this->reseed();

        $this->assertSame('Tehran', $this->tehranCity()->english_name);
    }

    public function test_edited_values_are_kept_and_empty_columns_are_filled()
    {
        $tehran = $this->tehranCity();
        $this->table()->where('id', $tehran->id)->update(['native_name' => 'تهران', 'population' => null]);

        try {
            $this->reseed();

            $after = $this->tehranCity();
            $this->assertSame('تهران', $after->native_name);
            $this->assertSame((int) $tehran->population, (int) $after->population);
        } finally {
            $this->reseed(overwrite: true);
        }

        $this->assertSame('Tehran', $this->tehranCity()->native_name);
    }

    public function test_overwrite_replaces_edited_values()
    {
        $tehran = $this->tehranCity();
        $this->table()->where('id', $tehran->id)->update(['english_name' => 'My Tehran']);

        $this->reseed(overwrite: true);

        $this->assertSame('Tehran', $this->table()->where('id', $tehran->id)->value('english_name'));
    }

    public function test_editing_columns_outside_the_hash_is_not_an_edit()
    {
        $tehran = $this->tehranCity();
        $values = array_merge((array) $tehran, ['english_name' => 'Old name']);
        $this->table()->where('id', $tehran->id)->update([
            'priority'     => 7,
            'english_name' => 'Old name',
            'seed_hash'    => $this->cityHash($values),
        ]);

        try {
            $this->reseed();

            $after = $this->table()->where('id', $tehran->id)->first();
            $this->assertSame('Tehran', $after->english_name);
            $this->assertSame(7, (int) $after->priority);
        } finally {
            $this->table()->where('id', $tehran->id)->update(['priority' => 0]);
        }
    }

    public function test_deleted_rows_are_hidden_and_stay_deleted_after_seeding()
    {
        $tehran = $this->tehranCity();

        $this->assertSame(1, World::delete($tehran->id));

        try {
            $this->assertNull(World::cities()->byId($tehran->id)->first());
            $this->assertNotContains($tehran->id, World::countries('Iran')->cities()->get()->pluck('id')->all());

            $this->reseed(overwrite: true);

            $this->assertNotNull($this->table()->where('id', $tehran->id)->value('deleted_at'));
            $this->assertNull(World::cities()->byId($tehran->id)->first());
        } finally {
            $this->assertSame(1, World::restore($tehran->id));
        }

        $this->assertSame('Tehran', World::cities()->byId($tehran->id)->first()->englishName);
    }

    public function test_delete_and_restore_accept_locations_and_arrays()
    {
        $cities = World::countries('Iran')->cities()->orderByEnglishName()->take(2)->get();

        $this->assertSame(2, World::delete($cities->all()));
        $this->assertSame(0, World::delete($cities->all()), 'already deleted');
        $this->assertSame(1, World::restore($cities->first()));
        $this->assertSame(1, World::restore([$cities->last()->id]));
        $this->assertSame(0, World::restore($cities->all()), 'already restored');
    }

    public function test_seed_command_exposes_overwrite_option()
    {
        $definition = $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->all()['world:seed']->getDefinition();

        $this->assertTrue($definition->hasOption('overwrite'));
    }
}
