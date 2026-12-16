<?php

/*
 * Unified schema v1.16 — X13.4 visitor mapping, 16 December 2026.
 * The unchanged v1.15 definition is inherited; build-schema.php expands and hashes the complete result.
 */
$schema = require __DIR__.'/unified-schema-v1.15.php';
$schema['meta']['version'] = 'unified-v1.16';
$schema['meta'] = array_slice($schema['meta'], 0, 4, true) + [
    'addendum_v1_16' => [
        'status' => 'طلبه المالك في 16 كانون الأول 2026: «اعطني جدول للمطابقة (mapping) ... ننسخ الأسماء للويب يوزر ونضيف هالشي بصفحة انشاء اليوزرات».',
        'reason' => 'X13: أسماء الزائرين في الـchecklist (checklist_members) تُربط بحسابات الموقع، فتُستعمل الحسابات بدل القائمة، ولا تظهر الأسماء بالإنكليزية في الأوراق المطبوعة.',
        'changes' => [
            'web_accounts: عمود جديد' => 'display_name_ar (اختياري): الاسم العربي للشخص كما يُطبع في الأوراق. يُنسخ من checklist_members.name_ar عند المطابقة، ويُكتب في صفحة إنشاء الحساب وتعديله.',
            'checklist_members: عمود جديد' => 'account_id (web_accounts، اختياري): الحساب المطابق لهذا الزائر. القيم الموجودة في الـchecklists القديمة تبقى كما هي.',
        ],
        'unchanged' => 'لا تغيير على أي جدول أو عمود آخر ولا على قواعد النقل. لا تُقرأ كلمات السر ولا تُغيَّر.',
    ],
] + array_slice($schema['meta'], 4, null, true);

$schema['tables']['web_accounts']['columns']['display_name_ar'] = 'str:255|null';
$schema['tables']['checklist_members']['columns']['account_id'] = 'fk:web_accounts|null';

return $schema;
