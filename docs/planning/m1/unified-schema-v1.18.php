<?php

/*
 * Unified schema v1.18 — X15 dynamic instalments and collective waivers, 17 December 2026.
 * The unchanged v1.17 definition is inherited; build-schema.php expands and hashes the complete result.
 */
$schema = require __DIR__.'/unified-schema-v1.17.php';
$schema['meta']['version'] = 'unified-v1.18';
$schema['meta'] = array_slice($schema['meta'], 0, 4, true) + [
    'addendum_v1_18' => [
        'status' => 'اعتمده المالك في 17 كانون الأول 2026 («غير ذلك موافق على الخطة. نفذ»)، مع تعديل: لا جدول رسائل؛ أرقام الجوال تُصدَّر بملف Excel (الصفر محفوظ) ويُرسَل الملف بالبريد إلى IT.',
        'reason' => 'X15: القسط له حالتان فقط (مدفوع/غير مدفوع)، فلا يعبّر عن الإعفاء أو الإلغاء أو التأجيل. docs/planning/x15-installments/plan.md.',
        'changes' => [
            'loan_installments: خمسة أعمدة جديدة (كلها اختيارية)' => 'adjustment (waived أو canceled؛ فارغ = قسط عادي مدفوع أو مستحق حسب is_paid)، kind (makeup قسط تعويضي، split باقي دفعة جزئية؛ فارغ = عادي)، origin_id (القسط الذي يحل هذا مكانه)، original_due_on (التاريخ قبل التأجيل)، waiver_id (الإعفاء الذي أعفى القسط أو أنشأه). القيم الموجودة تبقى كما هي.',
            'installment_waivers: جدول جديد (مدينة)' => 'إعفاء واحد لكل مدينة: scope (city أو group أو project)، donor_group_id، project_id، period_from، period_to، reason، message_text (نص الرسالة الذي يحدده مدير المحافظة)، notify_email (بريد IT لإرسال القائمة)، notified_at، created_by_account_id، applied_at، reverted_at، reverted_by_account_id.',
        ],
        'privacy' => 'لا يُخزَّن أي رقم جوال أو رقم وطني في الجدولين: القائمة تُولَّد وقت التصدير فقط لمن يملك people.manage في المدينة، ولا تُحفظ نسخة منها.',
        'unchanged' => 'لا تغيير على أي جدول أو عمود آخر ولا على قواعد النقل.',
    ],
] + array_slice($schema['meta'], 4, null, true);

$schema['tables']['loan_installments']['columns'] += [
    'adjustment' => 'enum:waived,canceled|null',
    'kind' => 'enum:makeup,split|null',
    'origin_id' => 'fk:loan_installments|null',
    'original_due_on' => 'date|null',
    'waiver_id' => 'fk:installment_waivers|null',
];

$schema['tables']['installment_waivers'] = ['group' => 'finance', 'scope' => 'city', 'addendum' => 'v1.18: جديد — الإعفاء الجماعي أو الفردي من الأقساط (X15)', 'columns' => [
    'scope' => 'enum:city,group,project', 'donor_group_id' => 'fk:donor_groups|null', 'project_id' => 'fk:projects|null',
    'period_from' => 'date', 'period_to' => 'date', 'reason' => 'str:255', 'message_text' => 'text|null',
    'notify_email' => 'str:255|null', 'notified_at' => 'datetime|null',
    'created_by_account_id' => 'fk:web_accounts|null', 'applied_at' => 'datetime|null', 'reverted_at' => 'datetime|null', 'reverted_by_account_id' => 'fk:web_accounts|null',
]];

return $schema;
