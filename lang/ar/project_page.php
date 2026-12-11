<?php

// صفحة المشروع (إعادة الترتيب، 25 تشرين الثاني 2026).
return [
    'open_person' => 'فتح صفحة الشخص', 'call' => 'اتصال', 'copy' => 'نسخ :what', 'copied' => 'تم النسخ', 'no_applicant' => 'لا يوجد مقدم طلب مسجل لهذا المشروع.',
    'current_state' => 'الحالة الحالية',
    'modules' => 'أقسام المشروع', 'other_sections' => 'أقسام أخرى', 'needs_attention' => 'يحتاج إلى انتباه',
    'next_installment' => 'القسط القادم', 'show_installments' => 'عرض الأقساط (:count)',
    'tabs' => ['label' => 'محتوى المشروع', 'overview' => 'نظرة عامة', 'progress' => 'الحالة والمهام', 'attachments' => 'المرفقات', 'papers' => 'الأوراق', 'story' => 'قصة الموقع'],
    'needs' => [
        'title' => 'ما يلزم لهذه المرحلة', 'done' => 'تم', 'open' => 'لم يتم بعد',
        'full' => 'اكتمال الطلب الكامل', 'checklist' => 'تسجيل قائمة التقييم',
        'donor' => 'تحديد الجهة المانحة للمشروع', 'loan' => 'تسجيل القرض', 'instalments' => 'سداد الأقساط', 'clearance' => 'إرفاق براءة الذمة',
        'of' => ':paid من :total', 'overdue' => '{1} قسط متأخر|{2} قسطان متأخران|[3,10] :count أقساط متأخرة|[11,*] :count قسطاً متأخراً',
        'actions' => ['form' => 'فتح النموذج', 'checklist' => 'فتح القائمة', 'tasks' => 'عرض المهام', 'finance' => 'فتح المالية', 'attachments' => 'إضافة مرفقات'],
        // X7: drawer. Three items completed in a side drawer without leaving the page.
        'drawer' => [
            'open_task' => 'تسجيل الإنجاز', 'open_clearance' => 'إرفاق الملف', 'open_donor' => 'اختيار الجهة',
            'task_title' => 'تسجيل إنجاز مهمة', 'task_done' => 'أُنجزت هذه المهمة', 'task_date' => 'تاريخ الإنجاز',
            'task_date_hint' => 'يُسجَّل تاريخ اليوم، كما في قسم المهام.', 'task_required' => 'ضع علامة على «أُنجزت هذه المهمة» قبل الحفظ.', 'task_saved' => 'سُجّل إنجاز المهمة.',
            'clearance_title' => 'إرفاق براءة الذمة', 'clearance_file' => 'ملف براءة الذمة', 'clearance_note' => 'يُحفظ الملف بنوع «براءة ذمة» في مرفقات المشروع. إرفاقه لمشروع ممول ينقله إلى «منتهي».',
            'donor_title' => 'اختيار الجهة المانحة', 'donor' => 'الجهة المانحة', 'donor_required' => 'اختر الجهة المانحة.', 'donor_saved' => 'حُفظت الجهة المانحة.',
            'save' => 'حفظ', 'cancel' => 'إلغاء', 'close' => 'إغلاق',
        ],
    ],
    'attention' => [
        'title' => 'يحتاج إلى انتباهك',
        'overdue' => '{1} قسط واحد متأخر بقيمة :money|{2} قسطان متأخران بقيمة :money|[3,10] :count أقساط متأخرة بقيمة :money|[11,*] :count قسطاً متأخراً بقيمة :money',
        'national' => 'الرقم الوطني لمقدم الطلب غير مسجل.',
        'mobile' => 'موبايل مقدم الطلب غير مسجل.',
        'attachments' => 'لا توجد مرفقات لهذا المشروع.',
        'actions' => ['finance' => 'افتح المالية', 'installments' => 'عرض القرض', 'person' => 'تعديل بيانات الشخص', 'attachments' => 'إضافة مرفقات'],
    ],
    'tile' => [
        'loan' => 'القرض :money', 'paid' => 'مدفوع :percent%', 'next_due' => 'القسط القادم :date', 'last' => 'الأحدث :date',
        'visits' => '{0} لا زيارات بعد|{1} زيارة واحدة|{2} زيارتان|[3,10] :count زيارات|[11,*] :count زيارة',
        'cases' => '{0} لا حالات مسجلة|{1} حالة واحدة|{2} حالتان|[3,10] :count حالات|[11,*] :count حالة',
        'purchases' => '{0} لا مواد مسجلة|{1} مادة واحدة|{2} مادتان|[3,10] :count مواد|[11,*] :count مادة',
        'checklist_done' => 'محفوظة', 'checklist_none' => 'لم تُعبّأ بعد',
        'executive_none' => 'لا ملف بعد', 'executive_has' => 'الملف مسجل', 'executive_number' => 'ملف رقم :number',
        'annex_done' => 'معبّأ', 'annex_none' => 'لم يُعبّأ بعد',
    ],
    'papers' => [
        'button' => 'الأوراق والطباعة', 'title' => 'أوراق المشروع', 'search' => 'ابحث عن ورقة…', 'recent' => 'استخدمتها مؤخراً', 'none' => 'لا توجد ورقة مطابقة.',
        'entry' => 'إدخال بيانات', 'new_tab' => 'تُفتح للطباعة في نافذة جديدة',
        'groups' => ['application' => 'الاستمارة والملف', 'consents' => 'الموافقات', 'finance' => 'الأوراق المالية والقانونية', 'purchasing' => 'المشتريات والبيع'],
    ],
];
