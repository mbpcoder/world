<?php

return [
    'table_name' => 'locations',
    'data_url' => 'https://raw.githubusercontent.com/dr5hn/countries-states-cities-database/master/json/countries+states+cities.json',
    'states_data_url' => 'https://raw.githubusercontent.com/dr5hn/countries-states-cities-database/master/json/states.json',
    // GeoNames dump used to fill city population (cities with population >= 15,000).
    'cities_population_data_url' => 'https://download.geonames.org/export/dump/cities15000.zip',
    'cache' => [
        'enabled' => true,
        'prefix' => 'thecoder-world-',
        'tag' => 'thecoder-world',
        'ttl' => null,  // Cache forever
    ],
];