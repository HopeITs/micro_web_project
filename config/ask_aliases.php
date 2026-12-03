<?php

/*
| Aliases of the ask box (X1): other names a user may type for a stored lookup value, for the cases the letter folding and
| the phonetic skeleton (App\Services\Ask\AskSkeleton) cannot solve, such as a translated name or a common nickname.
|
| Shape: field key => [alias phrase => stored name]. The field key is one of city, state, project_type, fund_type, donor,
| group, marital_status, education. The stored name is matched against name_ar or name_en of that list (Arabic letters
| folded, case ignored); an alias whose stored name no longer exists is ignored. Example:
|
|     'donor' => ['the hope people' => 'Hope Organization'],
|
| Ships empty: no organisation names are kept in code.
*/

return [];
