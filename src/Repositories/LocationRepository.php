<?php

namespace TheCoder\World\Repositories;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use TheCoder\World\Location;
use TheCoder\World\LocationFactory;
use TheCoder\World\OrderColumn;
use TheCoder\World\OrderDirection;

trait LocationRepository
{
    protected Builder $query;

    // Number of wheres getNewQuery() adds itself (type, deleted_at).
    protected int $baseWhereCount = 0;

    protected function getNewQuery(): Builder
    {
        $this->query = DB::table(config('world.table_name'))->whereNull('deleted_at');
        if ($this->locationType !== null) {
            $this->query->where('type', $this->locationType->value);
        }
        $this->baseWhereCount = count($this->query->wheres);
        return $this->query;
    }

    protected function hasWhereConditions(): bool
    {
        return count($this->query->wheres) > $this->baseWhereCount;
    }

    protected function cachePut(string|null $cacheKey, mixed $data): void
    {
        $ttl = config('world.cache.ttl');
        $tag = config('world.cache.tag');

        if ($cacheKey !== null) {
            if (Cache::supportsTags() && $tag !== null) {
                $cache = Cache::tags($tag);
            } else {
                $cache = Cache::store();
            }

            $ttl === null ? $cache->forever($cacheKey, $data) : $cache->put($cacheKey, $data, $ttl);
        }
    }

    protected function cacheGet(string|null $cacheKey): mixed
    {
        $tag = config('world.cache.tag');
        if (Cache::supportsTags() && $tag !== null) {
            return Cache::tags($tag)->get($cacheKey);
        }
        return Cache::get($cacheKey);
    }

    protected function makeCacheKey(Builder $query, string $functionName): string
    {
        if (method_exists($query, 'toRawSql')) {
            $sql = md5($functionName . $query->toRawSql());
        } else {
            $sql = $query->toSql();
            $bindings = $query->getBindings();
            $sql = str_replace(['?'], $bindings, $sql);
        }
        return config('world.cache.prefix') . md5($functionName . $sql);
    }

    /**
     * @return Collection<Location>
     */
    public function get(): Collection
    {
        $cacheKey = null;
        if (config('world.cache.enabled')) {
            $cacheKey = $this->makeCacheKey($this->query, __FUNCTION__);
            $result = $this->cacheGet($cacheKey);
            if ($result !== null) {
                return $result;
            }
        }

        $entities = $this->query->get();
        $locations = $this->locationFactory->makeFromCollection($entities);

        if ($cacheKey !== null) {
            $this->cachePut($cacheKey, $locations);
        }
        return $locations;
    }

    public function first(): Location|null
    {
        $this->query->take(1);

        $cacheKey = null;
        if (config('world.cache.enabled')) {
            $cacheKey = $this->makeCacheKey($this->query, __FUNCTION__);
            $result = $this->cacheGet($cacheKey);
            if ($result !== null) {
                return $result;
            }
        }

        $entity = $this->query->get()->first();
        $location = $entity !== null ? $this->locationFactory->make($entity) : null;

        $this->cachePut($cacheKey, $location);

        return $location;
    }

    /**
     * Total number of matching rows: ignores orderBy(), take() and skip(),
     * so it can be used as the total for pagination.
     */
    public function count(): int
    {
        $query = $this->query
            ->cloneWithout(['orders', 'limit', 'offset'])
            ->cloneWithoutBindings(['order']);

        $cacheKey = null;
        if (config('world.cache.enabled')) {
            $cacheKey = $this->makeCacheKey($query, __FUNCTION__);
            $result = $this->cacheGet($cacheKey);
            if ($result !== null) {
                return $result;
            }
        }

        $count = $query->count();

        $this->cachePut($cacheKey, $count);

        return $count;
    }

    public function byId(int $id): self
    {
        $this->query->where('id', $id);
        return $this;
    }

    public function byContinentId(int $continentId): self
    {
        $this->query->where("continent_id", $continentId);
        return $this;
    }

    public function byCountryId(int $countryId): self
    {
        $this->query->where("country_id", $countryId);
        return $this;
    }

    public function byRegionId(int $regionId): self
    {
        $this->query->where("region_id", $regionId);
        return $this;
    }

    public function byProvinceId(int $provinceId): self
    {
        $this->query->where("province_id", $provinceId);
        return $this;
    }

    public function provinceCapitals(): self
    {
        $this->query->where('is_province_capital', true);
        return $this;
    }

    public function byIds(array $ids): self
    {
        $this->query->whereIn('id', $ids);
        return $this;
    }

    public function byEnglishName(string $englishName): self
    {
        $this->query->where('english_name', $englishName);
        return $this;
    }

    public function byEnglishNames(array $englishNames): self
    {
        $this->query->whereIN('english_name', $englishNames);
        return $this;
    }

    public function byNativeName(string $nativeName): self
    {
        $this->query->where("native_name", $nativeName);
        return $this;
    }

    public function byNativeNames(array $nativeNames): self
    {
        $this->query->whereIn("native_name", $nativeNames);
        return $this;
    }

    /**
     * Sort by a column. Chained calls add secondary sorts in call order.
     * Rows with no value (e.g. unknown population) always come last.
     */
    public function orderBy(OrderColumn $column, OrderDirection $direction = OrderDirection::ASC): self
    {
        $wrapped = $this->query->getGrammar()->wrap($column->value);

        $this->query
            ->orderByRaw("{$wrapped} is null")
            ->orderBy($column->value, $direction->value);

        return $this;
    }

    public function orderByPopulation(OrderDirection $direction = OrderDirection::ASC): self
    {
        return $this->orderBy(OrderColumn::POPULATION, $direction);
    }

    public function orderByPopulationDesc(): self
    {
        return $this->orderBy(OrderColumn::POPULATION, OrderDirection::DESC);
    }

    public function orderByPriority(OrderDirection $direction = OrderDirection::ASC): self
    {
        return $this->orderBy(OrderColumn::PRIORITY, $direction);
    }

    public function orderByPriorityDesc(): self
    {
        return $this->orderBy(OrderColumn::PRIORITY, OrderDirection::DESC);
    }

    public function orderByEnglishName(OrderDirection $direction = OrderDirection::ASC): self
    {
        return $this->orderBy(OrderColumn::ENGLISH_NAME, $direction);
    }

    public function orderByEnglishNameDesc(): self
    {
        return $this->orderBy(OrderColumn::ENGLISH_NAME, OrderDirection::DESC);
    }

    public function orderByNativeName(OrderDirection $direction = OrderDirection::ASC): self
    {
        return $this->orderBy(OrderColumn::NATIVE_NAME, $direction);
    }

    public function orderByNativeNameDesc(): self
    {
        return $this->orderBy(OrderColumn::NATIVE_NAME, OrderDirection::DESC);
    }

    public function take(int $count): self
    {
        if ($count < 0) {
            throw new \InvalidArgumentException('take() expects a non-negative count.');
        }
        $this->query->limit($count);
        return $this;
    }

    public function skip(int $count): self
    {
        if ($count < 0) {
            throw new \InvalidArgumentException('skip() expects a non-negative count.');
        }
        $this->query->offset($count);
        return $this;
    }
}
