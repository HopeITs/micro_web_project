<?php

/*
 * M4.4: the national number check looks in every Micro Projects city and in the relief database (owner, 21 Dec 2026; DISC and
 * F2F were removed). Relief is read through its own connection (`national_check_relief`, a SELECT-only user is enough) with
 * relief's own tables (App\Support\Lookup\ReliefLookup). It stays off until enabled and given a database name.
 */
return [
    'enabled' => (bool) env('NATIONAL_CHECK_ENABLED', false),
    'relief' => ['connection' => 'national_check_relief', 'database' => env('NATIONAL_CHECK_RELIEF_DATABASE')],
];
