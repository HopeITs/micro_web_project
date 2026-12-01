<?php

return [
    'title' => 'Reports', 'intro' => 'Build a pivot report over projects, people or instalments: choose the rows, columns and measure, narrow with filters, read it as a table and a chart, and press any number to open the matching list.',
    'not_set' => 'Not set', 'total' => 'Total',
    'dataset_projects' => 'Projects', 'dataset_people' => 'People & families', 'dataset_family_members' => 'Family members', 'all_rows' => 'All rows', 'dataset_installments' => 'Loan instalments',
    'setup' => 'Report setup', 'dataset' => 'Data', 'rows' => 'Rows', 'columns' => 'Columns', 'no_columns' => 'No columns',
    'grain' => 'Group by', 'grain_year' => 'Year', 'grain_month' => 'Month',
    'measure' => 'Measure', 'measure_field' => 'Field',
    'measure_count' => 'Count of rows', 'measure_distinct' => 'Count of distinct records', 'measure_sum' => 'Sum', 'measure_avg' => 'Average',
    'measure_min' => 'Minimum', 'measure_max' => 'Maximum', 'measure_share' => 'Share of total %',
    'per_currency' => 'per currency',
    'invalid' => 'That choice does not fit this data; it was set back to a valid value.',
    'view_dropped' => 'The saved report setup could not be applied to this data.',
    'no_data' => 'No data for this report', 'no_data_hint' => 'Change the filters or the rows, or check the cities your account may read.',
    'chart_type' => 'Chart type', 'chart_bar' => 'Bars', 'chart_stacked' => 'Stacked bars', 'chart_line' => 'Line', 'chart_pie' => 'Pie', 'chart_doughnut' => 'Doughnut',
    'currency_note' => 'Amounts are never added across currencies: each currency has its own table and chart.',
    'in_currency' => 'In :currency',
    'no_links' => 'A text filter (a name or national number) in the report turns the number links off: those values never go in an address.',
    'truncated' => 'The table lists the first :rows rows and :cols columns; the totals cover every value.',
    'chart_table' => 'Table alternative to the chart',
    // X6.3 R1: statistical report measures, bands and fields.
    'measure_persons' => 'Beneficiaries (each once)', 'measure_families' => 'Families (each once)',
    'percent_row' => '% of row', 'percent_column' => '% of column', 'percent_total' => '% of total',
    'band_range' => ':from to under :to', 'band_from' => ':from and over', 'band_under' => 'Under :to', 'band_outside' => 'Outside the bands',
    'field_owner_years' => 'Applicant age (years)',
    'field_owner_education' => 'Applicant education', 'field_owner_works' => 'Applicant works', 'field_owner_home' => 'Applicant home type',
    // X5.7: "has / has not" on related records
    'relation_loan' => 'a loan', 'relation_visit' => 'a visit', 'relation_me_visit' => 'a monitoring visit', 'relation_special_case' => 'a special case',
    'relation_attachment' => 'an attachment', 'relation_checklist' => 'a checklist', 'relation_project' => 'a project', 'relation_family_members' => 'family members',
    'relation_illness' => 'an illness', 'relation_loss' => 'a loss',
];
