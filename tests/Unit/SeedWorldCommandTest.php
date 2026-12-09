<?php

namespace TheCoder\World\Tests\Unit;

use Illuminate\Support\Facades\DB;
use TheCoder\World\Tests\TestCase;

class SeedWorldCommandTest extends TestCase
{
    public function test_seed_command_succeeds_and_reports_progress()
    {
        $this->artisan('world:seed')
            ->expectsOutputToContain('Seeding World data')
            ->expectsOutputToContain('World data seeded successfully')
            ->assertExitCode(0);
    }

    public function test_seed_command_is_idempotent()
    {
        $before = DB::table(config('world.table_name'))->count();

        $this->artisan('world:seed')->assertExitCode(0);

        $this->assertSame($before, DB::table(config('world.table_name'))->count());
    }

    public function test_seed_command_exposes_fresh_data_option()
    {
        $definition = $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->all()['world:seed']->getDefinition();

        $this->assertTrue($definition->hasOption('fresh-data'));
    }

    public function test_seed_command_exposes_full_population_option()
    {
        $definition = $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->all()['world:seed']->getDefinition();

        $this->assertTrue($definition->hasOption('full-population'));
    }

    public function test_full_population_asks_for_confirmation_and_can_be_cancelled()
    {
        config(['world.full_population_data_url' => 'https://download.geonames.org/export/dump/not-downloaded-yet.zip']);

        $this->artisan('world:seed', ['--full-population' => true])
            ->expectsOutputToContain('400 MB')
            ->expectsConfirmation('Continue with the download?', 'no')
            ->expectsOutputToContain('Cancelled')
            ->assertExitCode(1);
    }

    public function test_fresh_data_re_downloads_the_seeders_cached_files()
    {
        $paths = \TheCoder\World\Seeders\WorldLocationTableSeeder::cachedDataPaths();
        foreach ($paths as $path) {
            $this->assertFileExists($path);
            touch($path, time() - 3600);
        }
        clearstatcache();

        $this->artisan('world:seed', ['--fresh-data' => true])
            ->expectsOutputToContain('Downloading data from')
            ->assertExitCode(0);

        clearstatcache();
        foreach ($paths as $path) {
            $this->assertFileExists($path);
            $this->assertGreaterThan(time() - 600, filemtime($path), basename($path) . ' was not re-downloaded');
        }
    }

    public function test_cached_data_paths_only_include_full_population_files_when_asked()
    {
        $allCountries = \TheCoder\World\Seeders\WorldLocationTableSeeder::geoNamesLocalPath(config('world.full_population_data_url'));

        $this->assertNotContains($allCountries, \TheCoder\World\Seeders\WorldLocationTableSeeder::cachedDataPaths());
        $this->assertContains($allCountries, \TheCoder\World\Seeders\WorldLocationTableSeeder::cachedDataPaths(true));
    }

    public function test_cancelling_full_population_with_fresh_data_keeps_the_cache()
    {
        $paths = \TheCoder\World\Seeders\WorldLocationTableSeeder::cachedDataPaths();

        $this->artisan('world:seed', ['--full-population' => true, '--fresh-data' => true])
            ->expectsConfirmation('Continue with the download?', 'no')
            ->assertExitCode(1);

        foreach ($paths as $path) {
            $this->assertFileExists($path);
        }
    }
}
