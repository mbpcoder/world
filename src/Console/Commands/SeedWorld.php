<?php

namespace TheCoder\World\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use TheCoder\World\Seeders\WorldLocationTableSeeder;

class SeedWorld extends Command
{
    protected $signature = 'world:seed
        {--fresh-data : Re-download the source data file even if a local copy exists}
        {--overwrite : Replace values you edited with the source data (deleted rows stay deleted)}
        {--extra : Extra detailed data from GeoNames (~400 MB download): population for many more cities, provinces and countries, plus country area}';
    protected $description = 'Seed the World database';

    public function handle()
    {
        $this->info('Seeding World data...');

        $extra = $this->option('extra') || config('world.extra');

        // Ask before deleting anything, so cancelling leaves the cache intact.
        if ($extra) {
            if (!$this->confirmExtraDownload($this->option('fresh-data'))) {
                $this->info('Cancelled.');
                return self::FAILURE;
            }
            config(['world.extra' => true]);
        }

        if ($this->option('overwrite')) {
            config(['world.overwrite' => true]);
        }

        // The seeder caches downloads next to itself (inside the package),
        // so ask it where they are rather than guessing a path.
        if ($this->option('fresh-data')) {
            foreach (WorldLocationTableSeeder::cachedDataPaths($extra) as $path) {
                if (file_exists($path)) {
                    unlink($path);
                }
            }
        }

        if (!file_exists(WorldLocationTableSeeder::locationsDataPath())) {
            $this->info('Downloading data from ' . config('world.data_url') . ' ...');
        }
        if (!file_exists(WorldLocationTableSeeder::statesDataPath())) {
            $this->info('Downloading states metadata from ' . config('world.states_data_url') . ' ...');
        }

        Artisan::call('db:seed', [
            '--class' => WorldLocationTableSeeder::class,
            '--force' => true,
        ]);

        $this->info('World data seeded successfully!');

        return self::SUCCESS;
    }

    private function confirmExtraDownload(bool $freshData): bool
    {
        $url = config('world.extra_data_url');
        if (!$freshData && file_exists(WorldLocationTableSeeder::geoNamesLocalPath($url))) {
            return true;
        }

        $this->warn('Extra data mode downloads about 400 MB of data from ' . $url . '.');
        $this->warn('Many more cities get a population (not all: small villages often have none),');
        $this->warn('provinces, regions and countries get their population from GeoNames,');
        $this->warn('and countries get their area (simplified outline).');

        // Non-interactive runs (e.g. --no-interaction in CI) passed the option explicitly.
        if (!$this->input->isInteractive()) {
            return true;
        }

        return $this->confirm('Continue with the download?', false);
    }
}
