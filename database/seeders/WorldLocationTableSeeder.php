<?php

namespace TheCoder\World\Seeders;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use TheCoder\World\Facades\World;
use TheCoder\World\Spatial\Point;
use Illuminate\Database\Seeder;

class WorldLocationTableSeeder extends Seeder
{
    private string $tableName;

    // Max distance (km) between a dr5hn city and a same-named GeoNames city
    // for them to count as the same place. dr5hn coordinates are sometimes
    // tens of km off (e.g. Dhaka, Ankara), so this can't be too tight.
    private const GEONAMES_MATCH_MAX_KM = 50;

    // Maps dr5hn region/subregion to our continent ISO codes and names.
    private const CONTINENT_MAP = [
        'Africa'  => ['iso_code' => 'AF', 'name' => 'Africa'],
        'Asia'    => ['iso_code' => 'AS', 'name' => 'Asia'],
        'Europe'  => ['iso_code' => 'EU', 'name' => 'Europe'],
        'Oceania' => ['iso_code' => 'OC', 'name' => 'Oceania'],
        'Polar'   => ['iso_code' => 'AN', 'name' => 'Antarctica'],
        'NA'      => ['iso_code' => 'NA', 'name' => 'North America'],
        'SA'      => ['iso_code' => 'SA', 'name' => 'South America'],
    ];

    public function run(): void
    {
        $this->tableName = config('world.table_name');

        $data = $this->loadData();
        [$stateMetadata, $regionStateIds] = $this->loadStatesMetadata();
        $geoNames = $this->loadGeoNamesCities();

        $continentIdMap = $this->seedContinents($data);
        $countryIdMap   = $this->seedCountries($data, $continentIdMap);
        $this->seedProvincesAndCities($data, $continentIdMap, $countryIdMap, $stateMetadata, $regionStateIds, $geoNames);

        World::clearCache();
    }

    private function seedContinents(array $data): array
    {
        $records = [];
        $seen    = [];

        foreach ($data as $country) {
            $sourceId = $this->continentSourceId($country);
            if (isset($seen[$sourceId])) {
                continue;
            }
            $seen[$sourceId] = true;

            $key  = $this->continentKey($country);
            $info = self::CONTINENT_MAP[$key] ?? ['iso_code' => 'XX', 'name' => (string) $country->region];

            $records[] = [
                'source_id'    => $sourceId,
                'continent_id' => null,
                'country_id'   => null,
                'region_id'    => null,
                'province_id'  => null,
                'iso_code'     => $info['iso_code'],
                'type'         => 'continent',
                'english_name' => $info['name'],
                'native_name'  => $info['name'],
                'timezone'     => null,
                'is_capital'   => false,
                'population'   => null,
                'center'       => null,
                'area'         => null,
                'priority'     => 0,
            ];
        }

        DB::table($this->tableName)->upsert(
            $records,
            ['source_id'],
            ['iso_code', 'english_name', 'native_name']
        );

        return DB::table($this->tableName)
            ->where('type', 'continent')
            ->whereNotNull('source_id')
            ->pluck('id', 'source_id')
            ->toArray();
    }

    private function seedCountries(array $data, array $continentIdMap): array
    {
        $records = [];

        foreach ($data as $country) {
            $continentId = $continentIdMap[$this->continentSourceId($country)] ?? null;
            $timezone    = $country->timezones[0]->zoneName ?? null;

            $records[] = [
                'source_id'    => 'country:' . $country->iso2,
                'continent_id' => $continentId,
                'country_id'   => null,
                'region_id'    => null,
                'province_id'  => null,
                'iso_code'     => $country->iso3 ?? $country->iso2,
                'type'         => 'country',
                'english_name' => $country->name,
                'native_name'  => $country->native ?? $country->name,
                'timezone'     => $timezone,
                'is_capital'   => false,
                'population'   => !empty($country->population) ? (int) $country->population : null,
                'center'       => $this->makePoint($country->latitude ?? null, $country->longitude ?? null),
                'area'         => null,
                'priority'     => 0,
            ];
        }

        DB::table($this->tableName)->upsert(
            $records,
            ['source_id'],
            ['continent_id', 'iso_code', 'english_name', 'native_name', 'timezone', 'population', 'center']
        );

        return DB::table($this->tableName)
            ->where('type', 'country')
            ->whereNotNull('source_id')
            ->pluck('id', 'source_id')
            ->toArray();
    }

    /**
     * Some countries (e.g. Italy, Brazil, France, Ecuador) have a two-tier
     * subdivision: a top-level "region" containing several "provinces".
     * dr5hn's bundled countries+states+cities.json flattens both tiers into
     * a single "states" list, so we cross-reference dr5hn's separate
     * states.json (which carries level/parent_id) to recover the split.
     *
     * @return array{0: array<int, object>, 1: array<int, true>} [stateId => metadata, regionStateId => true]
     */
    private function loadStatesMetadata(): array
    {
        $localPath = __DIR__ . '/states.json';

        if (!file_exists($localPath)) {
            $url = config('world.states_data_url');
            if (!$url) {
                throw new \RuntimeException('world.states_data_url is not configured.');
            }
            if (!copy($url, $localPath)) {
                throw new \RuntimeException("Failed to download states metadata from: {$url}");
            }
        }

        $states = json_decode(file_get_contents($localPath));

        $metadata = [];
        $childrenOf = [];
        foreach ($states as $state) {
            $metadata[$state->id] = $state;
            if (!empty($state->parent_id)) {
                $childrenOf[(int) $state->parent_id] = true;
            }
        }

        $regionStateIds = [];
        foreach ($metadata as $id => $state) {
            if (($state->level ?? null) === '1' && isset($childrenOf[$id])) {
                $regionStateIds[$id] = true;
            }
        }

        return [$metadata, $regionStateIds];
    }

    private function seedProvincesAndCities(array $data, array $continentIdMap, array $countryIdMap, array $stateMetadata, array $regionStateIds, array $geoNames): void
    {
        foreach ($data as $country) {
            if (empty($country->states)) {
                continue;
            }

            $continentId = $continentIdMap[$this->continentSourceId($country)] ?? null;
            $countryId   = $countryIdMap['country:' . $country->iso2] ?? null;
            $timezone    = $country->timezones[0]->zoneName ?? null;

            $regionStates = [];
            $provinceStates = [];
            foreach ($country->states as $state) {
                if (isset($regionStateIds[$state->id])) {
                    $regionStates[] = $state;
                } else {
                    $provinceStates[] = $state;
                }
            }

            $regionIdMap = [];
            if (!empty($regionStates)) {
                $regionRecords = [];
                foreach ($regionStates as $state) {
                    $regionRecords[] = [
                        'source_id'    => 'state:' . $state->id,
                        'continent_id' => $continentId,
                        'country_id'   => $countryId,
                        'region_id'    => null,
                        'province_id'  => null,
                        'iso_code'     => null,
                        'type'         => 'region',
                        'english_name' => $state->name,
                        'native_name'  => $state->name,
                        'timezone'     => $timezone,
                        'is_capital'   => false,
                        'population'   => null,
                        'center'       => $this->makePoint($state->latitude ?? null, $state->longitude ?? null),
                        'area'         => null,
                        'priority'     => 0,
                    ];
                }

                DB::table($this->tableName)->upsert(
                    $regionRecords,
                    ['source_id'],
                    ['continent_id', 'country_id', 'type', 'english_name', 'native_name', 'timezone', 'center']
                );

                $regionSourceIds = array_column($regionRecords, 'source_id');
                $regionIdMap = DB::table($this->tableName)
                    ->whereIn('source_id', $regionSourceIds)
                    ->pluck('id', 'source_id')
                    ->toArray();
            }

            $provinceRecords = [];
            $stateRegionId = [];
            foreach ($provinceStates as $state) {
                $parentId = $stateMetadata[$state->id]->parent_id ?? null;
                $regionId = $parentId !== null ? ($regionIdMap['state:' . $parentId] ?? null) : null;
                $stateRegionId[$state->id] = $regionId;

                $provinceRecords[] = [
                    'source_id'    => 'state:' . $state->id,
                    'continent_id' => $continentId,
                    'country_id'   => $countryId,
                    'region_id'    => $regionId,
                    'province_id'  => null,
                    'iso_code'     => null,
                    'type'         => 'province',
                    'english_name' => $state->name,
                    'native_name'  => $state->name,
                    'timezone'     => $timezone,
                    'is_capital'   => false,
                    'population'   => null,
                    'center'       => $this->makePoint($state->latitude ?? null, $state->longitude ?? null),
                    'area'         => null,
                    'priority'     => 0,
                ];
            }

            DB::table($this->tableName)->upsert(
                $provinceRecords,
                ['source_id'],
                ['continent_id', 'country_id', 'region_id', 'type', 'english_name', 'native_name', 'timezone', 'center']
            );

            $provinceSourceIds = array_column($provinceRecords, 'source_id');
            $provinceIdMap = DB::table($this->tableName)
                ->whereIn('source_id', $provinceSourceIds)
                ->pluck('id', 'source_id')
                ->toArray();

            // Cities are normally nested under province-level states, but a
            // handful of countries (e.g. Belgium, Greece, Morocco, Spain)
            // also attach cities directly to a region-level state, even
            // though that same state has province children. Cover both.
            $geoNamesMatches = [];
            foreach ($country->states as $state) {
                foreach ($state->cities as $city) {
                    $geoNamesMatches[$city->id] = $this->findGeoNamesMatch($geoNames, $country->iso2, $city);
                }
            }
            $capitalCityIds = $this->resolveCapitalCityIds($country, $geoNames, $geoNamesMatches);

            $cityRecords = [];
            foreach ($country->states as $state) {
                if (isset($regionStateIds[$state->id])) {
                    $provinceId = null;
                    $regionId   = $regionIdMap['state:' . $state->id] ?? null;
                } else {
                    $provinceId = $provinceIdMap['state:' . $state->id] ?? null;
                    $regionId   = $stateRegionId[$state->id] ?? null;
                }

                foreach ($state->cities as $city) {
                    $cityRecords[] = [
                        'source_id'    => 'city:' . $city->id,
                        'continent_id' => $continentId,
                        'country_id'   => $countryId,
                        'region_id'    => $regionId,
                        'province_id'  => $provinceId,
                        'iso_code'     => null,
                        'type'         => 'city',
                        'english_name' => $city->name,
                        'native_name'  => $city->name,
                        'timezone'     => $timezone,
                        'is_capital'   => isset($capitalCityIds[$city->id]),
                        'population'   => $geoNamesMatches[$city->id]['population'] ?? null,
                        'center'       => $this->makePoint($city->latitude ?? null, $city->longitude ?? null),
                        'area'         => null,
                        'priority'     => 0,
                    ];

                    if (count($cityRecords) >= 500) {
                        DB::table($this->tableName)->upsert(
                            $cityRecords,
                            ['source_id'],
                            ['continent_id', 'country_id', 'region_id', 'province_id', 'english_name', 'native_name', 'timezone', 'center', 'is_capital', 'population']
                        );
                        $cityRecords = [];
                    }
                }
            }

            if (!empty($cityRecords)) {
                DB::table($this->tableName)->upsert(
                    $cityRecords,
                    ['source_id'],
                    ['continent_id', 'country_id', 'region_id', 'province_id', 'english_name', 'native_name', 'timezone', 'center', 'is_capital', 'population']
                );
            }
        }
    }

    /**
     * Load GeoNames cities (cities15000 by default) as a lookup for city
     * population and national capitals.
     *
     * @return array{cities: array<int, array{0: float, 1: float, 2: int}>, index: array<string, array<string, int[]>>, capitals: array<string, array<int, true>>}
     *         cities: geonameid => [lat, lng, population]; index: countryIso2 => normalized name => geonameids;
     *         capitals: countryIso2 => geonameid => true (feature code PPLC)
     */
    protected function loadGeoNamesCities(): array
    {
        $url = config('world.cities_population_data_url');
        if (!$url) {
            throw new \RuntimeException('world.cities_population_data_url is not configured.');
        }

        $name      = pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_FILENAME);
        $localPath = __DIR__ . '/' . $name . '.txt';

        if (!file_exists($localPath)) {
            $this->downloadAndExtractZip($url, $name . '.txt', $localPath);
        }

        $cities   = [];
        $index    = [];
        $capitals = [];

        $handle = fopen($localPath, 'r');
        if ($handle === false) {
            throw new \RuntimeException("Failed to open: {$localPath}");
        }

        // GeoNames columns: 0 geonameid, 1 name, 2 asciiname, 3 alternatenames,
        // 4 latitude, 5 longitude, 7 feature code, 8 country code, 14 population.
        while (($line = fgets($handle)) !== false) {
            $cols = explode("\t", rtrim($line, "\r\n"));
            if (count($cols) < 15 || (int) $cols[14] <= 0) {
                continue;
            }

            $id          = (int) $cols[0];
            $cities[$id] = [(float) $cols[4], (float) $cols[5], (int) $cols[14]];

            if ($cols[7] === 'PPLC') {
                $capitals[$cols[8]][$id] = true;
            }

            $names = array_merge([$cols[1], $cols[2]], $cols[3] === '' ? [] : explode(',', $cols[3]));
            foreach (array_unique(array_map([$this, 'normalizeName'], $names)) as $normalized) {
                if ($normalized !== '') {
                    $index[$cols[8]][$normalized][] = $id;
                }
            }
        }
        fclose($handle);

        return ['cities' => $cities, 'index' => $index, 'capitals' => $capitals];
    }

    private function downloadAndExtractZip(string $url, string $entryName, string $targetPath): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is required to extract: ' . $url);
        }

        $zipPath = $targetPath . '.zip';
        if (!copy($url, $zipPath)) {
            throw new \RuntimeException("Failed to download city population data from: {$url}");
        }

        try {
            $zip = new \ZipArchive();
            if ($zip->open($zipPath) !== true) {
                throw new \RuntimeException("Failed to open zip archive: {$zipPath}");
            }
            $contents = $zip->getFromName($entryName);
            $zip->close();

            if ($contents === false || file_put_contents($targetPath, $contents) === false) {
                throw new \RuntimeException("Failed to extract {$entryName} from: {$url}");
            }
        } finally {
            @unlink($zipPath);
        }
    }

    /**
     * Mark one city per country as the national capital: the city matched to
     * GeoNames' capital (PPLC), nearest one if several dr5hn cities match it.
     * When that finds nothing (the country has no PPLC in GeoNames, or no
     * city matched it) fall back to dr5hn's capital name.
     *
     * @return array<int, true> dr5hn city id => true
     */
    private function resolveCapitalCityIds(object $country, array $geoNames, array $geoNamesMatches): array
    {
        $geoNamesCapitals = $geoNames['capitals'][$country->iso2] ?? [];

        $bestCityId   = null;
        $bestDistance = null;
        foreach ($geoNamesMatches as $cityId => $match) {
            if ($match !== null && isset($geoNamesCapitals[$match['id']])
                && ($bestDistance === null || $match['distance'] < $bestDistance)) {
                $bestCityId   = $cityId;
                $bestDistance = $match['distance'];
            }
        }

        if ($bestCityId !== null) {
            return [$bestCityId => true];
        }

        $capital = $country->capital ?? null;
        $ids     = [];
        if ($capital !== null && $capital !== '') {
            foreach ($country->states as $state) {
                foreach ($state->cities as $city) {
                    if ($city->name === $capital) {
                        $ids[$city->id] = true;
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * Match a dr5hn city to the nearest same-named GeoNames city in the same
     * country within GEONAMES_MATCH_MAX_KM.
     *
     * @return array{id: int, distance: float, population: int}|null
     */
    private function findGeoNamesMatch(array $geoNames, ?string $countryIso2, object $city): ?array
    {
        $candidates = $geoNames['index'][$countryIso2][$this->normalizeName($city->name)] ?? null;
        if ($candidates === null || !is_numeric($city->latitude ?? null) || !is_numeric($city->longitude ?? null)) {
            return null;
        }

        $lat = (float) $city->latitude;
        $lng = (float) $city->longitude;

        $best = null;
        foreach ($candidates as $id) {
            [$cLat, $cLng, $population] = $geoNames['cities'][$id];
            $distance = $this->distanceKm($lat, $lng, $cLat, $cLng);
            if ($distance <= self::GEONAMES_MATCH_MAX_KM && ($best === null || $distance < $best['distance'])) {
                $best = ['id' => $id, 'distance' => $distance, 'population' => $population];
            }
        }

        return $best;
    }

    private function normalizeName(string $name): string
    {
        return strtolower(trim(Str::ascii($name)));
    }

    // Equirectangular approximation: accurate enough at these short distances.
    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $x = deg2rad($lng2 - $lng1) * cos(deg2rad(($lat1 + $lat2) / 2));
        $y = deg2rad($lat2 - $lat1);

        return sqrt($x * $x + $y * $y) * 6371;
    }

    private function makePoint($latitude, $longitude)
    {
        if ($latitude === null || $latitude === '' || $longitude === null || $longitude === '') {
            return null;
        }
        $point = new Point((float) $latitude, (float) $longitude);
        if ($point->isEmpty()) {
            return null;
        }
        // SQLite and PostgreSQL store the spatial columns as plain WKT text.
        return in_array(DB::connection()->getDriverName(), ['pgsql', 'sqlite'])
            ? $point->toWKT()
            : $point->getSqlFromText();
    }

    private function continentKey(object $country): string
    {
        if (($country->region ?? '') === 'Americas') {
            return ($country->subregion ?? '') === 'South America' ? 'SA' : 'NA';
        }

        // A handful of uninhabited sub-Antarctic territories (e.g. Bouvet
        // Island, Heard Island and McDonald Islands) carry an empty region
        // in dr5hn's data rather than "Polar"; group them with Antarctica
        // instead of letting them create their own bogus continent.
        return $country->region ?: 'Polar';
    }

    private function continentSourceId(object $country): string
    {
        return 'continent:' . $this->continentKey($country);
    }

    protected function loadData(): array
    {
        $localPath = __DIR__ . '/countries+states+cities.json';

        if (!file_exists($localPath)) {
            $url = config('world.data_url');
            if (!$url) {
                throw new \RuntimeException('world.data_url is not configured.');
            }
            if (!copy($url, $localPath)) {
                throw new \RuntimeException("Failed to download locations data from: {$url}");
            }
        }

        return json_decode(file_get_contents($localPath));
    }
}
