<?php

namespace TheCoder\World\Tests\Unit;

use Illuminate\Support\Facades\DB;
use TheCoder\World\Tests\TestCase;

class SeedWorldCommandTest extends TestCase
{
    public function test_seed_command_succeeds_and_reports_progress()
    {
        $this->artisan('world:seed', ['--no-backup' => true])
            ->expectsOutputToContain('Seeding World data')
            ->expectsOutputToContain('World data seeded successfully')
            ->assertExitCode(0);
    }

    public function test_seed_command_is_idempotent()
    {
        $before = DB::table(config('world.table_name'))->count();

        $this->artisan('world:seed', ['--no-backup' => true])->assertExitCode(0);

        $this->assertSame($before, DB::table(config('world.table_name'))->count());
    }

    public function test_seed_command_exposes_fresh_data_option()
    {
        $definition = $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->all()['world:seed']->getDefinition();

        $this->assertTrue($definition->hasOption('fresh-data'));
    }

    public function test_seed_command_exposes_extra_option()
    {
        $definition = $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->all()['world:seed']->getDefinition();

        $this->assertTrue($definition->hasOption('extra'));
    }

    public function test_extra_asks_for_confirmation_and_can_be_cancelled()
    {
        config(['world.extra_data_url' => 'https://download.geonames.org/export/dump/not-downloaded-yet.zip']);

        $this->artisan('world:seed', ['--extra' => true])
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

        $this->artisan('world:seed', ['--fresh-data' => true, '--no-backup' => true])
            ->expectsOutputToContain('Downloading data from')
            ->assertExitCode(0);

        clearstatcache();
        foreach ($paths as $path) {
            $this->assertFileExists($path);
            $this->assertGreaterThan(time() - 600, filemtime($path), basename($path) . ' was not re-downloaded');
        }
    }

    public function test_cached_data_paths_only_include_extra_files_when_asked()
    {
        $allCountries = \TheCoder\World\Seeders\WorldLocationTableSeeder::geoNamesLocalPath(config('world.extra_data_url'));

        $this->assertNotContains($allCountries, \TheCoder\World\Seeders\WorldLocationTableSeeder::cachedDataPaths());
        $this->assertContains($allCountries, \TheCoder\World\Seeders\WorldLocationTableSeeder::cachedDataPaths(true));
    }

    public function test_cancelling_extra_with_fresh_data_keeps_the_cache()
    {
        $paths = \TheCoder\World\Seeders\WorldLocationTableSeeder::cachedDataPaths();

        $this->artisan('world:seed', ['--extra' => true, '--fresh-data' => true])
            ->expectsConfirmation('Continue with the download?', 'no')
            ->assertExitCode(1);

        foreach ($paths as $path) {
            $this->assertFileExists($path);
        }
    }

    private function backupTables(): array
    {
        $prefix = config('world.table_name') . '_backup_';

        return array_values(array_filter(
            array_column(\Illuminate\Support\Facades\Schema::getTables(), 'name'),
            fn($name) => str_starts_with($name, $prefix)
        ));
    }

    private function dropBackupTables(): void
    {
        foreach ($this->backupTables() as $table) {
            \Illuminate\Support\Facades\Schema::drop($table);
        }
    }

    public function test_reseeding_warns_and_creates_a_backup_table_when_confirmed()
    {
        try {
            $this->artisan('world:seed')
                ->expectsOutputToContain('WARNING: re-seeding updates the existing rows')
                ->expectsOutputToContain('Make a backup of the table')
                ->expectsConfirmation('Create a backup table first?', 'yes')
                ->expectsOutputToContain('Backup created:')
                ->assertExitCode(0);

            $backups = $this->backupTables();
            $this->assertCount(1, $backups);
            $this->assertSame(DB::table(config('world.table_name'))->count(), DB::table($backups[0])->count());
        } finally {
            $this->dropBackupTables();
        }
    }

    public function test_declining_the_backup_still_seeds_without_one()
    {
        $this->artisan('world:seed')
            ->expectsConfirmation('Create a backup table first?', 'no')
            ->expectsOutputToContain('World data seeded successfully')
            ->assertExitCode(0);

        $this->assertSame([], $this->backupTables());
    }

    public function test_backup_option_creates_a_backup_without_asking()
    {
        try {
            $this->artisan('world:seed', ['--backup' => true])
                ->expectsOutputToContain('Backup created:')
                ->assertExitCode(0);

            $this->assertCount(1, $this->backupTables());
        } finally {
            $this->dropBackupTables();
        }
    }

    public function test_overwrite_shows_a_stronger_warning()
    {
        $this->artisan('world:seed', ['--overwrite' => true, '--no-backup' => true])
            ->expectsOutputToContain('--overwrite replaces the values you edited')
            ->assertExitCode(0);
    }

    public function test_backup_and_no_backup_together_fail()
    {
        $this->artisan('world:seed', ['--backup' => true, '--no-backup' => true])
            ->expectsOutputToContain('either --backup or --no-backup')
            ->assertExitCode(1);
    }
}
