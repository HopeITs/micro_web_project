<?php

// "Today" (X17.1.4): the home page of one account, then what it pinned there.
return [
    'title' => 'Your work today', 'title_manager' => 'The programme today', 'today' => 'Today',
    'figures' => 'Programme figures',
    'fig' => [
        'funded' => '{1} project funded in :year|[0,*] projects funded in :year',
        'lent' => 'lent in :year, in dollars',
        'overdue' => '{1} project with overdue instalments|[0,*] projects with overdue instalments',
        'reached' => '{1} person in the funded families|[0,*] people in the funded families',
        'visited' => '{1} monitoring visit made in :year|[0,*] monitoring visits made in :year',
        'in_year' => ':value in :year', 'worth' => 'worth :value', 'uncounted' => 'Not counted (SYP without a rate): :n',
        'of_funded' => '{0} no funded projects|{1} in 1 funded project|[2,*] in :count funded projects',
    ],
    'flow' => 'Where do the files stand now?', 'flow_all' => 'Project follow-up',
    'attention' => 'Where attention is needed', 'city' => 'City', 'col' => ['decisions' => 'Awaiting decision', 'overdue' => 'With overdue', 'missed' => 'Missed visits'],
    'changes' => '{1} The state of 1 project changed in the last 7 days|[2,*] The state of :count projects changed in the last 7 days',
    'todo' => 'Asked of you', 'kinds' => 'Kind of work', 'all' => 'Show the whole list (:n)', 'nothing' => 'Nothing is asked of you now.',
    'seg' => [
        'steps' => 'Waiting for my step', 'decisions' => 'Awaiting decision', 'stuck' => 'Stuck files', 'overdue' => 'Overdue instalments', 'week' => 'Instalments within 7 days',
        'visits' => 'Visits within 7 days', 'missed' => 'Missed visits', 'study' => 'Under study', 'no_loan' => 'Accepted without a loan',
        'executive_expired' => 'Expired executive files', 'executive_soon' => 'Executive files expiring within 30 days', 'story_returns' => 'Stories sent back',
        'agenda' => 'My activities, today and late', 'notices' => 'Unread notices',
    ],
    'when' => [
        'months' => '{1} for 1 month|[0,*] for :count months', 'years' => '{1} for 1 year|[0,*] for :count years', 'installments' => '{1} 1 instalment|[0,*] :count instalments',
    ],
    'what' => ['overdue' => ':amount overdue', 'installment' => 'Instalment: :amount', 'visit' => ':visit visit', 'with' => 'with: :role', 'executive' => 'The executive file expires', 'syp' => ':amount SYP'],
    'do' => ['decide' => 'Record the decision', 'step' => 'Open the step', 'payment' => 'Record a payment', 'visit' => 'Record the visit', 'study' => 'Complete the file', 'loan' => 'Record the loan',
        'executive' => 'Open the file', 'story' => 'Edit the story', 'activity' => 'Open the agenda', 'notice' => 'Read the notice'],
    // What the account pinned
    'loading' => 'Loading your views…', 'views_more' => ':count more saved item(s) are not shown.', 'views_all' => 'All views (projects)', 'reports_all' => 'All reports',
    'default' => 'Default', 'kind_view' => 'Saved view', 'kind_report' => 'Saved report', 'kind_analysis' => 'Saved analysis', 'total' => 'Total', 'rows' => 'rows', 'report_empty' => 'No data in your cities for this report.',
    'open' => 'Open', 'unpin' => 'Remove from home',
    'pin' => 'Pin to home', 'pinned' => 'Pinned to home', 'pin_full' => 'Your home page holds :count projects. Remove one to add another.', 'view_full' => 'Your home page shows :count saved cards. Remove one to add another.',
];
