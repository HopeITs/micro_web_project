<?php

return [
    'tab' => 'Website story',
    'status' => ['new' => 'Not written yet', 'draft' => 'Draft', 'sent' => 'Sent to the website', 'returned' => 'Returned with notes'],
    'on_website' => 'The project is online on the website',
    'facts' => ['name' => 'Project', 'owner' => 'Beneficiary', 'category' => 'Category', 'donor' => 'Donor', 'funded' => 'Funded on'],
    'loss_story' => 'Loss story from the application (for reference, not published)',
    'fields' => ['story' => 'Story and hardship', 'skills' => 'Skills and experience', 'governorate' => 'Governorate on the website', 'latitude' => 'Latitude', 'longitude' => 'Longitude'],
    'governorates' => ['aleppo' => 'Aleppo', 'idleb' => 'Idlib', 'latakia' => 'Latakia', 'tartus' => 'Tartus'],
    'progress' => ['title' => 'On the website dashboard', 'none' => 'Waiting for the dashboard to take it', 'translating' => 'Being translated', 'translated' => 'Translated, waiting for the check', 'checked' => 'Checked, waiting to be published', 'published' => 'Published', 'english' => 'The English text as it stands on the dashboard (read only)', 'name' => 'Name', 'story' => 'Story', 'skills' => 'Skills'],
    'here' => 'My current location', 'no_position' => 'The location could not be read. Type the coordinates.',
    'save' => 'Save draft', 'send' => 'Send to the website', 'reopen' => 'Open again for editing', 'confirm_send' => 'Send the story to the website? It is locked after sending.',
    'saved' => 'Saved.', 'sent' => 'Sent.',
    'errors' => [
        'locked' => 'The story has been sent. Open it again before editing.', 'long' => 'The text is longer than 5000 characters.', 'coordinate' => 'This is not a valid coordinate.',
        'both' => 'Enter both latitude and longitude.', 'required' => 'Write the story before sending.', 'governorate' => 'Choose the governorate.',
    ],
];
