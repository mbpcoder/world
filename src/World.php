<?php

namespace TheCoder\World;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use TheCoder\World\Repositories\CityRepository;
use TheCoder\World\Repositories\ContinentRepository;
use TheCoder\World\Repositories\CountryRepository;
use TheCoder\World\Repositories\LocationRepository;
use TheCoder\World\Repositories\ProvinceRepository;
use TheCoder\World\Repositories\RegionRepository;
use TheCoder\World\Repositories\Repository;
use TheCoder\World\Repositories\RepositoryFactory;

class World extends Repository
{

    protected LocationType|null $locationType = null;

    public function continents(int|string|null $continent = null): ContinentRepository
    {
        $continentRepository = $this->repositoryFactory->getContinentRepository();
        $continentRepository->setContinent($continent);
        return $continentRepository;
    }

    public function countries(int|string|null $country = null): CountryRepository
    {
        $countryRepository = $this->repositoryFactory->getCountryRepository();
        $countryRepository->setCountry($country);
        return $countryRepository;
    }

    public function regions(int|string|null $region = null): RegionRepository
    {
        $regionRepository = $this->repositoryFactory->getRegionRepository();
        $regionRepository->setRegion($region);
        return $regionRepository;
    }

    public function provinces(int|string|null $province = null): ProvinceRepository
    {
        $provinceRepository = $this->repositoryFactory->getProvinceRepository();
        $provinceRepository->setProvince($province);
        return $provinceRepository;
    }

    public function states(): ProvinceRepository
    {
        return $this->provinces();
    }

    public function cities(int|string|null $city = null): CityRepository
    {
        $cityRepository = $this->repositoryFactory->getCityRepository();
        $cityRepository->setCity($city);
        return $cityRepository;
    }

    public function provinceCapitals(): CityRepository
    {
        return $this->cities()->provinceCapitals();
    }

    /**
     * Soft-delete locations: they disappear from every query, and the seeder
     * won't bring them back. Children (e.g. a deleted province's cities) are
     * not deleted.
     *
     * @param Location|int|array<Location|int> $locations
     * @return int number of rows deleted
     */
    public function delete(Location|int|array $locations): int
    {
        $count = DB::table(config('world.table_name'))
            ->whereIn('id', $this->locationIds($locations))
            ->whereNull('deleted_at')
            ->update(['deleted_at' => \Illuminate\Support\Carbon::now()]);

        $this->clearCache();

        return $count;
    }

    /**
     * Undo delete(). Restored rows are updated again by the next seed.
     *
     * @param Location|int|array<Location|int> $locations
     * @return int number of rows restored
     */
    public function restore(Location|int|array $locations): int
    {
        $count = DB::table(config('world.table_name'))
            ->whereIn('id', $this->locationIds($locations))
            ->whereNotNull('deleted_at')
            ->update(['deleted_at' => null]);

        $this->clearCache();

        return $count;
    }

    /**
     * @param Location|int|array<Location|int> $locations
     * @return int[]
     */
    private function locationIds(Location|int|array $locations): array
    {
        return array_map(
            fn(Location|int $location) => $location instanceof Location ? $location->id : $location,
            is_array($locations) ? $locations : [$locations]
        );
    }

    public function clearCache(): void
    {
        if (config('world.cache.enabled')) {
            if (Cache::supportsTags()) {
                Cache::tags(config('world.cache.tag'))->flush();
            } else {
                Cache::flush();
            }
        }
    }
}
