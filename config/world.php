<?php

return [
    'table_name' => 'locations',
    'data_url' => 'https://raw.githubusercontent.com/dr5hn/countries-states-cities-database/master/json/countries+states+cities.json',
    'states_data_url' => 'https://raw.githubusercontent.com/dr5hn/countries-states-cities-database/master/json/states.json',
    // GeoNames dump used to fill city population (cities with population >= 15,000).
    'cities_population_data_url' => 'https://download.geonames.org/export/dump/cities15000.zip',
    // Full population (php artisan world:seed --full-population): ~400 MB download.
    // Gives population to many more cities, plus provinces/regions and countries from GeoNames.
    'full_population' => false,
    'full_population_data_url' => 'https://download.geonames.org/export/dump/allCountries.zip',
    'country_info_data_url' => 'https://download.geonames.org/export/dump/countryInfo.txt',
    'cache' => [
        'enabled' => true,
        'prefix' => 'thecoder-world-',
        'tag' => 'thecoder-world',
        'ttl' => null,  // Cache forever
    ],
];