<?php

// The project file page (X17.5, 29 December 2026). The other texts are in project_page, follow, desk and lifecycle.
return [
    // A short heading for what is not a step of the path; the sentence under it is lifecycle.next.
    'next' => [
        'complete_full' => 'The full form', 'checklist' => 'The checklist', 'decide' => 'The decision', 'delayed' => 'The project is delayed',
        'loan' => 'Recording the loan', 'instalments' => 'Paying the instalments',
    ],
    'see_steps' => 'See the steps',
    'ended' => 'Project state: :state, since :day.',
    'ended_no_day' => 'Project state: :state.',
    'phases' => ['label' => 'Phases of the path', 'count' => ':done of :total', 'none' => 'does not apply', 'show' => 'Show the steps of this phase', 'done' => 'complete', 'now' => 'current phase', 'open' => 'not complete yet'],
    'tabs' => ['state' => 'State and its history'],
    'loan' => [
        'left' => 'Left', 'of' => 'of :amount to be returned', 'overdue_amount' => 'Overdue', 'all' => 'All instalments',
        'overdue' => '{1} One instalment is overdue, it was due on :day.|[2,*] :count instalments are overdue, the oldest was due on :day.',
        'next' => 'The next instalment is due on :day.',
    ],
    'steps' => [
        'title' => ['study' => 'Steps of the study', 'accepted' => 'Steps after acceptance', 'financed' => 'Steps after funding'], 'all' => 'All steps',
        'show_all' => 'Show all steps', 'show_phase' => 'Show only this phase', 'open_record' => 'Open the record',
    ],
    'info' => 'Project information',
];
