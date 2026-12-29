<?php

// X13.6 complaints: entered by the team, answered by logistics, confirmed by the project manager.
return [
    'all_title' => 'All complaints', 'noun' => 'Complaints', 'count' => '{0} no complaints|{1} 1 complaint|[2,*] :count complaints', 'answer_it' => 'Answer', 'confirm_it' => 'Confirm',
    'page_intro' => 'Field complaints per city: the team enters them, logistics answers, and the project manager confirms the answer, which closes them.',
    'intro' => 'A new complaint reaches the city\'s logistics, the M&E team and the project manager as a notice. An answer of "will be solved" keeps it open until a later answer settles it.',
    'search' => 'Complaint text, area or project number', 'none' => 'No complaints', 'none_hint' => 'Add the first complaint when one arrives.',
    'add' => 'Add a complaint', 'complaint' => 'Complaint', 'open' => 'Open', 'date' => 'Date', 'city' => 'City', 'project' => 'Project', 'area' => 'Area', 'text' => 'Complaint text',
    'state' => 'Status', 'by' => 'Entered by', 'answer' => 'Answer', 'answer_text' => 'Answer details', 'send_answer' => 'Send the answer', 'confirm' => 'Confirm the answer and close',
    'project_hint' => 'Optional: type the project number or the beneficiary\'s name when the complaint is about a project.',
    'who_is_told' => 'On saving, the city\'s logistics, the M&E team and the project manager receive a notice.',
    'tabs' => ['open' => 'Open', 'new' => 'New', 'answered' => 'Awaiting confirmation', 'closed' => 'Closed', 'all' => 'All'],
    'status' => ['new' => 'New', 'answered' => 'Answered', 'confirmed' => 'Confirmed', 'closed' => 'Closed'],
    'outcomes' => ['solved' => 'Solved', 'will_solve' => 'Will be solved', 'cannot_solve' => 'Cannot be solved'],
    'entered_by' => 'Entered by :name',
    'closed_on' => 'Closed after the project manager confirmed, on :date.',
    'confirm_hint' => 'Confirming accepts the latest answer and closes the complaint.',
    'waiting_solution' => 'The latest answer is "will be solved": the complaint stays open until logistics answers that it is solved or cannot be solved.',
    'added' => 'The complaint was saved and :n people were notified.',
    'replied' => 'The answer was saved and :n people were notified.',
    'closed_said' => 'The answer was confirmed and the complaint closed; whoever entered and answered it was told.',
    'errors' => [
        'body' => 'Write the complaint text (5000 characters at most).', 'area' => 'The area is too long (255 characters at most).', 'date' => 'Enter a valid date, not after today.',
        'project' => 'Choose the project from the list, or leave the box empty.', 'city' => 'Choose a city where you may enter complaints.',
        'outcome' => 'Choose the kind of answer.', 'closed' => 'The complaint is closed and takes no more answers.',
        'confirm' => 'Only an answer that settles the complaint (solved or cannot be solved) can be confirmed, after logistics has answered.',
    ],
    'notice' => [
        'new_title' => 'New complaint', 'new_body' => 'Area: :area. :text',
        'reply_title' => 'Complaint answered', 'reply_body' => 'Answer: :outcome. Complaint: :text',
        'closed_title' => 'Complaint closed', 'closed_body' => 'The project manager confirmed the answer and the complaint is closed: :text',
    ],
];
