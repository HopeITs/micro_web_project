<?php

/*
 * M4.4: the national number check looks in every Micro Projects city and in the relief database (owner, 21 Dec 2026; DISC and
 * F2F were removed). Relief is read through its own connection (`national_check_relief`); its names come from .env and it
 * stays off until the database, table, number column and name columns are all set. An unreachable source is reported, never fatal.
 */
return [
    'enabled' => (bool) env('NATIONAL_CHECK_ENABLED', false),
    'sources' => [
        'relief' => [
            'connection' => 'national_check_relief',
            'database' => env('NATIONAL_CHECK_RELIEF_DATABASE'), 'table' => env('NATIONAL_CHECK_RELIEF_TABLE'),
            'number' => env('NATIONAL_CHECK_RELIEF_NUMBER_COLUMN'),
            'names' => array_values(array_filter(array_map('trim', explode(',', (string) env('NATIONAL_CHECK_RELIEF_NAME_COLUMNS'))))),
        ],
    ],
];
