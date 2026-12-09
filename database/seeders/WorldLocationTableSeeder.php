<?php

namespace TheCoder\World\Seeders;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use TheCoder\World\Facades\World;
use TheCoder\World\Spatial\MultiPolygon;
use TheCoder\World\Spatial\Point;
use TheCoder\World\Spatial\Polygon;
use Illuminate\Database\Seeder;

class WorldLocationTableSeeder extends Seeder
{
    private string $tableName;

    // Max distance (km) between a dr5hn city and a same-named GeoNames city
    // for them to count as the same place. dr5hn coordinates are sometimes
    // tens of km off (e.g. Dhaka, Ankara), so this can't be too tight.
    private const GEONAMES_MATCH_MAX_KM = 50;

    // Same for provinces/regions: their "center" in both sources is a rough
    // centroid, so allow a wider gap.
    private const GEONAMES_ADMIN_MATCH_MAX_KM = 150;

    // Generic words stripped from province names before matching, so that
    // e.g. dr5hn "Tehran" matches GeoNames "Tehran Province".
    private const ADMIN_NAME_NOISE = '/\b(province|provincia|provincie|region|regione|state|county|oblast|prefecture|governorate|department|departement|district|ostan-e|ostan|il|land|metropolitan city of|citta metropolitana di|of|di|de|del|della)\b/';

    private const CITY_UPDATE_COLUMNS = ['continent_id', 'country_id', 'region_id', 'province_id', 'english_name', 'native_name', 'timezone', 'center', 'is_capital', 'population'];

    // Columns that make up seed_hash. Only columns the seeder owns: not
    // priority, is_province_capital or area, so editing those doesn't
    // count as an edit. Bump SEED_HASH_VERSION when this list changes.
    private const HASHED_COLUMNS = ['continent_id', 'country_id', 'region_id', 'province_id', 'iso_code', 'type', 'english_name', 'native_name', 'timezone', 'is_capital', 'population', 'center'];
    private const SEED_HASH_VERSION = 'v1';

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
        $extra    = (bool) config('world.extra', false);
        $geoNames = $this->loadGeoNames($data, $extra);

        $continentIdMap = $this->seedContinents($data);
        $countryIdMap   = $this->seedCountries($data, $continentIdMap, $geoNames, $extra);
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

        $this->writeRecords($records, ['iso_code', 'english_name', 'native_name']);

        return DB::table($this->tableName)
            ->where('type', 'continent')
            ->whereNotNull('source_id')
            ->pluck('id', 'source_id')
            ->toArray();
    }

    private function seedCountries(array $data, array $continentIdMap, array $geoNames, bool $extra): array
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
                'population'   => $geoNames['countries'][$country->iso2]
                    ?? (!empty($country->population) ? (int) $country->population : null),
                'center'       => $this->makePoint($country->latitude ?? null, $country->longitude ?? null),
                'area'         => $geoNames['shapes'][$country->iso2] ?? null,
                'priority'     => 0,
            ];
        }

        // Area only comes from the extra data and is fill-only: it never
        // replaces an existing area (yours, or from an earlier run) unless
        // overwrite is on. A normal seed doesn't touch it at all.
        $this->writeRecords(
            $records,
            ['continent_id', 'iso_code', 'english_name', 'native_name', 'timezone', 'population', 'center'],
            $extra ? ['area'] : []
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
        $localPath = self::statesDataPath();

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
                        'population'   => $this->findAdminPopulation($geoNames, $country->iso2, $state, 'ADM1'),
                        'center'       => $this->makePoint($state->latitude ?? null, $state->longitude ?? null),
                        'area'         => null,
                        'priority'     => 0,
                    ];
                }

                $this->writeRecords(
                    $regionRecords,
                    ['continent_id', 'country_id', 'type', 'english_name', 'native_name', 'timezone', 'population', 'center']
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
                    // Provinces under a region (e.g. Italy) are GeoNames' second level.
                    'population'   => $this->findAdminPopulation($geoNames, $country->iso2, $state, $regionId !== null ? 'ADM2' : 'ADM1'),
                    'center'       => $this->makePoint($state->latitude ?? null, $state->longitude ?? null),
                    'area'         => null,
                    'priority'     => 0,
                ];
            }

            $this->writeRecords(
                $provinceRecords,
                ['continent_id', 'country_id', 'region_id', 'type', 'english_name', 'native_name', 'timezone', 'population', 'center']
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
                        $this->writeRecords($cityRecords, self::CITY_UPDATE_COLUMNS);
                        $cityRecords = [];
                    }
                }
            }

            if (!empty($cityRecords)) {
                $this->writeRecords($cityRecords, self::CITY_UPDATE_COLUMNS);
            }
        }
    }

    /**
     * Load GeoNames data used for population, capitals and country area.
     *
     * Default: cities15000 (cities only). With extra data: allCountries
     * (every populated place plus province rows), countryInfo (country
     * population) and country shapes (country area).
     * Only names that occur in the dr5hn data are indexed, to keep memory low.
     *
     * @return array{
     *     cities: array<int, array{0: float, 1: float, 2: int}>,
     *     index: array<string, array<string, int[]>>,
     *     capitals: array<string, array<int, true>>,
     *     admins: array<string, array<string, array<int, array{0: string, 1: float, 2: float, 3: int}>>>,
     *     countries: array<string, int>,
     *     shapes: array<string, MultiPolygon>
     * }
     *   cities: geonameid => [lat, lng, population]; index: countryIso2 => normalized name => geonameids;
     *   capitals: countryIso2 => geonameid => true (feature code PPLC);
     *   admins: countryIso2 => normalized name => [[level, lat, lng, population], ...];
     *   countries: countryIso2 => population; shapes: countryIso2 => country outline
     */
    protected function loadGeoNames(array $data, bool $extra): array
    {
        $wantedCityNames  = [];
        $wantedAdminNames = [];
        foreach ($data as $country) {
            foreach ($country->states ?? [] as $state) {
                $wantedAdminNames[$country->iso2][$this->normalizeAdminName($state->name)] = true;
                foreach ($state->cities as $city) {
                    $wantedCityNames[$country->iso2][$this->normalizeName($city->name)] = true;
                }
            }
        }

        $result = ['cities' => [], 'index' => [], 'capitals' => [], 'admins' => [], 'countries' => [], 'shapes' => []];

        if ($extra) {
            $handle = $this->openZippedGeoNamesFile(config('world.extra_data_url'));
            [$result['countries'], $countryGeonameIds] = $this->loadGeoNamesCountryInfo();
            $result['shapes'] = $this->loadGeoNamesCountryShapes($countryGeonameIds);
        } else {
            $handle = $this->openZippedGeoNamesFile(config('world.cities_population_data_url'));
        }

        // GeoNames columns: 0 geonameid, 1 name, 2 asciiname, 3 alternatenames,
        // 4 latitude, 5 longitude, 6 feature class, 7 feature code,
        // 8 country code, 14 population.
        while (($line = fgets($handle)) !== false) {
            // Cheap pre-filter: allCountries is mostly rivers, hills, etc.
            if (!str_contains($line, "\tP\t") && !str_contains($line, "\tADM")) {
                continue;
            }

            $cols = explode("\t", rtrim($line, "\r\n"));
            if (count($cols) < 15 || (int) $cols[14] <= 0) {
                continue;
            }

            $countryIso2 = $cols[8];
            $names       = array_merge([$cols[1], $cols[2]], $cols[3] === '' ? [] : explode(',', $cols[3]));

            if ($cols[6] === 'P') {
                $id      = (int) $cols[0];
                $indexed = false;
                foreach (array_unique(array_map([$this, 'normalizeName'], $names)) as $normalized) {
                    if (isset($wantedCityNames[$countryIso2][$normalized])) {
                        $result['index'][$countryIso2][$normalized][] = $id;
                        $indexed = true;
                    }
                }
                if ($indexed) {
                    $result['cities'][$id] = [(float) $cols[4], (float) $cols[5], (int) $cols[14]];
                    if ($cols[7] === 'PPLC') {
                        $result['capitals'][$countryIso2][$id] = true;
                    }
                }
            } elseif ($extra && $cols[6] === 'A' && ($cols[7] === 'ADM1' || $cols[7] === 'ADM2')) {
                $entry = [$cols[7], (float) $cols[4], (float) $cols[5], (int) $cols[14]];
                foreach (array_unique(array_map([$this, 'normalizeAdminName'], $names)) as $normalized) {
                    if (isset($wantedAdminNames[$countryIso2][$normalized])) {
                        $result['admins'][$countryIso2][$normalized][] = $entry;
                    }
                }
            }
        }
        fclose($handle);

        return $result;
    }

    /**
     * Open the .txt inside a GeoNames zip (e.g. cities15000.zip, allCountries.zip)
     * for streaming, downloading the zip first if there's no local copy.
     *
     * @return resource
     */
    private function openZippedGeoNamesFile(?string $url, ?string $entryName = null)
    {
        if (!$url) {
            throw new \RuntimeException('GeoNames data URL is not configured.');
        }
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is required to read: ' . $url);
        }

        $zipPath   = self::geoNamesLocalPath($url);
        $entryName ??= pathinfo($zipPath, PATHINFO_FILENAME) . '.txt';

        if (!file_exists($zipPath)) {
            $tmpPath = $zipPath . '.part';
            if (!copy($url, $tmpPath)) {
                @unlink($tmpPath);
                throw new \RuntimeException("Failed to download GeoNames data from: {$url}");
            }
            rename($tmpPath, $zipPath);
        }

        $handle = fopen('zip://' . $zipPath . '#' . $entryName, 'r');
        if ($handle === false) {
            throw new \RuntimeException("Failed to read {$entryName} from: {$zipPath}");
        }

        return $handle;
    }

    /**
     * Where a GeoNames download is cached locally.
     */
    public static function geoNamesLocalPath(string $url): string
    {
        return __DIR__ . '/' . basename(parse_url($url, PHP_URL_PATH));
    }

    public static function locationsDataPath(): string
    {
        return __DIR__ . '/countries+states+cities.json';
    }

    public static function statesDataPath(): string
    {
        return __DIR__ . '/states.json';
    }

    /**
     * Every locally cached download the seeder uses. The extra-data files
     * (~400 MB) are only included when that mode is in use.
     *
     * @return string[]
     */
    public static function cachedDataPaths(bool $extra = false): array
    {
        $paths = [
            self::locationsDataPath(),
            self::statesDataPath(),
            self::geoNamesLocalPath(config('world.cities_population_data_url')),
        ];

        if ($extra) {
            $paths[] = self::geoNamesLocalPath(config('world.extra_data_url'));
            $paths[] = self::geoNamesLocalPath(config('world.country_info_data_url'));
            $paths[] = self::geoNamesLocalPath(config('world.country_shapes_data_url'));
        }

        return $paths;
    }

    /**
     * @return array{0: array<string, int>, 1: array<int, string>}
     *         [countryIso2 => population, geonameid => countryIso2]
     */
    private function loadGeoNamesCountryInfo(): array
    {
        $url = config('world.country_info_data_url');
        if (!$url) {
            throw new \RuntimeException('world.country_info_data_url is not configured.');
        }

        $localPath = self::geoNamesLocalPath($url);
        if (!file_exists($localPath) && !copy($url, $localPath)) {
            throw new \RuntimeException("Failed to download country info from: {$url}");
        }

        // Columns: 0 ISO (2-letter), 7 population, 16 geonameid.
        // Lines starting with # are comments.
        $populations = [];
        $geonameIds  = [];
        foreach (file($localPath, FILE_IGNORE_NEW_LINES) as $line) {
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $cols = explode("\t", $line);
            if (count($cols) > 7 && (int) $cols[7] > 0) {
                $populations[$cols[0]] = (int) $cols[7];
            }
            if (count($cols) > 16 && (int) $cols[16] > 0) {
                $geonameIds[(int) $cols[16]] = $cols[0];
            }
        }

        return [$populations, $geonameIds];
    }

    /**
     * Country outlines from GeoNames' simplified shapes file (GeoJSON,
     * coordinates rounded to 3 decimals). Only outer rings are kept: the
     * package's spatial classes have no notion of holes.
     *
     * @param array<int, string> $countryGeonameIds geonameid => countryIso2
     * @return array<string, MultiPolygon> countryIso2 => outline
     */
    private function loadGeoNamesCountryShapes(array $countryGeonameIds): array
    {
        $url = config('world.country_shapes_data_url');
        if (!$url) {
            throw new \RuntimeException('world.country_shapes_data_url is not configured.');
        }

        $handle = $this->openZippedGeoNamesFile($url, pathinfo(basename(parse_url($url, PHP_URL_PATH)), PATHINFO_FILENAME));
        $json   = stream_get_contents($handle);
        fclose($handle);

        $collection = json_decode($json);
        if (!isset($collection->features)) {
            throw new \RuntimeException("Invalid GeoJSON in: {$url}");
        }

        $shapes = [];
        foreach ($collection->features as $feature) {
            $countryIso2 = $countryGeonameIds[(int) ($feature->properties->geoNameId ?? 0)] ?? null;
            $geometry    = $feature->geometry ?? null;
            if ($countryIso2 === null || $geometry === null) {
                continue;
            }

            $polygons = match ($geometry->type) {
                'Polygon'      => [$geometry->coordinates],
                'MultiPolygon' => $geometry->coordinates,
                default        => [],
            };

            $multiPolygon = new MultiPolygon();
            foreach ($polygons as $rings) {
                $outerRing = $rings[0] ?? [];
                // GeoJSON rings repeat the first point at the end; Polygon closes itself.
                array_pop($outerRing);
                if (count($outerRing) < 3) {
                    continue;
                }

                $polygon = new Polygon();
                foreach ($outerRing as [$longitude, $latitude]) {
                    // The package stores points as "latitude longitude".
                    $polygon->addPoint(new Point($latitude, $longitude));
                }
                $multiPolygon->addPolygon($polygon);
            }

            if ($multiPolygon->polygons !== []) {
                $shapes[$countryIso2] = $multiPolygon;
            }
        }

        return $shapes;
    }

    /**
     * Population of a dr5hn state from the same-named GeoNames ADM1/ADM2 row
     * in the same country (only loaded with extra data). Only rows of
     * the given level count, so a province never picks up a same-named county.
     */
    private function findAdminPopulation(array $geoNames, ?string $countryIso2, object $state, string $level): ?int
    {
        $candidates = $geoNames['admins'][$countryIso2][$this->normalizeAdminName($state->name)] ?? [];
        $candidates = array_filter($candidates, fn(array $c) => $c[0] === $level);
        if ($candidates === []) {
            return null;
        }

        if (!is_numeric($state->latitude ?? null) || !is_numeric($state->longitude ?? null)) {
            return max(array_column($candidates, 3));
        }

        $best = null;
        foreach ($candidates as [, $lat, $lng, $population]) {
            $distance = $this->distanceKm((float) $state->latitude, (float) $state->longitude, $lat, $lng);
            if ($distance <= self::GEONAMES_ADMIN_MATCH_MAX_KM && ($best === null || $distance < $best[0])) {
                $best = [$distance, $population];
            }
        }

        return $best[1] ?? null;
    }

    private function normalizeAdminName(string $name): string
    {
        $name = preg_replace(self::ADMIN_NAME_NOISE, ' ', $this->normalizeName($name));
        $name = preg_replace('/[^a-z0-9]+/', ' ', $name);

        return trim(preg_replace('/\s+/', ' ', $name));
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

    private function makePoint($latitude, $longitude): ?Point
    {
        if (!is_numeric($latitude) || !is_numeric($longitude)) {
            return null;
        }
        return new Point((float) $latitude, (float) $longitude);
    }

    /**
     * Insert new rows and update existing ones, respecting user changes:
     * - soft-deleted rows (deleted_at set) are never touched;
     * - edited rows (current values no longer match seed_hash) only get
     *   their empty (null) columns filled, unless overwrite is enabled;
     * - everything else is updated and gets a fresh seed_hash.
     * Fill-only columns are only written when empty (or with overwrite),
     * whether or not the row was edited. They aren't part of seed_hash.
     *
     * @param array<int, array<string, mixed>> $records 'center' as Point|null, 'area' as MultiPolygon|null
     */
    private function writeRecords(array $records, array $updateColumns, array $fillOnlyColumns = []): void
    {
        $hashedColumns = array_values(array_intersect(self::HASHED_COLUMNS, $updateColumns));
        $overwrite     = (bool) config('world.overwrite', false);

        foreach (array_chunk($records, 500) as $chunk) {
            $existing = DB::table($this->tableName)
                ->whereIn('source_id', array_column($chunk, 'source_id'))
                ->get(array_unique(array_merge(['id', 'source_id', 'seed_hash', 'deleted_at'], $updateColumns, $fillOnlyColumns)))
                ->keyBy('source_id');

            $upserts = [];
            foreach ($chunk as $record) {
                $record['seed_hash'] = $this->seedHash($record, $hashedColumns);
                $row = $existing[$record['source_id']] ?? null;

                if ($row !== null && $row->deleted_at !== null) {
                    continue;
                }

                // Rows seeded before seed_hash existed have no hash: treat as unedited.
                $edited = $row !== null
                    && !$overwrite
                    && $row->seed_hash !== null
                    && $row->seed_hash !== $this->seedHash((array) $row, $hashedColumns);

                if (!$edited) {
                    $upserts[] = $this->toDatabaseValues($record);
                }
                if ($row === null) {
                    continue;
                }

                // Edited rows: all columns are fill-only. Unedited rows: only the
                // fill-only ones (the upsert above skips them unless overwriting).
                $fillColumns = $edited ? array_merge($updateColumns, $fillOnlyColumns) : ($overwrite ? [] : $fillOnlyColumns);

                $fill = [];
                foreach ($fillColumns as $column) {
                    if ($row->{$column} === null && $record[$column] !== null) {
                        $fill[$column] = $record[$column];
                    }
                }
                if ($fill !== []) {
                    DB::table($this->tableName)->where('id', $row->id)->update($this->toDatabaseValues($fill));
                }
            }

            if ($upserts !== []) {
                $upsertColumns = $overwrite ? array_merge($updateColumns, $fillOnlyColumns) : $updateColumns;
                DB::table($this->tableName)->upsert($upserts, ['source_id'], array_merge($upsertColumns, ['seed_hash']));
            }
        }
    }

    /**
     * Hash of the given columns, normalized so that the values the seeder
     * writes and the values the database returns (e.g. "1" vs true, WKT vs
     * MySQL binary for center) hash the same.
     */
    private function seedHash(array $values, array $columns): string
    {
        $normalized = [];
        foreach ($columns as $column) {
            $normalized[$column] = $this->normalizeForHash($column, $values[$column] ?? null);
        }

        return self::SEED_HASH_VERSION . ':' . sha1(json_encode($normalized));
    }

    private function normalizeForHash(string $column, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($column) {
            'center'     => $this->normalizePointForHash($value),
            'is_capital' => (bool) $value,
            'continent_id', 'country_id', 'region_id', 'province_id', 'population' => (int) $value,
            default      => (string) $value,
        };
    }

    private function normalizePointForHash(mixed $value): ?string
    {
        if (!$value instanceof Point) {
            $value = stripos((string) $value, 'point') === 0
                ? (new Point())->parse($value)
                : (new Point())->parseBinary($value);
        }

        return $value->isEmpty() ? null : sprintf('%.7F %.7F', $value->getLatitude(), $value->getLongitude());
    }

    /**
     * Convert spatial objects to what the database driver stores.
     */
    private function toDatabaseValues(array $values): array
    {
        $plainText = in_array(DB::connection()->getDriverName(), ['pgsql', 'sqlite']);

        foreach (['center', 'area'] as $column) {
            if (!array_key_exists($column, $values) || $values[$column] === null) {
                continue;
            }
            /** @var Point|MultiPolygon $geometry */
            $geometry = $values[$column];
            if ($geometry instanceof Point && $geometry->isEmpty()) {
                $values[$column] = null;
                continue;
            }
            // SQLite and PostgreSQL store the spatial columns as plain WKT text.
            $values[$column] = $plainText ? $geometry->toWKT() : $geometry->getSqlFromText();
        }

        return $values;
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
        $localPath = self::locationsDataPath();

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
