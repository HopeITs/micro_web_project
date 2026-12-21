<?php

// X13.5 funding tranches and the balance check.
return [
    'page_intro' => 'The funding tranches of each city: donor, donor group, tranche number and the amount in its currency. Balance = the tranche amount − what the projects linked to it have committed.',
    'intro' => 'The balance is kept in the tranche\'s currency. A project is linked to a tranche at the second tick of the logistics queue; there is no tick without a tranche, and a link above the balance is refused.',
    'city' => 'City', 'donor' => 'Donor', 'group' => 'Donor group', 'number' => 'Tranche number', 'amount' => 'Amount', 'currency' => 'Currency', 'committed' => 'Committed',
    'balance' => 'Balance', 'state' => 'State', 'from' => 'Valid from', 'to' => 'Valid until', 'note' => 'Note', 'validity' => 'Validity', 'projects' => ':n project(s)',
    'search' => 'Tranche number, donor or note', 'none' => 'No tranches', 'none_hint' => 'Add the city\'s first funding tranche.', 'add' => 'Add a tranche', 'edit' => 'Edit', 'edit_title' => 'Edit the tranche',
    'tabs' => ['all' => 'All', 'open' => 'Running', 'near' => 'Balance near zero', 'expired' => 'Expired'],
    'status' => ['ok' => 'Running', 'near' => 'Near zero', 'empty' => 'Used up', 'expired' => 'Expired'],
    'saved_new' => 'Tranche :tranche was added.', 'saved_edit' => 'The changes to tranche :tranche were saved.', 'deleted' => 'The tranche was deleted. No project was linked to it.',
    'confirm_delete' => 'Delete tranche :tranche? A tranche with a linked project is never deleted.', 'delete_yes' => 'Yes, delete',
    'near_banner' => 'Notice for the project manager: :n tranche(s) have a balance of a tenth of their amount or less, or are used up. Review them before linking more projects.',
    'errors' => [
        'donor' => 'Choose the donor.', 'group' => 'This donor group does not belong to the donor.', 'number' => 'Write the tranche number (50 characters at most).', 'number_taken' => 'This tranche number is already used for this donor in the city.',
        'amount' => 'Write a valid amount above zero.', 'currency_pick' => 'Choose the currency.', 'date' => 'Write a valid date.', 'dates' => 'The end date is before the start date.', 'city' => 'Choose a city you manage.',
        'below_committed' => 'The amount cannot go below what the projects have committed (:spent :currency).', 'linked_currency' => 'The currency of a tranche with a linked project cannot change.',
        'linked_delete' => 'A tranche with a linked project cannot be deleted.',
        'tranche' => 'Choose a funding tranche of the project\'s city.',
        'none_in_currency' => 'This city has no funding tranche in :currency, so the final decision cannot be saved now. The project managers were notified to add the tranche; the row keeps waiting for you, so try again after it is added.', 'tranche_needed' => 'Choose the funding tranche this amount is paid from.',
        'currency' => 'The tranche currency (:tranche) differs from the amount\'s currency (:row).',
        'exceeds' => 'The amount (:amount :currency) is more than the tranche balance (:balance :currency). The link was not saved; choose another tranche or ask the project manager to change the tranche.',
    ],
    'tranche' => 'Funding tranche', 'tranche_hint' => 'Only the tranches in the amount\'s currency are listed, with their balance.', 'none_chosen' => '— no tranche —', 'expired' => 'outside its validity',
    'no_tranche_in_currency' => 'No tranche in :currency exists in this city, and the final decision is not saved without one. Trying to save notifies the project managers to add it.',
    'near_warning' => 'The balance of this tranche is :balance :currency, near zero. The project manager is told after saving.',
    'expired_warning' => 'Today is outside this tranche\'s validity dates.',
    'linked' => 'The project was linked to tranche :tranche; balance left: :balance :currency.',
    'near_said' => 'Notice: the tranche balance is near zero; :n project manager(s) were notified.',
    'unlinked' => 'The project was not linked to a funding tranche.',
    'notice' => ['request_title' => 'Needed: add a funding tranche in :currency', 'request_body' => 'The city manager cannot finish the last tick of project :project because there is no tranche in :currency. Add it from the funding tranches page.', 'near_title' => 'A funding tranche balance is near zero', 'empty_title' => 'A funding tranche is used up', 'body' => 'Tranche :tranche (:donor): balance :balance :currency.'],
];
