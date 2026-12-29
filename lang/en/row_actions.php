<?php

// X17.3.6: one action on several rows of a list, and its undo.
return [
    'done' => ':action: :n', 'undone' => 'Undone “:action”: :n', 'left_n' => 'Left unchanged: :n',
    'undo' => 'Undo', 'undo_for' => 'You can undo for :n minutes, while this page stays open.', 'close' => 'Close',
    'undo_late' => 'The time to undo has passed. Change the rows one by one.',
    'too_many' => 'Select at most :max rows at a time.',
    'unknown_row' => 'a row you no longer see', 'changed_since' => 'changed after the action',
    'left' => ['no_right' => 'you may not change it', 'gone' => 'no longer there', 'changed' => 'its state changed before you pressed', 'state' => 'its state does not allow this action',
        'committee' => 'a committee needs its decision: record the result from its row', 'queue' => 'linked to the lawyer’s or logistics queue: mark it from its row', 'record' => 'needs :record'],
];
