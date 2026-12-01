<?php

return [
    // true = the old visit forms (tables visits / me_visits) work as before M4.14b (kept for the regression tests of the old logic and as a way back);
    // false (default) = nobody adds a visit through them, and only the administrator (accounts.manage in the city) edits or deletes an old one.
    'legacy_visit_entry' => (bool) env('LEGACY_VISIT_ENTRY', false),
];
