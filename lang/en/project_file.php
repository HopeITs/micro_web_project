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
    'step' => ['label' => 'Files of the list you came from', 'prev' => 'Previous', 'next' => 'Next', 'n' => ':n of :of'],
    'elsewhere' => [
        'title' => 'In the other screens',
        'loans' => '{1} 1 loan|[2,*] :count loans',
        'installments' => '{1} 1 instalment|[2,*] :count instalments',
        'purchases' => '{1} 1 purchase|[2,*] :count purchases',
        'me_visits' => '{1} 1 M&E visit|[2,*] :count M&E visits',
        'kobo' => '{1} 1 Kobo form|[2,*] :count Kobo forms',
        'checklists' => '{1} 1 checklist|[2,*] :count checklists',
        'strength' => '{1} 1 strength score|[2,*] :count strength scores',
        'special_cases' => '{1} 1 special case|[2,*] :count special cases',
        'attachments' => '{1} 1 attachment|[2,*] :count attachments',
        'executive' => '{1} 1 executive file|[2,*] :count executive files',
        'restored' => '{1} 1 restored item|[2,*] :count restored items',
        'agenda' => '{1} 1 activity|[2,*] :count activities',
        'legal' => '{1} 1 job for the lawyer|[2,*] :count jobs for the lawyer',
        'logistics' => '{1} 1 job for logistics|[2,*] :count jobs for logistics',
        'complaints' => '{1} 1 complaint|[2,*] :count complaints',
    ],
];
