<?php

return [
    // M4.11 web attachments: files live on the private disk (storage/app/private), never under public/.
    // Owner decisions of 21 Nov 2026 (docs/delivery/m4-11-attachments.md): jpg/jpeg/png/pdf, 10 MB per file, several per upload;
    // deleting is permanent (row and file), as in the desktop.
    'disk' => 'local',
    'upload' => [
        // The desktop accepted jpg/jpeg/png (and opened pdf); the content is checked, not only the name.
        'types' => ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf'],
        // Meeting documents are download-only. Some text formats have more than one valid fileinfo result.
        'meeting_document_types' => [
            'doc' => ['application/msword'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'odt' => ['application/vnd.oasis.opendocument.text'],
            'rtf' => ['application/rtf', 'text/rtf'],
            'txt' => ['text/plain'],
            'md' => ['text/plain', 'text/markdown'],
            'csv' => ['text/plain', 'text/csv'],
            'tsv' => ['text/plain', 'text/tab-separated-values'],
            'log' => ['text/plain'],
            'json' => ['application/json', 'text/plain'],
            'xml' => ['application/xml', 'text/xml', 'text/plain'],
        ],
        'max_kb' => 10 * 1024,
        'max_files' => 10,
    ],

    // Phase 3 frozen-catalog download path (old routes file, removed). Activation needs an independently verified private
    // catalog and an explicit reviewed owner policy; importing rows or granting projects.view does not enable it.
    'enabled' => false,
    'catalog_path' => null,
    'catalog_sha256' => null,
    'decision_locator' => null,
    'max_bytes' => 128 * 1024 * 1024,
    'chunk_bytes' => 64 * 1024,
    'stores' => [],
];
