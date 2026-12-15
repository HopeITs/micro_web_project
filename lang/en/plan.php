<?php

// X13.3: the monthly plan and the monthly report.
return [
    'title' => 'Monthly plan and report',
    'intro' => 'Each activity\'s target for the month against what the agenda shows done, and the month\'s report for the project manager.',
    'tabs' => ['plan' => 'Monthly plan', 'report' => 'Monthly report'],
    'this_month' => 'This month', 'print' => 'Print', 'cities' => 'Cities', 'all_cities' => 'All cities',
    'scope' => ':cities — :month',
    'plan_title' => 'Target against done',
    'cols' => ['kind' => 'Activity', 'target' => 'Target', 'scheduled' => 'Scheduled', 'done' => 'Done', 'delayed' => 'Postponed', 'canceled' => 'Canceled', 'percent' => 'Achieved'],
    'of' => ':done of :target',
    'total' => ':group total', 'all' => 'All',
    'no_project' => '(no project)',
    'edit_targets' => 'Change targets', 'copy_previous' => 'Copy last month\'s targets',
    'one_city' => 'Choose one city to change its targets.', 'read_only' => 'The city manager writes the targets.',
    'targets_saved' => 'The month\'s targets are saved.', 'copied' => ':n targets copied from last month.', 'nothing_to_copy' => 'Last month has no targets to copy.',
    'note_saved' => 'The notes are saved.',
    'report' => [
        'activities' => 'Activities: inside and outside', 'free' => 'Activities without a project (done/scheduled)',
        'people' => 'The volunteers\' work', 'count' => 'Activities', 'hours' => 'Hours', 'no_activities' => 'No activities this month.',
        'movement' => 'Projects\' movement in the month', 'new' => 'New applications', 'no_movement' => 'No state changes this month.',
        'committees' => 'Committees', 'held' => ':n held', 'planned' => ':n scheduled', 'decisions' => 'Decisions of the month',
        'late' => 'Late now', 'late_stuck' => 'Files stuck for more than 14 days', 'late_rejected' => 'Rejections waiting for their message',
        'late_nobody' => 'Files without a responsible volunteer', 'late_activities' => 'Activities past their day and not done',
        'late_now' => 'These numbers are for today, not the month chosen. Press a number to open the list.',
        'monitoring' => 'Monitoring and evaluation', 'me_visits' => 'M&E follow-up visits', 'visits_kind' => 'Visits: :kind',
        'installments_due' => 'Instalments of the month (paid / due)', 'installments_overdue' => 'Instalments overdue and unpaid by the month\'s end',
        'later' => 'Funding and balances, and complaints, join the report with their phases.',
        'notes' => 'Manager\'s notes', 'write_note' => 'Write notes', 'no_notes' => 'No notes for this month.',
    ],
    'xls' => ['section' => 'Section', 'item' => 'Item'],
    'errors' => ['target' => 'Type a whole number from 0 to 9999.'],
];
