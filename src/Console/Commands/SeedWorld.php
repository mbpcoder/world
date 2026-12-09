<?php

namespace TheCoder\World\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use TheCoder\World\Seeders\WorldLocationTableSeeder;

class SeedWorld extends Command
{
    protected $signature = 'world:seed
        {--fresh-data : Re-download the source data file even if a local copy exists}
        {--full-population : Download GeoNames allCountries (~400 MB) to fill population for many more cities, provinces and countries}';
    protected $description = 'Seed the World database';

    public function handle()
    {
        $this->info('Seeding World data...');

        $fullPopulation = $this->option('full-population') || config('world.full_population');

        // Ask before deleting anything, so cancelling leaves the cache intact.
        if ($fullPopulation) {
            if (!$this->confirmFullPopulationDownload($this->option('fresh-data'))) {
                $this->info('Cancelled.');
                return self::FAILURE;
            }
            config(['world.full_population' => true]);
        }

        // The seeder caches downloads next to itself (inside the package),
        // so ask it where they are rather than guessing a path.
        if ($this->option('fresh-data')) {
            foreach (WorldLocationTableSeeder::cachedDataPaths($fullPopulation) as $path) {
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

    private function confirmFullPopulationDownload(bool $freshData): bool
    {
        $url = config('world.full_population_data_url');
        if (!$freshData && file_exists(WorldLocationTableSeeder::geoNamesLocalPath($url))) {
            return true;
        }

        $this->warn('Full population mode downloads about 400 MB of data from ' . $url . '.');
        $this->warn('Many more cities get a population (not all: small villages often have none),');
        $this->warn('and provinces, regions and countries get their population from GeoNames.');

        // Non-interactive runs (e.g. --no-interaction in CI) passed the option explicitly.
        if (!$this->input->isInteractive()) {
            return true;
        }

        return $this->confirm('Continue with the download?', false);
    }
}
