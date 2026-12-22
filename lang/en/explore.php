<?php

return [
    'title' => 'Explore', 'intro' => 'One page for search, statistics and reports: pick the data, narrow it with filters, then switch between list, pivot table and chart without losing the filters.',
    'dataset' => 'Data', 'questions' => 'Ready questions', 'kpis' => 'Key figures', 'kpi_count' => 'Records',
    'views' => 'View', 'view_list' => 'List', 'view_pivot' => 'Pivot table', 'view_chart' => 'Chart',
    'drill_hint' => 'Click any number to open the list with the same filters plus that cell.',
    'ask_invalid' => 'The question could not be applied to this data.',
    'notice' => 'The Explore page brings search, statistics and reports together with the same filters.', 'notice_link' => 'Open Explore',
    'q' => [
        'projects' => [
            'beneficiaries_by_city' => 'Beneficiaries by city', 'by_state' => 'Projects by state', 'state_by_city' => 'State by city', 'by_fund_type' => 'Fund type', 'by_project_type' => 'Project type',
            'by_donor' => 'Donor', 'by_sex' => 'Sex', 'by_stage' => 'Stage by state', 'by_year' => 'Requests by year',
            'full_stage' => 'Applications in the full stage', 'overdue' => 'Projects with overdue instalments', 'this_year' => 'Requests this year',
        ],
        'people' => [
            'by_sex' => 'People by sex', 'by_marital' => 'Marital status', 'by_education' => 'Education level', 'by_city' => 'People by city',
            'sex_by_city' => 'Sex by city', 'with_projects' => 'With projects, by city', 'without_projects' => 'People without projects',
        ],
        'family_members' => [
            'by_relation' => 'Members by relation', 'sex_by_city' => 'Sex by city', 'by_education' => 'Education level',
            'beneficiaries_by_city' => 'Beneficiaries and others by city', 'working' => 'Members who work',
        ],
        'installments' => [
            'status_by_currency' => 'Instalment amounts by status', 'due_by_month' => 'Due by month', 'by_donor' => 'Instalments by donor',
            'by_state' => 'Project state by instalment status', 'by_city' => 'Instalments by city', 'overdue' => 'Overdue instalments', 'this_month' => 'Due this month',
            'overdue_by_city' => 'Overdue by city', 'collected_by_month' => 'Collected by month',
        ],
        'search_visit_dates' => [
            'by_city' => 'Projects by city',
            'opening_by_month' => 'Opening visits by month',
            'visits_by_city' => 'Monitoring visits by city',
            'waiting_opening' => 'Projects without an opening visit',
        ],
        'search_me_visits' => [
            'by_month' => 'Monitoring visits by month',
            'number_by_city' => 'Visit number by city',
            'by_kind' => 'Visits by kind',
            'last_visits' => 'Last visit of each beneficiary',
        ],
        'search_loans' => [
            'by_city_year' => 'Loans by city and year', 'amount_by_city' => 'Loan amounts by city',
        ],
    ],
];
