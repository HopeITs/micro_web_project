<?php

// Project page (restructure, 25 November 2026).
return [
    'open_person' => 'Open the person page', 'call' => 'Call', 'copy' => 'Copy :what', 'copied' => 'Copied', 'no_applicant' => 'No applicant is recorded for this project.',
    'current_state' => 'Current state',
    'modules' => 'Project sections', 'other_sections' => 'Other sections', 'needs_attention' => 'Needs attention',
    'next_installment' => 'Next instalment', 'show_installments' => 'Show instalments (:count)',
    'tabs' => ['label' => 'Project content', 'overview' => 'Overview', 'progress' => 'State and tasks', 'attachments' => 'Attachments', 'papers' => 'Papers'],
    'needs' => [
        'title' => 'What this stage needs', 'done' => 'done', 'open' => 'not done yet',
        'full' => 'The full application is completed', 'scores' => 'The project analysis scores are filled', 'checklist' => 'The assessment checklist is recorded',
        'donor' => 'A donor is set on the project', 'loan' => 'The loan is recorded', 'instalments' => 'The instalments are paid', 'clearance' => 'The clearance paper is attached',
        'of' => ':paid of :total', 'overdue' => '{1} one overdue|[2,*] :count overdue',
        'actions' => ['form' => 'Open the form', 'scores' => 'Fill the scores', 'checklist' => 'Open the checklist', 'tasks' => 'Show the tasks', 'finance' => 'Open finance', 'attachments' => 'Add attachments'],
        // X7: drawer. Three items completed in a side drawer without leaving the page.
        'drawer' => [
            'open_task' => 'Mark done', 'open_clearance' => 'Attach the file', 'open_donor' => 'Choose the donor',
            'task_title' => 'Mark a task done', 'task_done' => 'This task is done', 'task_date' => 'Date done',
            'task_date_hint' => "Today's date is recorded, as in the tasks section.", 'task_required' => 'Tick "This task is done" before saving.', 'task_saved' => 'The task is marked done.',
            'clearance_title' => 'Attach the clearance paper', 'clearance_file' => 'Clearance paper file', 'clearance_note' => 'The file is saved as a "Clearance" attachment of the project. Attaching it to a Financed project moves the project to Finished.',
            'donor_title' => 'Choose the donor', 'donor' => 'Donor', 'donor_required' => 'Choose the donor.', 'donor_saved' => 'The donor is saved.',
            'save' => 'Save', 'cancel' => 'Cancel', 'close' => 'Close',
        ],
    ],
    'attention' => [
        'title' => 'Needs your attention',
        'overdue' => '{1} One overdue instalment of :money|[2,*] :count overdue instalments, :money in total',
        'national' => 'The applicant has no national number recorded.',
        'mobile' => 'The applicant has no mobile number recorded.',
        'scores' => 'The full application has no project analysis scores.',
        'attachments' => 'This project has no attachments.',
        'actions' => ['finance' => 'Open finance', 'installments' => 'Show the loan', 'person' => 'Edit the person', 'scores' => 'Fill the scores', 'attachments' => 'Add attachments'],
    ],
    'tile' => [
        'loan' => 'Loan :money', 'paid' => ':percent% paid', 'next_due' => 'Next instalment :date', 'last' => 'Latest :date',
        'visits' => '{0} No visits yet|{1} One visit|[2,*] :count visits',
        'cases' => '{0} No cases recorded|{1} One case|[2,*] :count cases',
        'purchases' => '{0} No items recorded|{1} One item|[2,*] :count items',
        'checklist_done' => 'Saved', 'checklist_none' => 'Not filled yet',
        'executive_none' => 'No file yet', 'executive_has' => 'File recorded', 'executive_number' => 'File no. :number',
        'annex_done' => 'Filled', 'annex_none' => 'Not filled yet',
    ],
    'papers' => [
        'button' => 'Papers and printing', 'title' => 'Project papers', 'search' => 'Find a paper…', 'recent' => 'Recently used', 'none' => 'No paper matches.',
        'entry' => 'Data entry', 'new_tab' => 'opens for printing in a new tab',
        'groups' => ['application' => 'Application and file', 'consents' => 'Consents', 'finance' => 'Financial and legal papers', 'purchasing' => 'Purchasing and sales'],
    ],
];
