# 🌍 World - PHP & Laravel Package for Geographical Data

**World** is a powerful PHP and Laravel package for retrieving structured geographical data, including **continents, countries, provinces, and cities**. This package is lightweight, optimized for performance, and seamlessly integrates with Laravel applications.

---

## 🚀 Features

✔ Get all **continents, countries, provinces, and cities**  
✔ Filter countries by continent  
✔ Retrieve provinces and cities for any country  
✔ Optimized for **high performance** with caching  
✔ Compatible with **Laravel and PHP**  
✔ Includes **migrations and seeding** for easy setup  
✔ includes a Laravel Facade for simpler usage!

---

## 📦 Installation

Install via Composer:

```sh
composer require thecoder/world
```

If auto-discovery is not working, manually add the service provider in `config/app.php`:

```php
TheCoder\World\WorldServiceProvider::class,
```

### 🔧 Publish Configuration & Migrations for Greater Flexibility

```sh
php artisan vendor:publish --provider="TheCoder\World\WorldServiceProvider"
```

This will publish:  
✅ `config/world.php` (configuration file)  
✅ Database migration files

### 🛠 Migrate the Database

```sh
php artisan migrate
```

### 🌍 Seed Geographical Data

```sh
php artisan world:seed
```

This will populate the database with continents, countries, provinces, and cities.

The data is downloaded once from [`dr5hn/countries-states-cities-database`](https://github.com/dr5hn/countries-states-cities-database) and cached locally in the package's `database/seeders/` folder. Re-running `world:seed` upserts records by a stable `source_id`, so existing rows keep their `id` — safe to run again after the upstream data changes.

To pull the latest upstream data instead of reusing the local cache (with `--extra`, this also re-downloads the ~400 MB GeoNames file):

```sh
php artisan world:seed --fresh-data
```

#### Backup before re-seeding

When the table already has data, `world:seed` shows a red warning and asks whether to copy the table to a backup table first (e.g. `locations_backup_20261210_153000`). The copy is plain SQL (`CREATE TABLE ... AS SELECT`), so it works on MySQL, PostgreSQL and SQLite. It holds the data only, without indexes. Drop it yourself when you no longer need it.

```sh
php artisan world:seed --backup      # make the backup without asking
php artisan world:seed --no-backup   # skip it without asking
```

In non-interactive runs (e.g. `--no-interaction`) no backup is made unless you pass `--backup`. If the backup fails, nothing is seeded.

#### Your edits and deletions survive re-seeding

Each seeded row stores `seed_hash`, a hash of the values the seeder wrote. On the next `world:seed`:

- **Unedited rows** are updated with the latest source data.
- **Edited rows** (values no longer match `seed_hash`) keep your values; only their empty (`null`) columns are filled. This also catches edits made with raw SQL.
- **Deleted rows** (see below) are skipped and stay deleted.
- **Rows you added yourself** (no `source_id`) are never touched.

`priority`, `is_province_capital` and `area` aren't part of the hash, so changing them doesn't mark a row as edited.

To replace your edited values with the source data (deleted rows stay deleted):

```sh
php artisan world:seed --overwrite
```

#### Population

By default, `world:seed` also downloads GeoNames [`cities15000.zip`](https://download.geonames.org/export/dump/) (~3.4 MB) and fills `population` for cities with 15,000+ inhabitants. Countries get their population from the dr5hn data. Provinces and regions stay empty.

#### Extra detailed data

```sh
php artisan world:seed --extra
```

⚠️ This downloads GeoNames `allCountries.zip` (**~400 MB**) and asks for confirmation first (it doesn't ask when run with `--no-interaction`). It then:

- fills `population` for many more cities. Not all of them: small villages often have no population in GeoNames.
- fills `population` for provinces and regions.
- takes country population from GeoNames (falls back to dr5hn).
- fills `area` for countries from GeoNames' simplified outlines (`shapes_simplified_low.json.zip`, ~1.3 MB; coordinates rounded to 3 decimals, holes such as enclaves are not kept). GeoNames has no province or city outlines.

`area` is fill-only: `--extra` only sets it where it's empty, so your own areas (and ones from an earlier run) are kept. A normal re-seed doesn't touch `area` at all. Use `--extra --overwrite` to replace existing areas with the GeoNames outlines.

You can also enable it permanently with `'extra' => true` in `config/world.php`. Downloads are cached in the package's `database/seeders/` folder.

---

## 🔍 Usage

### 1️⃣ Using the Built-in World Facade (Recommended)

The package now includes a **World** Facade, making it easier to access data:

```php
use World;

$continents = World::continents()->get();  // Get all continents
$countries = World::countries()->get();  // Get all countries
```

### 2️⃣ Manually Instantiate the Class

```php
use TheCoder\World;

$world = new World();

$continents = $world->continents()->get();  
$countries = $world->countries()->get();  
```

### Get Locations

```php
$location = World::byId(1)->first();

$location = World::byEnglishName('Asia')->first();

$locations = World::byIds([1,2])->get();

$locations = World::byEnglishNames(['Iraq', 'Iran'])->get();

$location = World::count();  
```

### Get Countries by Continent

```php
$asia = World::continents('Asia')->first();

$asia = World::continents()->byEnglishName('Asia')->first();  

$asiaCountries = World::continents()->byEnglishName('Asia')->countries()->get();  
```

### Get Provinces & Cities

```php
$iranProvinces = World::countries('Iran')->provinces()->get();

$iranProvinces = World::countries()->byEnglishName('Iran')->provinces()->get();

$gilanCities = World::provinces('Gilan')->cities()->get();  
  
$gilanCities = World::provinces()->byEnglishName('Gilan')->cities()->get();  
```

### Get Province Capitals

```php
$provinceCapitals = World::provinceCapitals()->get();

$asiaProvinceCapitals = World::continents('Asia')->provinceCapitals()->get();

$iranProvinceCapitals = World::countries('Iran')->provinceCapitals()->get();

$tehranCapital = World::provinces('Tehran')->capital();
```

Province capitals are cities with `is_province_capital = true`. The seeded data source has no province capital information, so this column is empty until you populate it.

### Delete & Restore

Deleting is a soft delete: the row gets a `deleted_at` date, disappears from every query, and isn't brought back by `world:seed`.

```php
World::delete($locationId);          // int, Location, or an array of them
World::delete([$city1, $city2->id]);

World::restore($locationId);         // back in queries, updated again by the next seed
```

Both return the number of affected rows. Deleting a province or country doesn't delete its cities.

### Sorting & Pagination

Each `orderBy...()` method has a `...Desc()` shortcut. Chained calls add secondary sorts in call order. Rows with no value (e.g. unknown population) always come last.

```php
use TheCoder\World\OrderColumn;
use TheCoder\World\OrderDirection;

// Biggest cities of Iran first, then alphabetically
$cities = World::countries('Iran')->cities()
    ->orderByPopulationDesc()
    ->orderByEnglishName()
    ->get();

// Same, with the enum-based orderBy (handy for dynamic sorting)
$cities = World::countries('Iran')->cities()
    ->orderBy(OrderColumn::POPULATION, OrderDirection::DESC)
    ->orderBy(OrderColumn::ENGLISH_NAME)
    ->get();

// From request input
$column = OrderColumn::tryFrom($request->sort) ?? OrderColumn::ENGLISH_NAME;
$direction = OrderDirection::tryFrom($request->direction) ?? OrderDirection::ASC;

// Page 3, 20 per page
$cities = World::cities()->orderBy($column, $direction)->skip(40)->take(20)->get();
```

Available shortcuts: `orderByPopulation()`, `orderByPriority()`, `orderByEnglishName()`, `orderByNativeName()`, each with a `Desc` variant.

---

## ⚡Caching for Maximum Performance
Since the World database is static and never changes, this package supports permanent caching to eliminate redundant database queries and significantly improve performance.

### Enable Caching
You can enable caching in the ``` config/world.php ``` file:
```php
  'cache' => [
      'enabled' => true,
      'prefix' => 'thecoder-world-',
      'tag' => 'thecoder-world',
      'ttl' => null, // Store cache forever
  ],
```
Setting ttl to null ensures that data is cached forever.

### Use Cached Data in Queries
If caching is enabled, queries will automatically store results in the cache forever.

### Manually Clear Cache (If Needed)
To clear the cache manually, run:
```bash
  php artisan cache:clear
```
Or in code:
```php
World::clearCache();
```

---
## 🏗 Package-Integrated Laravel Facade

The package now provides a **World** Facade out-of-the-box, meaning Laravel users **don't need to set it up manually**.

✔ **No need to register aliases**  
✔ **Works automatically in Laravel**

Just install the package and start using it:

```php
use World;

$continents = World::continents()->get();
```

---

## 🧪Testing
Ensure you have the necessary dependencies installed:
```bash
composer install --dev
```
### Database Configuration for Testing
The suite runs on SQLite out of the box (see `phpunit.xml`); the spatial columns are stored as WKT text there. The test database is created in your system temp directory.

To test against MySQL instead, change `phpunit.xml`:

```xml
    <php>
        <env name="DB_CONNECTION" value="mysql"/>
        <env name="DB_HOST" value="127.0.0.1"/>
        <env name="DB_PORT" value="3306"/>
        <env name="DB_DATABASE" value="world_test_database"/>
        <env name="DB_USERNAME" value="root"/>
        <env name="DB_PASSWORD" value=""/>
    </php>
```

### ▶️ Running tests
```bash
vendor/bin/phpunit
```

## 🗄 Database Schema

This package provides a **locations table** designed to store structured geographic data with hierarchical relationships.

| Column       | Type        | Description |
|-------------|------------|-------------|
| `id`        | Integer (PK) | Unique identifier |
| `continent_id` | Integer (FK) | Parent continent (nullable) |
| `country_id` | Integer (FK) | Parent country (nullable) |
| `province_id` | Integer (FK) | Parent province (nullable) |
| `iso_code`  | String (3) | ISO country code (e.g., "US") |
| `type`      | Enum | `continent`, `country`, `province`, `city` |
| `english_name` | String | Location name in English |
| `native_name` | String | Local name (optional) |
| `timezone`  | String | Time zone (e.g., "Asia/Tehran") |
| `is_capital` | Boolean | Marks country capital city (default: false) |
| `is_province_capital` | Boolean | Marks province capital cities (default: false) |
| `population` | Big integer | Population (nullable), see [Population](#population) |
| `priority`  | Integer | Sort priority (default: 0) |
| `seed_hash` | String | Hash of the last seeded values, used to detect your edits |
| `center`    | POINT | Geographic coordinates |
| `area`      | MULTIPOLYGON | Spatial data for regions |
| `deleted_at` | Timestamp | Soft-delete date (nullable) |

✅ **Indexed for fast queries**  
✅ **Supports geographic coordinates & boundaries**

---

## ❓ FAQ

### 🔹 What is this package used for?
It helps developers retrieve geographical data (continents, countries, provinces, and cities) for Laravel & PHP applications.

### 🔹 Is this package compatible with Laravel?
Yes! It fully supports Laravel and can also be used in vanilla PHP projects.

### 🔹 How can I filter countries by continent?

```php
World::continents('Europe')->countries()->get();
```

### 🔹 Can I get cities of a specific province?

```php
World::provinces('California')->cities()->get();
```

---

## ⭐ Contribute & Support

🔹 **GitHub Repository:** [thecoder/world](https://github.com/thecoder/world)  
🔹 **Issues & Features:** [Submit Here](https://github.com/thecoder/world/issues)  
🔹 **Contribute:** Fork, star ⭐, and submit PRs

💡 **Need more features?** Open an issue or contribute to the project!  
