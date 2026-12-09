<?php

namespace TheCoder\World;

enum OrderColumn: string
{
    case POPULATION = 'population';
    case PRIORITY = 'priority';
    case ENGLISH_NAME = 'english_name';
    case NATIVE_NAME = 'native_name';
}
