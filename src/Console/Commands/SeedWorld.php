<?php

namespace TheCoder\World\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use TheCoder\World\Seeders\WorldLocationTableSeeder;

class SeedWorld extends Command
{
    protected $signature = 'world:seed
        {--fresh-data : Re-download the source data file even if a local copy exists}
        {--overwrite : Replace values you edited with the source data (deleted rows stay deleted)}
        {--backup : Copy the table to a backup table before seeding, without asking}
        {--no-backup : Seed without making a backup and without asking}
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

        if (!$this->backupIfNeeded()) {
            return self::FAILURE;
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

    /**
     * Re-seeding an existing table: warn, then offer to copy it to a backup
     * table. Returns false if seeding should stop.
     */
    private function backupIfNeeded(): bool
    {
        if ($this->option('backup') && $this->option('no-backup')) {
            $this->error('Use either --backup or --no-backup, not both.');
            return false;
        }

        $table = config('world.table_name');
        if (!Schema::hasTable($table) || !DB::table($table)->exists()) {
            return true; // First seed: nothing to lose.
        }

        $this->newLine();
        if (config('world.overwrite')) {
            $this->error(' WARNING: --overwrite replaces the values you edited in "' . $table . '" with the source data. ');
        } else {
            $this->error(' WARNING: re-seeding updates the existing rows in "' . $table . '". ');
        }
        $this->error(' Make a backup of the table before continuing. ');
        $this->newLine();

        if ($this->option('no-backup')) {
            return true;
        }

        if (!$this->option('backup')) {
            if (!$this->input->isInteractive()) {
                $this->warn('No backup made. Pass --backup to make one in non-interactive runs.');
                return true;
            }
            if (!$this->confirm('Create a backup table first?', true)) {
                return true;
            }
        }

        try {
            $backupTable = $this->createBackupTable($table);
        } catch (\Throwable $e) {
            $this->error('Backup failed, nothing was seeded: ' . $e->getMessage());
            return false;
        }

        $this->info("Backup created: {$backupTable} (" . DB::table($backupTable)->count() . ' rows).');
        $this->line("Drop it when you no longer need it: DROP TABLE {$backupTable};");

        return true;
    }

    /**
     * Copy the table (data only, no indexes) to "<table>_backup_<date>".
     * Plain SQL, so it works the same on MySQL, PostgreSQL and SQLite.
     */
    private function createBackupTable(string $table): string
    {
        $backupTable = $table . '_backup_' . date('Ymd_His');
        for ($i = 2; Schema::hasTable($backupTable); $i++) {
            $backupTable = $table . '_backup_' . date('Ymd_His') . '_' . $i;
        }

        $grammar = DB::connection()->getQueryGrammar();
        DB::statement(sprintf(
            'CREATE TABLE %s AS SELECT * FROM %s',
            $grammar->wrapTable($backupTable),
            $grammar->wrapTable($table)
        ));

        return $backupTable;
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
