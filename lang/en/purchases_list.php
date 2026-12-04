<?php

// X7 T12a: the Purchasing list page of the Finance section (one row per purchased item, across the projects of the account's cities).
return [
    'title' => 'Purchasing', 'nav' => 'Purchasing', 'add' => 'Add purchase',
    'intro' => 'Every purchased item of the projects in the cities where you can read purchasing. To record purchases use the add (+) button, then find the project by its number or the beneficiary name.',
    'none' => 'No purchases match', 'none_hint' => 'Change the search or the filters.',
    'search' => 'Project number, beneficiary or question',
    'columns' => ['item' => 'Item', 'brand' => 'Brand', 'category' => 'Category', 'quantity' => 'Quantity', 'price' => 'Unit price', 'currency' => 'Currency',
        'total' => 'Total', 'invoice_date' => 'Invoice date', 'invoice_number' => 'Invoice number', 'trader' => 'Trader'],
];
