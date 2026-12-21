<?php

// "My desk" (X3): the home page of one account.
return [
    'title' => 'My desk', 'intro' => 'What waits on you, your saved views and reports, and the shortcuts you may use.', 'overview' => 'Your cities in numbers',
    'waiting' => 'Waiting on me', 'waiting_none' => 'Nothing is waiting on you', 'waiting_none_hint' => 'Tasks, notices and decisions that need you will appear here.',
    'tile' => [
        'tasks' => 'Open tasks assigned to me', 'notices' => 'Unread notices', 'decisions' => 'Applications waiting for a decision', 'no_loan' => 'Accepted projects without a loan',
        'installments' => 'Instalments overdue or due this week', 'visits' => 'Visits due this week', 'executive' => 'Executive files expiring within 30 days',
        'story_returns' => 'Website stories returned for correction',
    ],
    'actions' => 'Quick actions',
    'action' => [
        'new_application' => 'New application', 'add_person' => 'Add a person', 'national_check' => 'Check a national number', 'record_visit' => 'Record a visit',
        'task_board' => 'Task board', 'send_message' => 'Send a message', 'reports' => 'Reports', 'payments' => 'Payment schedule',
    ],
    'show_all' => 'Show all', 'open_first' => 'Open the oldest', 'today' => 'Today', 'nothing_in' => 'Nothing now in:',     'first' => ['installments' => 'Oldest due date', 'executive' => 'First expiry'],
    'item' => ['requested' => 'Requested :date', 'due' => 'Due :date', 'visit' => 'Visit on :date', 'expires' => 'Expires :date', 'returned' => 'Returned :date'],
    'views' => 'My views and reports', 'loading' => 'Loading your views…', 'views_none' => 'No saved views or reports yet',
    'views_none_hint' => 'Filter a list or build a report, then save it: it will show here with its live numbers.',
    'views_more' => ':count more saved item(s) are not shown.', 'views_all' => 'All views (projects)', 'reports_all' => 'All reports',
    'default' => 'Default', 'kind_view' => 'Saved view', 'kind_report' => 'Saved report', 'kind_analysis' => 'Saved analysis', 'total' => 'Total', 'view_full' => 'Your desk shows :count saved cards. Remove one to add another.', 'rows' => 'rows', 'report_empty' => 'No data in your cities for this report.', 'open' => 'Open',
    'recent' => 'Recently opened projects', 'recent_none' => 'Projects you open will appear here, on this device only.',
    'edit' => 'Arrange my desk', 'done' => 'Done', 'edit_hint' => 'Drag a card by its handle or move it with the arrows, and hide what you do not need. Every change is saved at once.',
    'presets' => 'Ready layout:', 'preset' => ['essentials' => 'Essentials', 'work' => 'Daily work', 'numbers' => 'Numbers'], 'reset' => 'Back to default',
    'hidden_cards' => 'Hidden cards:', 'move_up' => 'Move up', 'move_down' => 'Move down', 'hide' => 'Hide',
    'card' => ['waiting' => 'Waiting on me', 'files' => 'My files', 'agenda' => 'My activities', 'facts' => 'Your cities in numbers', 'cities' => 'By city', 'recent' => 'Latest applications', 'states' => 'Latest state changes'],
    'states_empty' => 'No project changed state in the last :days days.',
    'all_hidden' => 'Every card is hidden', 'all_hidden_hint' => 'Press "Arrange my desk" to show what you want.',
    'pin' => 'Add to my desk', 'pinned' => 'On my desk', 'pin_full' => 'Your desk holds :count projects. Remove one to add another.',
];
