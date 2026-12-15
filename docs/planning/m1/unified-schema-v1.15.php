<?php

/*
 * Unified schema v1.15 — X14 restored items, approved 15 December 2026.
 * The unchanged v1.14 definition is inherited; build-schema.php expands and hashes the complete result.
 */
$schema = require __DIR__.'/unified-schema-v1.14.php';
$schema['meta']['version'] = 'unified-v1.15';
$schema['meta'] = array_slice($schema['meta'], 0, 4, true) + [
    'addendum_v1_15' => [
        'status' => 'اعتمده المالك في 15 كانون الأول 2026: «موافق على الملحق، تابع التنفيذ».',
        'reason' => 'X14: المواد المستردة والكميات الجزئية وإعادة الاسترداد والنقل بين المدن؛ docs/planning/x14-restored-items/schema-proposal.md.',
        'changes' => [
            'purchases: عمود جديد' => 'is_historical BOOLEAN NOT NULL DEFAULT false: تسجيل مادة شراء تاريخية ناقصة للمتابعة دون إنشاء صرف جديد؛ يبقى السعر المجهول NULL.',
            'جدولان جديدان' => 'restored_items: دفعات الاسترداد، وrestored_dispositions: التصرف الجزئي بالبيع أو المجاني أو الإتلاف. source_disposition_id يربط إعادة الاسترداد بالتسليم السابق. operation_key وrequest_hash لمنع إعادة الطلب بمدخلات مختلفة، وimport_key وsource_refs للاستيراد التاريخي الأخير بعد اعتماد خريطته.',
        ],
        'unchanged' => 'لا تغيير على أي جدول أو عمود آخر. لا إنشاء دخل أو صرف أو قرض أو قسط من المستردات. لا استيراد تاريخي إلى الإنتاج ضمن اعتماد المخطط.',
    ],
] + array_slice($schema['meta'], 4, null, true);

$schema['tables']['purchases']['columns']['is_historical'] = 'bool';
$schema['tables']['restored_items'] = [
    'group' => 'finance', 'scope' => 'city',
    'addendum' => 'v1.15: جديد — دفعات استرداد المواد من المشاريع وسلسلة إعادة الاسترداد',
    'note' => 'Name, category, purchase price, invoice and original project remain on purchases. source_project_id is the project recovered from in this cycle. Current values are unit prices; currencies SYP/USD. source_disposition_id is added after both new tables exist. import keys and source refs are for the approved final historical import only.',
    'fk_index' => false,
    'indexes' => [['city_id', 'recovered_on'], ['purchase_id', 'source_disposition_id'], ['source_project_id'], ['source_disposition_id']],
    'columns' => [
        'purchase_id' => 'fk:purchases', 'source_project_id' => 'fk:projects', 'source_disposition_id' => 'fk:restored_dispositions|null',
        'quantity' => 'uint', 'recovered_on' => 'date|null', 'description' => 'text|null',
        'current_new_price' => 'dec:15,2|null', 'current_used_price' => 'dec:15,2|null', 'currency' => 'str:3|null', 'priced_on' => 'date|null', 'notes' => 'text|null',
        'operation_key' => 'char:64|unique', 'request_hash' => 'char:64', 'import_key' => 'char:64|null|unique', 'source_refs' => 'json|null', 'lock_version' => 'uint',
    ],
];
$schema['tables']['restored_dispositions'] = [
    'group' => 'finance', 'scope' => 'city',
    'addendum' => 'v1.15: جديد — التصرف الجزئي بالمواد المستردة وربط المشروع المستفيد',
    'note' => 'kind sale/free/destroy; stock is the recovery quantity minus dispositions, not a stored fifth or mixed state. amount is the total tracking-only sale value, not unit price or a financial posting. An existing target_project_id allows later recovery. recipient_name is an external sale/free party, never an unregistered project.',
    'fk_index' => false,
    'indexes' => [['restored_item_id', 'kind'], ['target_project_id'], ['city_id', 'occurred_on']],
    'columns' => [
        'restored_item_id' => 'fk:restored_items', 'kind' => 'enum:sale,free,destroy', 'quantity' => 'uint',
        'target_project_id' => 'fk:projects|null', 'recipient_name' => 'str:255|null', 'amount' => 'dec:15,2|null', 'currency' => 'str:3|null',
        'occurred_on' => 'date|null', 'notes' => 'text|null',
        'operation_key' => 'char:64|unique', 'request_hash' => 'char:64', 'import_key' => 'char:64|null|unique', 'source_refs' => 'json|null',
    ],
];

return $schema;
