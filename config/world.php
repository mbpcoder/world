<?php

return [
    'table_name' => 'locations',
    'data_url' => 'https://raw.githubusercontent.com/dr5hn/countries-states-cities-database/master/json/countries+states+cities.json',
    'states_data_url' => 'https://raw.githubusercontent.com/dr5hn/countries-states-cities-database/master/json/states.json',
    // GeoNames dump used to fill city population (cities with population >= 15,000).
    'cities_population_data_url' => 'https://download.geonames.org/export/dump/cities15000.zip',
    // Extra detailed data (php artisan world:seed --extra): ~400 MB download from GeoNames.
    // Population for many more cities, plus provinces/regions and countries, and country area.
    'extra' => false,
    'extra_data_url' => 'https://download.geonames.org/export/dump/allCountries.zip',
    'country_info_data_url' => 'https://download.geonames.org/export/dump/countryInfo.txt',
    'country_shapes_data_url' => 'https://download.geonames.org/export/dump/shapes_simplified_low.json.zip',
    // Re-seeding keeps your edits (detected via seed_hash) and only fills their empty columns.
    // Set to true (or use world:seed --overwrite) to replace edited values with the source data.
    // Soft-deleted rows stay deleted either way.
    'overwrite' => false,
    'cache' => [
        'enabled' => true,
        'prefix' => 'thecoder-world-',
        'tag' => 'thecoder-world',
        'ttl' => null,  // Cache forever
    ],
];