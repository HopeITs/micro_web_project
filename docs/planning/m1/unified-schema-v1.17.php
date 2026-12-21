<?php

/*
 * Unified schema v1.17 — X12 website story export view, 17 December 2026.
 * No table or column changes: the unchanged v1.16 definition is inherited; this addendum only declares the read-only database view
 * `website_story_export`, which the website dashboard reads. build-schema.php expands and hashes the complete result.
 */
$schema = require __DIR__.'/unified-schema-v1.16.php';
$schema['meta']['version'] = 'unified-v1.17';
$schema['meta'] = array_slice($schema['meta'], 0, 4, true) + [
    'addendum_v1_17' => [
        'status' => 'طلبه المالك في 17 كانون الأول 2026: «ابنيه للفيو».',
        'reason' => 'X12: داشبورد الموقع يقرأ القصص المرسلة من المايكرو بمستخدم قراءة فقط، بدون API وبدون أن يكتب أحد بقاعدة الآخر (docs/planning/x12-website-link/dashboard-handoff.md).',
        'changes' => [
            'view website_story_export (لا جدول جديد)' => 'سطر لكل قصة بحالة sent: المدينة والرقم والمحافظة، اسم المشروع، أجزاء اسم صاحب المشروع، سنة الميلاد، عدد أفراد الأسرة، التصنيف والمانح (عربي وإنكليزي)، حالة المشروع وهل هو ممول، تاريخ التمويل، القصة والمهارات، الإحداثيات، تاريخ الإرسال وآخر تعديل.',
        ],
        'privacy' => 'لا رقم وطني ولا موبايل ولا عنوان ولا أي مرفق في الـ view. قراءة فقط.',
        'data' => 'القصة والمعاناة صارا حقلاً واحداً (القرار نفسه): الترحيل يضم نص website_stories.suffering إلى القصة ويفرّغه، والعمود يبقى كما هو.',
        'unchanged' => 'لا تغيير على أي جدول أو عمود ولا على قواعد النقل.',
    ],
] + array_slice($schema['meta'], 4, null, true);

return $schema;
