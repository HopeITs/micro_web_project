<?php

/*
 * Unified schema v1.14 — v1.13 plus the follow-up path, team agenda, queues, funding tranches and complaints (X13).
 *
 * One database, clean tables shared by all cities. Generated outputs: unified-schema-v1.json
 * (machine spec with SHA-256) and m1-schema-review.html (review page). After approval this file
 * drives the M2 migrations and the M3 transfer tool.
 *
 * Scopes (standard columns added by the generator):
 *   city        id BIGINT PK, city_id FK cities, legacy_id INT NULL, UNIQUE(city_id, legacy_id),
 *               created_at, updated_at, deleted_at
 *   lookup      id, name_ar, name_en, sort_order, is_active, created_at, updated_at
 *               (legacy ids of every city resolve through lookup_legacy_map; values merged by name)
 *   city_lookup lookup + city_id (values that belong to one city: streets, priests, members)
 *   global      id, created_at, updated_at
 *   existing    table already built in the current web app; kept as is (M1.5)
 *
 * Column syntax: 'type|flag|flag'. Types: str:N, text, int, uint, smallint, tinyint, bool, date,
 * datetime, dec:P,S, enum:a,b, json, char:N, fk:<table>. Flags: null, unique, index,
 * src:<Column> or src:<table>.<Column>, tx:<transform>.
 * Transforms: trim, bool01 (0/1 or text yes/no -> bool), date (invalid/zero -> null, kept in
 * legacy note), lookup (legacy id -> lookup_legacy_map), project (MicroProject_ID -> projects.id),
 * person, account (legacy user id -> web account via account_legacy_links), money, sex,
 * stage (ApplicationState -> enum), file (BLOB/FTP path -> private storage).
 */

return [
    'meta' => [
        'version' => 'unified-v1.14',
        'database' => 'one MySQL 8.4 / MariaDB 10.11 database, utf8mb4',
        'cities' => [
            ['code' => 'ALP', 'name_ar' => 'حلب', 'name_en' => 'Aleppo', 'legacy_database' => 'hcsyria_micro', 'notes' => 'hcsyria_micro_id is an old Aleppo copy and is not imported separately'],
            ['code' => 'DAM', 'name_ar' => 'دمشق', 'name_en' => 'Damascus', 'legacy_database' => 'hcsyria_micro_d'],
            ['code' => 'HMS', 'name_ar' => 'حمص', 'name_en' => 'Homs', 'legacy_database' => 'hcsyria_micro_h'],
            ['code' => 'LAT', 'name_ar' => 'اللاذقية', 'name_en' => 'Latakia', 'legacy_database' => 'hcsyria_micro_l'],
            ['code' => 'WAD', 'name_ar' => 'الوادي', 'name_en' => 'AlWadi', 'legacy_database' => 'hcsyria_micro_w'],
        ],
        'project_number' => [
            'column' => 'projects.project_number (INT UNSIGNED), UNIQUE(city_id, project_number)',
            'imported' => 'keeps the original MP_ID of its city unchanged',
            'suggest' => 'the form shows the next number of the selected city: max(sequence.next_number, MAX(project_number)+1)',
            'edit' => 'the user may type another number; it must be unused in the same city',
            'save' => 'inside one transaction: lock the city row of project_number_sequences, check the number, insert, then next_number = max(next_number, saved + 1); a duplicate returns a validation error with the next free number',
            'display' => '<city code>-<number>, e.g. DAM-2354; search accepts DAM-2354, dam2354 or 2354 (within the permitted cities)',
            'internal' => 'every reference uses projects.id (BIGINT); the number is never a foreign key',
            'floors' => 'after import next_number = MAX(project_number)+1 per city (M3.5)',
        ],
        'other_numbers' => 'Pay_ID, ExeF_ID, visit and M&E visit ids become internal ids; the original value stays in legacy_id. ExeF_No (the paper executive-file number) stays as typed text.',
        'addendum_v1_14' => [
            'status' => 'اعتمده المالك في 14 كانون الأول 2026 («موافق، ابدأ»).',
            'reason' => 'X13: مسار المتابعة وأجندة الفريق وطابورا المحامي واللوجستي ودفعات التمويل والشكاوى (فكرة أداة غابي): docs/planning/x13-follow-up-and-agenda/plan.md.',
            'changes' => [
                'projects: عمود جديد' => 'responsible_account_id (web_accounts، اختياري): المتطوع المسؤول، يُطلب عند «قيد الدراسة».',
                'جداول جديدة' => 'follow_steps، project_follow_steps، legal_queue_items، logistics_queue_items، funding_tranches، activity_kinds، activities، activity_assignees، monthly_targets، monthly_report_notes، complaints، complaint_replies.',
            ],
            'unchanged' => 'لا تغيير على أي جدول أو عمود آخر، ولا على قواعد النقل. project_tasks وtask_definitions تبقى كما هي حتى تُحذف اللوحة القديمة بقرار لاحق.',
        ],
        'addendum_v1_13' => [
            'status' => 'اعتمده المالك في 11 كانون الأول 2026 («موافق، ابني التبويب»).',
            'reason' => 'قصة المشروع لموقع المؤسسة: docs/planning/x12-website-link/plan.md.',
            'changes' => [
                'جدول جديد website_stories' => 'سطر لكل مشروع: القصة، المعاناة، المهارات، خط العرض والطول، محافظة الموقع، الحالة، ملاحظات الإرجاع، تاريخ الإرسال. لا يكرر أي معلومة موجودة.',
            ],
        ],
        'addendum_v1_12' => [
            'status' => 'طلبه المالك في 11 كانون الأول 2026: «تدريب سوشل ميديا متل الإداري».',
            'reason' => 'ملاحظات فادي على Checklist.',
            'changes' => [
                'checklists: خمسة أعمدة جديدة' => 'has_social_media_training، social_media_trainer، social_media_training_place، social_media_training_date، social_media_training_result (كلها اختيارية، بلا مصدر في برنامج المكتب).',
            ],
        ],
        'addendum_v1_11' => [
            'status' => 'اعتمده المالك في 8 كانون الأول 2026 («موافقة على جدول مكتبي»).',
            'reason' => 'X11 «مكتبي» القابل للترتيب: docs/planning/x11-my-desk/proposal.md.',
            'changes' => [
                'desk_layouts: جدول جديد' => 'account_id (web_accounts، فريد)، layout (JSON: مفاتيح البطاقات بترتيبها وهل هي مخفية)، created_at، updated_at.',
            ],
        ],
        'addendum_v1_9' => [
            'status' => 'اعتمده المالك في 1 كانون الأول 2026 («نعم، أعتمده»): الجدول وقواعده الأربع كما في docs/planning/x6-simple-ui/reports-plan.md §3.',
            'reason' => 'X6.3 صفحة «التقارير»: التقرير صفحات فيها نص يكتبه المستخدم، وقاعدة saved_views تمنع النص الحر وتحمل تعريف جدول واحد فقط.',
            'changes' => [
                'reports: جدول جديد' => 'account_id (web_accounts)، name (160)، template_key (32، اختياري)، params (JSON: معرّفات المدن ومدى السنوات)، pages (JSON: الصفحات بترتيبها)، is_shared، lock_version، created_at، updated_at. فريد (account_id, name) وفهرس (is_shared).',
            ],
            'rules' => [
                'المشاركة: التقرير المشترك يراه من يملك صفحة التقارير قراءةً فقط، بأرقام مدنه وصلاحياته، وله أن ينسخه. التعديل والحذف لصاحبه فقط.',
                'النص الحر: يُحفظ كما كُتب، ويُرفض الحفظ إذا احتوى رقماً من 11 خانة (رقم وطني) أو رقم موبايل.',
                'الإنشاء والتعديل والحذف والتنزيل تُسجَّل في سجل الأحداث.',
                'الجداول المحورية المفردة تبقى في saved_views كما هي.',
            ],
            'privacy' => 'pages تحمل نص المؤلف وتعريف البيانات (المصدر ومفاتيح الحقول ومعرّفات القوائم) دون أي قيم محسوبة أو سجلات.',
            'city_scoping' => 'لا عمود city_id: القيم تُحسب وقت العرض ضمن مدن من يعرض التقرير وصلاحياته.',
            'unchanged' => 'لا تغيير على أي جدول أو عمود أو فهرس آخر، ولا على قواعد النقل.',
        ],
        'addendum_v1_8' => [
            'reason' => 'قرار المالك (26 تشرين الثاني 2026): البرنامج يخزن حالة العمل Yes وNo وNO، والموقع يقرأها yes/no، فلم يتعرف على العمل الحالي في السجلات المنقولة.',
            'changes' => ['person_work_experiences.status' => 'تُنقل yes أو no بأحرف صغيرة؛ أي قيمة أخرى تبقى كما هي وتُسجّل.'],
            'unchanged' => 'لا تغيير على أي جدول أو عمود.',
        ],
        'addendum_v1_7' => [
            'reason' => 'تجربة النقل M5 على نسخ 25 تشرين الثاني 2026 كشفت قواعد نقل خاطئة أو ناقصة. قرارات المالك في 25 تشرين الثاني 2026.',
            'changes' => [
                'آراء الـ checklist تُربط بعمود Index لا برقم القائمة' => 'البرنامج يخزن «مع»=1 و«ضد»=0 و«N/A»=-1 (CheckList_Form.cs:621، CheckList.cs:542). القاعدة السابقة حوّلت «مع» إلى N/A وأفرغت «ضد» و«N/A».',
                'kobo_sync_conflicts: visit_id ← me_visit_id (me_visits)' => 'رقم الزيارة في تعارضات Kobo هو رقم زيارة متابعة M&E (KoboConflictImport.cs:61، KoboConflictReview.cs:90).',
                'زوار الزيارات الذين حُذف مستخدمهم' => 'يُحفظون باسم مستخدم بديل «مستخدم محذوف» لكل مدينة (معطّل، بلا كلمة مرور ولا أدوار) بدل إسقاط السجل (53 سجلاً).',
                'تاريخا إنشاء وتعديل سجلات Kobo ولقاءات المهن' => 'يُنقلان من المصدر بدل تاريخ يوم النقل.',
                'المستخدمون خارج الخدمة' => 'لا تُنقل لهم أي أدوار أو صلاحيات، حتى لو بقيت لهم أعلام مهام (4 مستخدمين).',
                'دمج القوائم' => 'تُدمج القيم فقط إذا تطابق الاسم والقائمة الأم وكل الخصائص المنقولة (العلامة، النوع، الحدود).',
                'إجابات الزيارات' => 'القيمة 0 إجابة فعلية وتُنقل.',
                'checklist لكل مستفيد' => 'الـchecklist يتبع المستفيد (person_id) كما في البرنامج؛ الموقع يعرض ويضيف checklist لكل مستفيد في المشروع. لا تغيير على الأعمدة.',
            ],
            'unchanged' => 'لا تغيير على أي جدول أو عمود آخر.',
        ],
        'addendum_v1_6' => [
            'status' => 'مسودة — بانتظار موافقة المالك. لا تُنفَّذ migrations قبلها، وdatabase/schema/approved.php يبقى على v1.5.',
            'reason' => 'قرارات المالك (21 تشرين الثاني 2026، M4.20 الأوراق الرسمية): طباعة كل أوراق البرنامج من الموقع مُعبّأة من البيانات. الأوراق القانونية (سند الأمانة، الصكوك، العقود، براءة الذمة) والمشتريات تحتاج بيانات ليست في المخطط: هوية غير السوري، بيانات الفرع وأصحاب التواقيع، وجداول خاصة لكل نوع.',
            'changes' => [
                'people: إضافة 6 أعمدة اختيارية' => 'nationality (syrian أو other؛ الفارغ يُعامل سورياً) يختار منها البرنامج نسخة الورقة (سوري / لغير السوريين)؛ id_document_type وid_document_number (جواز أو إقامة لغير السوري)؛ id_issue_text (المنح، الخانة التي تطبعها أوراق السوريين)؛ identity_info_1 وidentity_info_2 (السطران الحران اللذان تطبعهما نسخ غير السوريين بدل الرقم الوطني والقيد والأب والأم).',
                'city_paper_settings: جدول جديد (صف واحد لكل مدينة)' => 'عنوان الفرع عربي/إنجليزي، الهاتفان، هاتف الشكاوى، أيام الدوام وساعاته، ملاحظات. تُطبع في ترويسة وتذييل كل ورقة، ويعدّلها المدير. إدلب تطبع عنوان حلب (جزء من حلب) والوادي عنوان الوادي بعد أن يدخله المالك.',
                'city_paper_signatories: جدول جديد' => 'أصحاب التواقيع لكل مدينة حسب الدور: المدير، مدير المشاريع الصغيرة، المدير المالي، مسؤول المشتريات، والممثل القانوني للمركز (الاسم والأب والأم والتولد والقيد والرقم الوطني والمنح) مع فترة صلاحية. تُطبع أسماؤهم وهوية الممثل القانوني في السند والصكوك والعقود وبراءة الذمة.',
                'project_vehicles، project_solar_systems، project_equipment_items: جداول جديدة' => 'بيانات المركبة (اللوحة، الشاسيه، المحرك، الصنع، الطراز، السنة، اللون، مكان التسجيل، ملاحظة التحقق من الملكية)، منظومة الطاقة الشمسية (الوصف، عدد الألواح واستطاعتها، المبدّلة، البطاريات)، وبنود المعدات (الاسم، الماركة، الرقم التسلسلي، الكمية، الحالة جديد/مستعمل، السعر)، كلها مرتبطة بالمشروع وبسطر المشتريات اختيارياً. تغذّي صكوك الإقرار الخمسة وعقد بيع السيارة.',
                'project_deed_terms: جدول جديد' => 'شروط الصك لكل مشروع ونوع صك (عدد وآلات، زراعي، طاقة شمسية، شمسية زراعي، مركبات): مدة السماح بالأشهر، نسبة الاسترداد، بداية القسط الموسمي، قيمة الأدوية الزراعية، شهر وسنة التسليم.',
                'sale_contracts، partnership_contracts: جدولان جديدان' => 'عقدا البيع (نوع: مركبة أو معدات): البائع وبياناته، موضوع العقد، السعر والعملة، تاريخ التوقيع، تاريخ وساعة التسليم، المكان المختار للتبليغ، الشاهدان. وعقد المحاصة: الغرض، المعدات الممولة، العمل، المدة بالأشهر، البداية والنهاية، فترة توزيع الربح.',
                'purchase_requests، purchase_request_items، price_quotes، price_quote_items: جداول جديدة' => 'طلب المشتريات (التاريخ؛ المادة، النوع، العدد، حالة المادة جديدة/مستعملة) وقائمة عرض الأسعار (المورّد والتاريخ؛ البند والعدد وسعر الوحدة).',
                'equipment_receipts، equipment_returns، equipment_return_items: جداول جديدة' => 'تعهد استلام المعدات (تاريخ الاستلام)، ومرتجع المعدات والبضائع (تاريخ الإرجاع؛ لكل بند الاسم والماركة والرقم التسلسلي والحالة الفنية والملاحظات).',
                'disbursement_requests: جدول جديد' => 'طلب الصرف: رقم الطلب وتاريخه، مبلغ الحجز، المبلغ الإضافي وسببه. باقي حقوله تُحسب من الطلب والقرض والفواتير الموجودة.',
                'skills_tests، skills_test_stages: جدولان جديدان' => 'نموذج فحص الخبرة: التاريخ والمجال والمهني المسؤول واسم المتطوع ومستوى الخبرة وثلاث ملاحظات، وتسع مراحل عمل لكل منها قادر/غير قادر وملاحظة. يرتبط بالـChecklist اختيارياً.',
            ],
            'rules' => 'كل جدول جديد بنطاق المدينة (city_id، legacy_id، created_at، updated_at، deleted_at). الحذف ناعم، وكل تعديل يُسجَّل في سجل الأحداث بتفاصيل v1.3. لا مصدر نقل لأي منها: تبدأ فارغة ولا يمسّها استيراد البرنامج القديم.',
            'not_included' => 'لم تُضف أعمدة نوع عمل ودخل أفراد العائلة (G8)، ولا جداول التدريب والدورات (G9): أوراق حضور التدريب والدورة تُطبع بأسماء مشاريع مختارة دون حفظ، كما قرر المالك.',
            'unchanged' => 'كل الجداول والأعمدة الأخرى كما في v1.5، ولا تغيير على قواعد النقل.',
        ],
        'addendum_v1_5' => [
            'status' => 'مسودة — بانتظار موافقة المالك. لا تُنفَّذ migrations قبلها، وdatabase/schema/approved.php يبقى على v1.4.',
            'reason' => 'خطة البحث الذكي (docs/planning/smart-search-plan-2026-11.md): المرحلة 1 تحتاج حفظ العروض والتقارير المفلترة لكل مستخدم، والمرحلة 4 تحتاج سجل تدقيق لاستعلامات الذكاء الاصطناعي مع حد استخدام يومي لكل مستخدم.',
            'changes' => [
                'saved_views: جدول جديد' => 'عرض أو تقرير محفوظ لحساب موظف: account_id (web_accounts)، dataset (projects/people/installments/report…)، kind (view|report)، name، spec (JSON: فلاتر وترتيب وتجميع ومقاييس)، columns (JSON اختياري)، is_shared، is_default، created_at، updated_at. الفهرس (account_id, dataset). الاسم فريد لكل (حساب، dataset، kind). بدون حذف ناعم: الحذف نهائي لأنه ملك المستخدم.',
                'ai_queries: جدول جديد' => 'سجل إلحاقي (append-only) لكل استعلام ذكاء اصطناعي: account_id، dataset، prompt (بعد حجب الرقم الوطني والأسماء محلياً قبل الحفظ والإرسال)، spec (JSON اختياري: المواصفة الناتجة)، status (ok|rejected|error)، model، input_tokens، output_tokens، duration_ms، created_at. الفهرس (account_id, created_at) للحد اليومي.',
            ],
            'privacy' => 'saved_views.spec وcolumns تحفظ مفاتيح الحقول ومعرّفات القوائم (lookup ids) فقط؛ لا بيانات شخصية ولا نصوص بحث حرة ولا أرقام وطنية. ai_queries.prompt لا يُحفظ إلا بعد الحجب المحلي.',
            'city_scoping' => 'لا عمود city_id في الجدولين: النتائج تُحسب دائماً وقت التنفيذ ضمن مدن المستخدم المصرَّح بها وقدراته (account_city_capabilities)، فالعرض المشترك (is_shared) يشارك الفلتر لا البيانات، ولا يُظهر لمشاهده أكثر مما يحق له.',
            'unchanged' => 'كل الجداول والأعمدة الأخرى كما في v1.4. is_default: عرض افتراضي واحد على الأكثر لكل (حساب، dataset، kind) يُفرض في التطبيق.',
        ],
        'addendum_v1_4' => [
            'reason' => 'قرار المستخدم (21 تشرين الثاني 2026): صفحة الدخول تحتاج زر «تذكرني» يُبقي المستخدم مسجلاً على جهازه، مع الدخول بايميل المؤسسة @hcsyria.org.',
            'changes' => [
                'web_accounts: إضافة remember_token (نص 100، اختياري)' => 'رمز «تذكرني» القياسي في Laravel. يُكتب عند الدخول مع تفعيل «تذكرني» ويُغيَّر عند الخروج وعند تغيير أو استعادة كلمة المرور، فتُلغى كل الأجهزة المتذكَّرة. لا يُنقل من برنامج سطح المكتب.',
            ],
            'unchanged' => 'لا تغيير على أي جدول أو عمود آخر. الايميل موجود أصلاً (web_accounts.email فريد)، واستعادة كلمة المرور تستخدم account_password_resets الموجود.',
        ],
        'addendum_v1_3' => [
            'reason' => 'قرار المستخدم (21 تشرين الثاني 2026، M4.19): سجل الأحداث في الموقع يجب أن يشرح ما الذي تغيّر كما يفعل سجل برنامج سطح المكتب، لا نوع الحدث والسجل المعني فقط.',
            'changes' => [
                'account_audit_events: إضافة details (JSON، اختياري)' => 'لأحداث التعديل فقط (إضافة، تعديل، حفظ، حذف، تغيير حالة): قائمة الحقول التي تغيّرت بالشكل {"fields":[{"field":"mobile","before":"0933…","after":"0944…"}]}. حتى 60 حقلاً، وكل قيمة حتى 200 حرف (الأطول يُقص ويُعلَّم). أحداث الاطلاع والدخول تبقى بدون تفاصيل.',
                'ما لا يُحفظ أبداً' => 'كلمات المرور وبصماتها، الرموز (tokens)، كلمات المرور المؤقتة، محتوى المسودات المشفرة، ومحتوى الملفات المرفقة. الرقم الوطني يُسجَّل "تغيّر" فقط بدون القيمتين.',
                'من يقرأها' => 'نفس من يقرأ السجل: من يحمل accounts.manage في مدينة الحدث (قرار 20 تشرين الثاني). السجل يبقى للإضافة فقط، لا تعديل ولا حذف.',
            ],
            'unchanged' => 'لا تغيير على أي جدول أو عمود آخر، ولا على قواعد النقل. السجل القديم desktop_activity_log يبقى كما هو للقراءة فقط.',
        ],
        'addendum_v1_2' => [
            'reason' => 'نقل قواعد المدن الخمس الحقيقية (M3) كشف أربعة أخطاء ربط وحقولاً أقصر من الداتا الحقيقية. كل ملاحظة تم التحقق منها في كود برنامج سطح المكتب.',
            'changes' => [
                'person_educations: education_grade_id ← education_level_id (education_levels)' => 'العمود Level_ID في تعليم الشخص هو الحالة الدراسية (متوقف/متخرج/طالب/غير متعلم). البرنامج يملؤه من جدول educationlevel (Application_New_Form.cs:864) والبحث يربطه به (Search_Form.cs:2313). في v1.1 ربطناه بجدول مستويات الحاجة A/BP/BF/C بالخطأ: تطابقت الأرقام صدفةً في حمص والوادي (قيم خاطئة بصمت) وفشلت في باقي المدن (3,972 سجلاً).',
                'حذف جدول education_grades (لا يُنقل جدول level)' => 'جدول level (A, BP, BF, C) غير مستخدم في أي مكان من كود البرنامج.',
                'checklists: professional_test_account_id ← professional_tester_id (checklist_members)' => 'فاحص الاختبار المهني يُختار من قائمة زوار الـChecklist (CheckList_Form.cs:305-335) وليس من المستخدمين. نفس الأرقام موجودة في الجدولين، فكان v1.1 سيعرض اسم شخص خاطئ.',
                'web_notices: إضافة legacy_pay_key' => 'البرنامج يخزن رموز الإشعارات في Pay_ID عندما لا يكون قسطاً: ‎-21 زيارات Kobo، ‎-3 مشتريات، ‎-10 Trophy، ‎-1199 ملف تنفيذي، ‎-1000…-1039 دفعات تغيير حالة. حوالي 279,000 إشعار تحمل رمزاً، والبرنامج يعتمد عليها.',
                'أطوال الحقول: الرقم الوطني والموبايل والهاتف 30←60، سنوات العمل 100←255، نوع سجل البرنامج 100←255' => 'أطول القيم الحقيقية: 50 و38 و32 و50 و102 و200 حرفاً. بدون التعديل كانت 3,658 قيمة ستُقص.',
            ],
        ],
        'addendum_v1_1' => [
            'reason' => 'the account tables marked existing in v1 had foreign keys to the removed layers (web_principals, sources, op_task, op_microproject); they are now defined explicitly with links to the unified tables',
            'removed_tables' => ['web_principals' => 'يحل محله legacy_staff_users', 'principal_capabilities' => 'صلاحيات لكل مصدر؛ يحل محلها account_city_capabilities', 'source_publications' => 'نشر نسخة مصدر؛ لا حاجة له مع قاعدة واحدة'],
            'unchanged' => 'account_city_capabilities, account_city_roles, account_password_resets, account_audit_events keep their columns',
            'data_and_rules' => 'no business data, permission rule or transfer rule changes',
        ],
        'deletes' => 'business rows are soft-deleted (deleted_at) by permitted roles and audited; hard delete only by administrators',
        // M1.6 — transfer rules, checked against the restored 19 Nov sources (Aleppo 22 Oct).
        'transforms' => [
            'trim' => 'leading/trailing spaces removed; empty string -> null',
            'bool01' => '1/0, YES/Yes/NO/No, Paid/Not Paid -> true/false; anything else -> null + migration_exceptions',
            'date' => 'valid dates kept; null, zero or before 1900 -> null + migration_exceptions (desktop "set later" values keep their original text there)',
            'sex' => 'ذكر -> male, أنثى -> female; empty (1,532 people) -> null; 3 malformed values -> null + exception',
            'stage' => 'ApplicationState zero -> preliminary (1,114), project -> full (9,405)',
            'currency' => 'loan Currency SP -> SYP, USD -> USD (3,065 / 40 loans)',
            'money' => 'float/double -> DECIMAL(15,2), rounded half-up; any change above 0.005 is recorded',
            'lookup' => 'per city, legacy id -> unified lookup through lookup_legacy_map. Values merge only when the normalised Arabic name (trim, unify ي/ى, ة/ه, alef forms), the parents and every transferred attribute are equal; an empty English name is filled from a later city, a different one is recorded. Same id with different names in different cities is normal (for example 87 of 100 street ids) and is resolved per city',
            'yes_no' => 'Yes/No in any letter case -> yes/no; another value is kept and recorded',
            'opinion_index' => 'person_checklistmembers.Opinion holds checklist_opinion.Index (1 in favour, 0 against, -1 N/A), not its ID; it resolves through the city list to the unified opinion',
            'project' => 'MicroProject_ID -> projects.id of the same city',
            'person' => 'Person_ID -> people.id of the same city',
            'account' => '(city, legacy UserID) -> web account through account_legacy_links; an unmapped user keeps null plus the legacy id in migration_exceptions',
            'file' => 'image.image_NewPath: file copied from the city FTP folder to private storage (M5.4); file.File_Content (Aleppo, 32 rows) written to private storage; an empty content keeps the attachment without a file and records file_empty',
            'checklist_project' => 'checklist and checklist_member_opinions: project = the person\'s only project; 40 Aleppo checklists of people with several projects use the project whose request date is closest before the checklist dates, and are listed for review',
            'me_visit_project' => 'me_visits: project from kobo_monitoring_record when present, else the person\'s only project; 19 Aleppo visits of people with several projects are listed for review',
            'visit_answers' => 'visit.AnsN/AnsN_Value (N=1..7), rehabvisit (1..15) and office_monitoring (1..6) become one row per question that has a text or a stored value; 0 is a real answer and -1 (unanswered) is kept as stored; duplicate office_monitoring rows are kept as separate answer sets and listed for review',
            'latakia_person_extras' => 'person.P_Goal, P_GoalHow, P_OtherNotes, P_WorkYears (Latakia only) fill the empty fields of the person\'s project_applicants row; non-empty conflicts go to migration_exceptions',
            'kobo_local_record' => 'kobo_submissions.local_table mevisit/visit + Local_Record_ID -> me_visits.id / visits.id',
            'not_answered' => 'the desktop writes -1 (and 0 in lists that have no 0 value) for "not answered": yes/no fields and list references with such values become empty without an exception (e.g. 391 has-work answers in Latakia); checklist opinions are not covered, see opinion_index',
            'required_text' => 'a required text field that is empty in the source is stored as empty text and noted (e.g. 76 Kobo user mappings without a form id apply to every form), so the row is not dropped',
            'deleted_users' => 'a visit visitor whose desktop user was deleted (visit_user.User_ID empty) is kept under the city\'s placeholder desktop user "مستخدم محذوف" (legacy_user_id 0, disabled, no password, no roles)',
            'imported_accounts' => 'each desktop user becomes its own web account, disabled until the duplicate-account review (M4.1) enables or merges it; role and duties are mapped to the web roles; an out-of-service user (role 6) gets no role and no capability',
            'notice_kind' => 'notice type from the body text: number with an instalment = payment, تم تبديل = state, المشتريات = purchases, Visit (Trophy) = trophy, Visit = visit, براءة الذمة = clearance, التنفيذي = executive file, otherwise message',
            'attachment_ids' => 'attachments.legacy_id keeps the source id: image as is, file negated, meeting attachment negated + 10,000,000, so the three sources never collide',
            'profession_meeting_state' => 'rows without Record_State (Aleppo backup of 22 Oct) -> final',
        ],
        'source_findings' => [
            'structure' => 'the five cities share the same tables and columns; only Latakia person has 4 extra columns and Homs/AlWadi store two loan amounts as double',
            'aleppo' => 'the 19 Nov Aleppo backup stops after profession_meeting (95 of ~140 tables); the 22 Oct backup is used for design until a complete one is provided',
            'empty' => 'purchasing, purchasingcategory and microproject_ag_answer are empty in every city; rehabilitation (2 projects), executive files (145) and stored files (32) exist only in Aleppo',
            'orphans' => 'no applicant rows without a project and no installments without a loan in any city',
        ],
    ],

    'groups' => [
        'core' => 'المدن والترقيم والربط',
        'lookups' => 'القوائم',
        'people' => 'الأشخاص والعائلات',
        'projects' => 'المشاريع والطلبات',
        'assessment' => 'التقييم والمهام والحالات الخاصة',
        'finance' => 'المالية',
        'field' => 'الزيارات والمراقبة',
        'kobo' => 'Kobo',
        'meetings' => 'اجتماعات المهن',
        'staff' => 'الحسابات والإشعارات والسجل',
        'papers' => 'الأوراق الرسمية',
    ],

    'tables' => [
        // ---------------------------------------------------------------- core
        'cities' => ['group' => 'core', 'scope' => 'global', 'columns' => [
            'code' => 'char:3|unique', 'name_ar' => 'str:60', 'name_en' => 'str:60',
            'legacy_database' => 'str:40|unique', 'attachment_folder' => 'str:120|null',
        ]],
        'project_number_sequences' => ['group' => 'core', 'scope' => 'global', 'columns' => [
            'city_id' => 'fk:cities|unique', 'next_number' => 'uint',
        ]],
        'lookup_legacy_map' => ['group' => 'core', 'scope' => 'global', 'note' => 'UNIQUE(city_id, lookup_table, legacy_id)', 'columns' => [
            'city_id' => 'fk:cities', 'lookup_table' => 'str:60', 'legacy_id' => 'int', 'lookup_id' => 'uint', 'legacy_name' => 'str:255|null',
        ]],
        'migration_runs' => ['group' => 'core', 'scope' => 'global', 'note' => 'one row per import of one city backup (archive hash, counts, status)', 'columns' => [
            'city_id' => 'fk:cities', 'archive_name' => 'str:200', 'archive_sha256' => 'char:64', 'status' => 'enum:running,completed,failed',
            'started_at' => 'datetime', 'finished_at' => 'datetime|null', 'counts' => 'json|null',
        ]],
        'migration_exceptions' => ['group' => 'core', 'scope' => 'global', 'note' => 'every value that could not be transferred exactly (bad date, missing reference, unknown user)', 'columns' => [
            'migration_run_id' => 'fk:migration_runs', 'source_table' => 'str:60', 'source_key' => 'str:60', 'column_name' => 'str:60|null',
            'kind' => 'str:40', 'original_value' => 'text|null', 'resolution' => 'str:200|null',
        ]],

        // ---------------------------------------------------------------- lookups (merged by name)
        'age_ranges' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'age', 'columns' => ['min_age' => 'int|src:Min', 'max_age' => 'int|src:Max']],
        'aid_types' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'aid'],
        'aid_periods' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'aidperiod'],
        'aid_sources' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'aidsource'],
        'asset_kinds' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'asset', 'columns' => ['mark' => 'int|null|src:Mark']],
        'asset_benefits' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'assetbenefits', 'columns' => ['mark' => 'int|null|src:Mark']],
        'asset_types' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'assettype', 'columns' => ['home_mark' => 'int|null|src:HomeMark', 'project_mark' => 'int|null|src:ProjectMark']],
        'project_categories' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'category'],
        'project_subcategories' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'subcategory', 'columns' => ['project_category_id' => 'fk:project_categories|src:Category_ID|tx:lookup']],
        'careers' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'career', 'columns' => ['project_subcategory_id' => 'fk:project_subcategories|null|src:SubCategory_ID|tx:lookup']],
        'project_types' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'microprojecttype'],
        'project_subtypes' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'microprojectsubtype', 'columns' => ['project_type_id' => 'fk:project_types|src:Type_ID|tx:lookup']],
        'fund_types' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'fundtype'],
        'donors' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'donor', 'columns' => ['abbreviation' => 'str:50|null|src:Name_abb']],
        'donor_groups' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'donorgroup', 'note' => 'merged by (donor, name)', 'columns' => ['donor_id' => 'fk:donors|src:Donor_ID|tx:lookup']],
        'education_types' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'educationtype'],
        'education_levels' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'educationlevel'],
        'education_specialties' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'education', 'columns' => ['education_type_id' => 'fk:education_types|null|src:Type_ID|tx:lookup']],
        'goals' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'goal'],
        'illnesses' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'illness', 'columns' => ['mark' => 'int|null|src:Mark']],
        'medical_needs' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'medicalneeds'],
        'income_sources' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'incomesource'],
        'languages' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'language'],
        'loss_types' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'loss', 'columns' => ['mark' => 'int|null|src:Mark']],
        'marital_statuses' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'maritalstatus', 'columns' => ['mark' => 'int|null|src:Mark']],
        'military_statuses' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'militarystate'],
        'parishes' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'parish'],
        'person_states' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'personstate', 'columns' => ['type' => 'str:50|null|src:Type']],
        'power_sources' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'powersource', 'columns' => ['mark' => 'int|null|src:Mark']],
        'relations' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'relation'],
        'risks' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'risk'],
        'work_types' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'worktype', 'columns' => ['mark' => 'int|null|src:Mark']],
        'occupations' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'work', 'note' => 'name from W_Name'],
        'courses' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'course'],
        'attachment_types' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'imagetype', 'columns' => ['category' => 'str:50|null|src:Category']],
        'special_case_types' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'specialcasetype'],
        'project_states' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'state'],
        'state_reasons' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'statereason'],
        'purchasing_categories' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'purchasingcategory'],
        'task_definitions' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'task', 'columns' => ['state' => 'int|null|src:T_State', 'type' => 'str:50|null|src:T_Type']],
        'score_criteria' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'score'],
        'score_options' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'scorevalue', 'columns' => ['score_criterion_id' => 'fk:score_criteria|src:Score_ID|tx:lookup', 'value' => 'int|src:Value']],
        'checklist_opinions' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'checklist_opinion', 'note' => 'sort_order from Index'],
        'checklist_positions' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'checklist_position', 'columns' => ['type' => 'str:20|null|src:Type']],
        'streets' => ['group' => 'lookups', 'scope' => 'city_lookup', 'source' => 'street'],
        'priests' => ['group' => 'lookups', 'scope' => 'city_lookup', 'source' => 'priest', 'note' => 'name from Priest_Name'],
        'checklist_members' => ['group' => 'lookups', 'scope' => 'city_lookup', 'source' => 'checklist_member', 'columns' => ['checklist_position_id' => 'fk:checklist_positions|null|src:Position_ID|tx:lookup']],
        'ag_questions' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'agquestion'],
        'ag_answers' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'aganswer', 'note' => 'merged by (question, name)', 'columns' => ['ag_question_id' => 'fk:ag_questions|src:Question_ID|tx:lookup']],
        'rehab_questions' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'rehabquestion', 'columns' => ['type' => 'int|null|src:Type']],
        'rehab_answers' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'rehabanswer', 'columns' => ['rehab_question_id' => 'fk:rehab_questions|src:Question_ID|tx:lookup']],
        'visit_questions' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'visitquestions', 'columns' => ['type' => 'str:30|null|src:Type', 'has_selected_value' => 'bool|src:HasSelectedValue|tx:bool01', 'number' => 'int|null|src:QNumber']],
        'visit_question_options' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'visitanswers', 'columns' => ['visit_question_id' => 'fk:visit_questions|src:Question_ID|tx:lookup', 'value' => 'int|null|src:Value']],
        'me_questions' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'mequestion', 'columns' => ['type' => 'str:30|null|src:Type']],
        'me_answers' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'meanswer', 'columns' => ['me_question_id' => 'fk:me_questions|src:Question_ID|tx:lookup', 'mark' => 'int|null|src:Mark']],
        'me_profit_marks' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'meprofitmarks', 'note' => 'no name; name_ar = range label', 'columns' => ['min_value' => 'dec:15,2|src:Min', 'max_value' => 'dec:15,2|src:Max', 'mark' => 'int|src:Mark']],
        'me_result_ranges' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'meresultranges', 'note' => 'name from Evaluation / Evaluation_en', 'columns' => ['min_value' => 'int|src:Min', 'max_value' => 'int|src:Max']],
        'profession_sections' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'profession_section'],
        'profession_questions' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'profession_question', 'note' => 'name from Text_Ar', 'columns' => ['profession_section_id' => 'fk:profession_sections|src:Section_ID|tx:lookup', 'number' => 'str:10|null|src:Number', 'answer_type' => 'str:30|src:Answer_Type']],
        'profession_options' => ['group' => 'lookups', 'scope' => 'lookup', 'source' => 'profession_option', 'note' => 'name from Text_Ar', 'columns' => ['profession_question_id' => 'fk:profession_questions|src:Question_ID|tx:lookup', 'is_other' => 'bool|src:Is_Other', 'has_details' => 'bool|src:Has_Details']],

        // ---------------------------------------------------------------- people
        'people' => ['group' => 'people', 'scope' => 'city', 'source' => 'person', 'legacy_key' => 'P_ID', 'columns' => [
            'first_name' => 'str:100|src:P_FirstName|tx:trim', 'last_name' => 'str:100|src:P_LastName|tx:trim',
            'father_name' => 'str:100|null|src:P_FatherName|tx:trim', 'mother_name' => 'str:100|null|src:P_MotherName|tx:trim',
            'full_name_en' => 'str:255|null|src:P_FullName_en', 'birth_date' => 'date|null|src:P_DOB|tx:date',
            'sex' => 'enum:male,female|null|src:P_Sex|tx:sex', 'national_number' => 'str:60|null|index|src:P_NationalNumber|tx:trim',
            'registration_place' => 'str:100|null|src:P_RegistrationPlace', 'mobile' => 'str:60|null|index|src:P_Mobile',
            'mobile_2' => 'str:60|null|src:P_Mobile2', 'home_phone' => 'str:60|null|src:P_HomeTel',
            'street_id' => 'fk:streets|null|src:Street_ID|tx:lookup', 'home_address' => 'text|null|src:P_HomeAddress',
            'marital_status_id' => 'fk:marital_statuses|null|src:P_MaritalStatus_ID|tx:lookup',
            'household_size' => 'smallint|null|src:P_NumAtHome', 'family_size' => 'smallint|null|src:P_NumOfMembers',
            'is_project_owner' => 'bool|null|src:IsProjectOwner|tx:bool01', 'intermediary' => 'text|null|src:P_IntermidiarySide',
            'home_ownership_id' => 'fk:asset_types|null|src:P_HomeType_ID|tx:lookup', 'home_state_note' => 'str:255|null|src:P_HomeState_Note',
            'maristes_course' => 'str:100|null|src:P_MaristesCourse', 'parish_id' => 'fk:parishes|null|src:P_Parish_ID|tx:lookup',
            'priest_id' => 'fk:priests|null|src:P_Priest_ID|tx:lookup', 'second_priest_id' => 'fk:priests|null|src:P_Priest2_ID|tx:lookup',
            'person_state_id' => 'fk:person_states|null|src:P_State_ID|tx:lookup',
            'military_service' => 'str:50|null|src:P_MilitaryService', 'military_service_date' => 'date|null|src:P_MilitaryService_Date|tx:date',
            'military_service_note' => 'str:255|null|src:P_MilitaryService_Note', 'military_period' => 'smallint|null|src:P_MilitaryPeriod',
            'military_in_war' => 'bool|null|src:P_IsMilitaryInWar|tx:bool01',
            // v1.6 (official papers): nationality picks the Syrian or non-Syrian version of the legal papers; no transfer source.
            'nationality' => 'enum:syrian,other|null', 'id_document_type' => 'str:30|null', 'id_document_number' => 'str:60|null',
            'id_issue_text' => 'str:100|null', 'identity_info_1' => 'str:255|null', 'identity_info_2' => 'str:255|null',
        ], 'note' => 'Latakia-only P_Goal, P_GoalHow, P_OtherNotes, P_WorkYears move to the person\'s project_applicants row when that row is empty; otherwise kept in migration_exceptions'],
        'families' => ['group' => 'people', 'scope' => 'city', 'source' => 'family', 'legacy_key' => 'F_ID', 'columns' => [
            'family_number' => 'str:50|index|src:F_Number|tx:trim',
        ]],
        'family_members' => ['group' => 'people', 'scope' => 'city', 'source' => 'person_family', 'legacy_key' => 'PF_ID', 'columns' => [
            'family_id' => 'fk:families|src:Family_ID', 'person_id' => 'fk:people|src:Person_ID|tx:person',
            'relation_id' => 'fk:relations|null|src:Relation_ID|tx:lookup', 'education_level_id' => 'fk:education_levels|null|src:EducationLevel_ID|tx:lookup',
            'education_specialty_id' => 'fk:education_specialties|null|src:Education_ID|tx:lookup', 'has_work' => 'bool|null|src:HasWork|tx:bool01',
            'provider_person_id' => 'fk:people|null|src:P_Provider_ID|tx:person', 'work_name' => 'text|null|src:Work_Name',
        ]],
        'person_educations' => ['group' => 'people', 'scope' => 'city', 'source' => 'person_education', 'columns' => [
            'person_id' => 'fk:people|src:Person_ID|tx:person', 'education_specialty_id' => 'fk:education_specialties|null|src:Education_ID|tx:lookup',
            'education_level_id' => 'fk:education_levels|null|src:Level_ID|tx:lookup',
        ]],
        'person_work_experiences' => ['group' => 'people', 'scope' => 'city', 'source' => 'person_workexp', 'columns' => [
            'person_id' => 'fk:people|src:Person_ID|tx:person', 'project_id' => 'fk:projects|null|src:MicroProject_ID|tx:project',
            'occupation_id' => 'fk:occupations|null|src:Work_ID|tx:lookup', 'description' => 'text|null|src:W_Description',
            'work_type_id' => 'fk:work_types|null|src:W_WorkType_ID|tx:lookup', 'begin_text' => 'str:50|null|src:W_BeginDate', 'end_text' => 'str:50|null|src:W_EndDate',
            'place' => 'text|null|src:W_Place', 'place_state' => 'str:100|null|src:W_PlaceState', 'status' => 'str:10|null|src:W_Status|tx:yes_no',
            'contact' => 'text|null|src:W_Contact', 'leaving_reason' => 'text|null|src:W_CauseOfLoseDescription', 'salary' => 'dec:15,2|null|src:W_Salary|tx:money',
        ]],
        'person_courses' => ['group' => 'people', 'scope' => 'city', 'source' => 'person_course', 'columns' => [
            'person_id' => 'fk:people|src:Person_ID|tx:person', 'name' => 'str:255|null|src:Name', 'place' => 'str:255|null|src:Place',
            'donor_text' => 'str:255|null|src:Donor', 'date_text' => 'str:50|null|src:Date',
            'project_subcategory_id' => 'fk:project_subcategories|null|src:SubCategory_ID|tx:lookup',
        ]],
        'person_losses' => ['group' => 'people', 'scope' => 'city', 'source' => 'person_loss', 'columns' => [
            'person_id' => 'fk:people|src:Person_ID|tx:person', 'loss_type_id' => 'fk:loss_types|null|src:Loss_ID|tx:lookup',
            'year_text' => 'str:20|null|src:Year', 'note' => 'text|null|src:Note',
        ]],
        'person_illnesses' => ['group' => 'people', 'scope' => 'city', 'source' => 'person_illness', 'columns' => [
            'person_id' => 'fk:people|src:Person_ID|tx:person', 'illness_id' => 'fk:illnesses|null|src:Illness_ID|tx:lookup',
            'has_medical_aid' => 'bool|null|src:Has_MedicalAid|tx:bool01', 'aid_source_id' => 'fk:aid_sources|null|src:AidSource_ID|tx:lookup',
            'donor_text' => 'text|null|src:Donor', 'note' => 'text|null|src:Note', 'aid_period_id' => 'fk:aid_periods|null|src:AidPeriod_ID|tx:lookup',
            'medical_need_id' => 'fk:medical_needs|null|src:MedicalNeeds_ID|tx:lookup',
        ]],
        'person_assets' => ['group' => 'people', 'scope' => 'city', 'source' => 'person_asset', 'columns' => [
            'person_id' => 'fk:people|src:Person_ID|tx:person', 'asset_kind_id' => 'fk:asset_kinds|null|src:Asset_ID|tx:lookup',
            'asset_type_id' => 'fk:asset_types|null|src:Asset_Type_ID|tx:lookup', 'asset_benefit_id' => 'fk:asset_benefits|null|src:Asset_Benefits_ID|tx:lookup',
            'year_text' => 'str:20|null|src:Year', 'description' => 'text|null|src:Description', 'note' => 'text|null|src:Note',
        ]],
        'person_aid_sources' => ['group' => 'people', 'scope' => 'city', 'source' => 'person_aidsource', 'columns' => [
            'person_id' => 'fk:people|src:Person_ID|tx:person', 'project_id' => 'fk:projects|null|src:MicroProject_ID|tx:project',
            'aid_source_id' => 'fk:aid_sources|null|src:AidSource_ID|tx:lookup', 'year_text' => 'str:20|null|src:DateYear',
            'amount_text' => 'text|null|src:Amount', 'project_type_text' => 'text|null|src:ProjectType', 'notes' => 'text|null|src:Notes',
        ]],
        'person_aid_received' => ['group' => 'people', 'scope' => 'city', 'source' => 'person_help', 'columns' => [
            'person_id' => 'fk:people|src:Person_ID|tx:person', 'aid_source_id' => 'fk:aid_sources|null|src:AidSource_ID|tx:lookup',
            'aid_type_id' => 'fk:aid_types|null|src:Aid_ID|tx:lookup', 'aid_period_id' => 'fk:aid_periods|null|src:Aidperiod_ID|tx:lookup', 'notes' => 'text|null|src:Notes',
        ]],
        'person_goals' => ['group' => 'people', 'scope' => 'city', 'source' => 'person_goals', 'columns' => [
            'person_id' => 'fk:people|src:Person_ID|tx:person', 'goal_id' => 'fk:goals|src:Goal_ID|tx:lookup',
        ]],
        'person_power_sources' => ['group' => 'people', 'scope' => 'city', 'source' => 'person_powersource', 'columns' => [
            'person_id' => 'fk:people|src:Person_ID|tx:person', 'power_source_id' => 'fk:power_sources|null|src:PowerSource_ID|tx:lookup',
            'note' => 'text|null|src:Note', 'cost' => 'dec:15,2|null|src:Cost|tx:money', 'responsibility' => 'text|null|src:Responsability',
        ]],

        // ---------------------------------------------------------------- projects
        'projects' => ['group' => 'projects', 'scope' => 'city', 'source' => 'microproject', 'legacy_key' => 'MP_ID', 'columns' => [
            'project_number' => 'uint|src:MP_ID', 'application_stage' => 'enum:preliminary,full|src:ApplicationState|tx:stage',
            'request_date' => 'date|null|src:MP_DateOfRequest|tx:date', 'name' => 'text|null|src:MP_Name',
            'requested_amount' => 'dec:15,2|null|src:MP_RequestedAmount|tx:money', 'fund_type_id' => 'fk:fund_types|null|src:MP_FundType_ID|tx:lookup',
            'project_type_id' => 'fk:project_types|null|src:MP_Type_ID|tx:lookup', 'project_subtype_id' => 'fk:project_subtypes|null|src:MP_SubType_ID|tx:lookup',
            'project_category_id' => 'fk:project_categories|null|src:Category_ID|tx:lookup', 'project_subcategory_id' => 'fk:project_subcategories|null|src:SubCategory_ID|tx:lookup',
            'career_id' => 'fk:careers|null|src:Career_ID|tx:lookup', 'speciality' => 'str:255|null|src:MP_Speciality',
            'profit_description' => 'text|null|src:MP_Profit_Description', 'income_kind' => 'str:100|null|src:MP_IncomeKind', 'income_kind_note' => 'str:255|null|src:MP_IncomeKind_Note',
            'place_type_id' => 'fk:asset_types|null|src:MP_PlaceType_ID|tx:lookup', 'place_address' => 'text|null|src:MP_PlaceAddress', 'place_note' => 'text|null|src:MP_PlaceNote',
            'amper_number' => 'int|null|src:MP_AmperNumber', 'amper_type' => 'int|null|src:MP_AmperType',
            'agreement_1' => 'bool|null|src:MP_Agreement1|tx:bool01', 'agreement_2' => 'bool|null|src:MP_Agreement2|tx:bool01', 'agreement_3' => 'bool|null|src:MP_Agreement3|tx:bool01',
            'agreement_4' => 'bool|null|src:MP_Agreement4|tx:bool01', 'agreement_5' => 'bool|null|src:MP_Agreement5|tx:bool01',
            'note' => 'text|null|src:MP_Note', 'donor_id' => 'fk:donors|null|src:MP_Donor|tx:lookup', 'donor_group_id' => 'fk:donor_groups|null|src:DonorGroup_ID|tx:lookup',
            'partnership' => 'int|null|src:Partnership', 'is_content_updated' => 'bool|null|src:IsContentUpdated|tx:bool01',
            'street_id' => 'fk:streets|null|src:MP_Street_ID|tx:lookup', 'address_after_fund' => 'str:255|null|src:MP_AddressAfterFund',
            'paper_registrar_account_id' => 'fk:web_accounts|null|src:MP_PaperUser_ID|tx:account',
            'program_registrar_account_id' => 'fk:web_accounts|null|src:MP_ProgramUser_ID|tx:account',
            'edited_by_account_id' => 'fk:web_accounts|null|src:MP_EditedByUser_ID|tx:account',
            'responsible_account_id' => 'fk:web_accounts|null',
        ], 'note' => 'UNIQUE(city_id, project_number); see meta.project_number'],
        'project_applicants' => ['group' => 'projects', 'scope' => 'city', 'source' => 'person_microproject', 'legacy_key' => 'PMP_ID', 'columns' => [
            'project_id' => 'fk:projects|src:MicroProject_ID|tx:project', 'person_id' => 'fk:people|src:Person_ID|tx:person',
            'role' => 'str:30|null|src:PersonType', 'loss_story' => 'text|null|src:P_Loss', 'goal' => 'text|null|src:P_Goal', 'goal_how' => 'text|null|src:P_GoalHow',
            'other_notes' => 'text|null|src:P_OtherNotes', 'has_work' => 'bool|null|src:P_HasWork|tx:bool01', 'work_years' => 'str:255|null|src:P_WorkYears',
            'lives_with_family' => 'bool|null|src:P_IsLivingWithFamily|tx:bool01', 'lives_with_family_note' => 'text|null|src:P_LiveWithFamily_Note',
            'has_education' => 'bool|null|src:P_HasEducation|tx:bool01', 'has_courses' => 'bool|null|src:P_HasCourses|tx:bool01', 'has_loss' => 'bool|null|src:P_HasLoss|tx:bool01',
            'has_illness' => 'bool|null|src:P_HasIllness|tx:bool01', 'has_assets' => 'bool|null|src:P_HasAssets|tx:bool01', 'has_aid_sources' => 'bool|null|src:P_HasAidSource|tx:bool01',
            'has_help' => 'bool|null|src:P_HasHelp|tx:bool01', 'has_debts' => 'bool|null|src:P_HasDebts|tx:bool01', 'debts_amount' => 'text|null|src:P_DebtsAmount',
            'debts_note' => 'text|null|src:P_DebtsNote', 'aid_source_note' => 'text|null|src:P_AidSourceNote',
        ]],
        'project_state_history' => ['group' => 'projects', 'scope' => 'city', 'source' => 'microproject_state', 'columns' => [
            'project_id' => 'fk:projects|src:MicroProject_ID|tx:project', 'project_state_id' => 'fk:project_states|src:State_ID|tx:lookup',
            'state_reason_id' => 'fk:state_reasons|null|src:StateReason_ID|tx:lookup', 'note' => 'text|null|src:Note',
            'changed_on' => 'date|null|src:Date|tx:date', 'is_current' => 'bool|src:Current_State|tx:bool01',
        ]],
        'project_power_sources' => ['group' => 'projects', 'scope' => 'city', 'source' => 'microproject_powersource', 'columns' => [
            'project_id' => 'fk:projects|src:MicroProject_ID|tx:project', 'power_source_id' => 'fk:power_sources|null|src:PowerSource_ID|tx:lookup',
            'note' => 'text|null|src:Note', 'cost' => 'dec:15,2|null|src:Cost|tx:money', 'responsibility' => 'text|null|src:Responsability',
        ]],
        'project_risks' => ['group' => 'projects', 'scope' => 'city', 'source' => 'microproject_risk', 'columns' => [
            'project_id' => 'fk:projects|src:MicroProject_ID|tx:project', 'risk_id' => 'fk:risks|src:Risk_ID|tx:lookup',
        ]],
        'project_scores' => ['group' => 'projects', 'scope' => 'city', 'source' => 'microproject_score', 'columns' => [
            'project_id' => 'fk:projects|src:MicroProject_ID|tx:project', 'score_criterion_id' => 'fk:score_criteria|src:Score_ID|tx:lookup',
            'value' => 'int|null|src:value', 'notes' => 'text|null|src:notes',
        ]],
        'project_materials' => ['group' => 'projects', 'scope' => 'city', 'source' => 'material', 'columns' => [
            'project_id' => 'fk:projects|src:MicroProject_ID|tx:project', 'name' => 'text|null|src:Name', 'quantity' => 'dec:15,2|null|src:Amount',
            'price' => 'dec:15,2|null|src:Price|tx:money', 'local_contribution' => 'dec:15,2|null|src:LocalContribution|tx:money', 'comments' => 'text|null|src:Comments',
        ]],
        'project_agriculture_answers' => ['group' => 'projects', 'scope' => 'city', 'source' => 'microproject_ag_answer', 'note' => 'empty in all five cities; kept for the agriculture annex (user decision M0.5)', 'columns' => [
            'project_id' => 'fk:projects|src:MicroProject_ID|tx:project', 'ag_question_id' => 'fk:ag_questions|src:Question_ID|tx:lookup', 'ag_answer_id' => 'fk:ag_answers|null|src:Answer_ID|tx:lookup',
        ]],
        'project_rehabilitations' => ['group' => 'projects', 'scope' => 'city', 'source' => 'microproject_rehab', 'columns' => [
            'project_id' => 'fk:projects|src:MicroProject_ID|tx:project', 'property_ownership' => 'str:100|null|src:PropertyOwnership',
            'property_area' => 'str:100|null|src:PropertyArea', 'created_by_name' => 'str:100|null|src:Created_By', 'edited_by_name' => 'str:100|null|src:Edited_By',
        ]],
        'project_rehabilitation_items' => ['group' => 'projects', 'scope' => 'city', 'source' => 'microproject_rehab_answer', 'columns' => [
            'project_rehabilitation_id' => 'fk:project_rehabilitations|src:MicroRehab_ID', 'rehab_question_id' => 'fk:rehab_questions|src:Question_ID|tx:lookup',
            'rehab_answer_id' => 'fk:rehab_answers|null|src:Answer_ID|tx:lookup', 'note' => 'text|null|src:Note', 'quantity' => 'int|null|src:Number',
            'price' => 'dec:15,2|null|src:Price|tx:money', 'result' => 'text|null|src:Result',
        ]],

        // ---------------------------------------------------------------- assessment, tasks, special cases
        'checklists' => ['group' => 'assessment', 'scope' => 'city', 'source' => 'checklist', 'note' => 'the desktop keys a checklist by person; project_id is filled when the person has exactly one project, otherwise recorded in migration_exceptions', 'columns' => [
            'person_id' => 'fk:people|src:Person_ID|tx:person', 'project_id' => 'fk:projects|null',
            'has_home_visit' => 'bool|null|src:HasHomeVisit|tx:bool01', 'home_visit_date' => 'date|null|src:HVisit_Date|tx:date', 'home_visit_time' => 'str:20|null|src:HVisit_Time',
            'home_visitor_1_id' => 'fk:checklist_members|null|src:HVisit_Visitor1_ID|tx:lookup', 'home_visitor_2_id' => 'fk:checklist_members|null|src:HVisit_Visitor2_ID|tx:lookup', 'home_visit_note' => 'text|null|src:HVisit_Note',
            'has_project_visit' => 'bool|null|src:HasProjectVisit|tx:bool01', 'project_visit_date' => 'date|null|src:PVisit_Date|tx:date', 'project_visit_time' => 'str:20|null|src:PVisit_Time',
            'project_visitor_1_id' => 'fk:checklist_members|null|src:PVisit_Visitor1_ID|tx:lookup', 'project_visitor_2_id' => 'fk:checklist_members|null|src:PVisit_Visitor2_ID|tx:lookup', 'project_visit_note' => 'text|null|src:PVisit_Note',
            'visits_report' => 'text|null|src:VisitsReport',
            'needs_professional_test' => 'bool|null|src:NeedProTest|tx:bool01', 'professional_test_need_note' => 'text|null|src:NeedProTest_Note',
            'has_professional_test' => 'bool|null|src:HasProTest|tx:bool01', 'professional_test_date' => 'date|null|src:ProTest_Date|tx:date', 'professional_test_note' => 'text|null|src:ProTest_Note',
            'professional_tester_id' => 'fk:checklist_members|null|src:ProTest_User_ID|tx:lookup', 'professional_test_result' => 'text|null|src:ProTest_Result',
            'has_professional_training' => 'bool|null|src:HasProTrain|tx:bool01', 'professional_trainer' => 'str:255|null|src:ProTrain_Trainer', 'professional_training_place' => 'str:255|null|src:ProTrain_Place',
            'professional_training_start' => 'date|null|src:ProTrain_BDate|tx:date', 'professional_training_end' => 'date|null|src:ProTrain_EDate|tx:date',
            'professional_training_note' => 'text|null|src:ProTrain_Note', 'professional_training_result' => 'text|null|src:ProTrain_Result',
            'has_management_training' => 'bool|null|src:HasMngTrain|tx:bool01', 'management_trainer' => 'str:255|null|src:MngTrain_Trainer', 'management_training_place' => 'str:255|null|src:MngTrain_Place',
            'management_training_date' => 'date|null|src:MngTrain_Date|tx:date', 'management_training_result' => 'text|null|src:MngTrain_Result',
            'has_social_media_training' => 'bool|null', 'social_media_trainer' => 'str:255|null', 'social_media_training_place' => 'str:255|null',
            'social_media_training_date' => 'date|null', 'social_media_training_result' => 'text|null',
            'notes' => 'text|null|src:Notes', 'team_date' => 'date|null|src:TeamDate|tx:date', 'committee_date' => 'date|null|src:CommityDate|tx:date',
            'rejection_message' => 'int|null|src:RejectMsg', 'rejection_message_date' => 'date|null|src:RejectMsgDate|tx:date',
            'rejection_message_sender_account_id' => 'fk:web_accounts|null|src:RejectMsgSender_ID|tx:account',
        ]],
        'project_strength_assessments' => ['group' => 'assessment', 'scope' => 'city', 'addendum' => 'v1.10: جديد — تقييم «مؤشر قوة المشروع» (دمج أداة Strength)', 'note' => 'one assessment per project (unique project_id). Owner name, trade, project number, neighbourhood and new/existing are read from the project file and are not stored here. The score, status, risks and recommendations are never stored: they are computed from these answers with the rules of config/strength.php. Answer columns hold fixed keys: profession_type IN (specialized, simple); experience IN (none, less_1, 1_3, more_3, strong); market_demand IN (none, expectations, potential, actual); place_status IN (owned, loan, furoogh, rent); dedication IN (none, partial, full); employment IN (needs_wont, seasonal, one, no_need_or_more); marketing IN (none, luck, simple, proven); license IN (needs_wont, will_get, have_or_no_need); competition IN (saturated, high, medium, low); debt IN (needs, no_need). Amounts are in `currency` (USD or SYP as in loans); exchange_rate (SYP per USD) is required when the currency is not USD. strength_uuid keeps the id of a record moved from the old Strength database, so the move can be repeated without duplicates. legacy_id stays empty (no desktop source)', 'unique' => [['project_id']], 'columns' => [
            'project_id' => 'fk:projects', 'profession_type' => 'str:20', 'experience' => 'str:20', 'market_demand' => 'str:20',
            'currency' => 'str:3', 'exchange_rate' => 'dec:15,4|null',
            'annual_rent' => 'dec:15,2', 'setup_cost' => 'dec:15,2', 'monthly_operating' => 'dec:15,2', 'monthly_salaries' => 'dec:15,2', 'monthly_revenue' => 'dec:15,2',
            'place_status' => 'str:20', 'dedication' => 'str:20', 'employment' => 'str:20', 'marketing' => 'str:20', 'license' => 'str:20', 'competition' => 'str:20',
            'debt' => 'str:20', 'debt_amount' => 'dec:15,2',
            'rules_version' => 'str:20', 'lock_version' => 'uint', 'strength_uuid' => 'char:36|null|unique',
            'created_by_account_id' => 'fk:web_accounts|null', 'updated_by_account_id' => 'fk:web_accounts|null',
        ]],
        'website_stories' => ['group' => 'assessment', 'scope' => 'city', 'addendum' => 'v1.13: جديد — قصة المشروع لموقع المؤسسة (X12)', 'columns' => [
            'project_id' => 'fk:projects|unique', 'story' => 'text|null', 'suffering' => 'text|null', 'skills' => 'text|null',
            'latitude' => 'dec:10,7|null', 'longitude' => 'dec:10,7|null', 'governorate' => 'str:20|null',
            'status' => 'str:20', 'return_note' => 'text|null', 'sent_at' => 'datetime|null',
        ]],
        'checklist_member_opinions' => ['group' => 'assessment', 'scope' => 'city', 'source' => 'person_checklistmembers', 'columns' => [
            'person_id' => 'fk:people|src:Person_ID|tx:person', 'checklist_member_id' => 'fk:checklist_members|src:Member_ID|tx:lookup',
            'checklist_opinion_id' => 'fk:checklist_opinions|null|src:Opinion|tx:opinion_index', 'notes' => 'text|null|src:Notes', 'name_notes' => 'str:255|null|src:NameNotes',
            'role_notes' => 'str:255|null|src:RoleNotes', 'location' => 'str:100|null|src:Location', 'recorded_at' => 'datetime|null|src:created_at|tx:date',
        ]],
        'follow_steps' => ['group' => 'assessment', 'scope' => 'lookup', 'addendum' => 'v1.14: جديد — خطوات مسار المتابعة بترتيبها (X13)', 'note' => 'phase: study / accepted / financed; applies_to: all / new / expansion; applies_when: always / accepted / rejected / delayed; role: the role that does the step; proof: manual or the record kind that marks it done', 'columns' => [
            'phase' => 'enum:study,accepted,financed', 'applies_to' => 'enum:all,new,expansion', 'applies_when' => 'enum:always,accepted,rejected,delayed',
            'role' => 'str:30|null', 'proof' => 'str:40', 'task_definition_id' => 'fk:task_definitions|null',
        ]],
        'project_follow_steps' => ['group' => 'assessment', 'scope' => 'city', 'addendum' => 'v1.14: جديد — حالة كل خطوة من المسار لكل مشروع (X13)', 'unique' => [['project_id', 'follow_step_id']], 'fk_index' => false, 'indexes' => [['follow_step_id']], 'columns' => [
            'project_id' => 'fk:projects', 'follow_step_id' => 'fk:follow_steps', 'status' => 'enum:open,done,not_needed',
            'done_on' => 'date|null', 'done_by_account_id' => 'fk:web_accounts|null', 'source' => 'enum:manual,auto,seeded', 'note' => 'text|null',
        ]],
        'legal_queue_items' => ['group' => 'assessment', 'scope' => 'city', 'addendum' => 'v1.14: جديد — طابور المحامي (X13)', 'note' => 'kind: booking / clearance / contract / inspection / hold. Printing is recorded, it does not complete the item', 'columns' => [
            'project_id' => 'fk:projects', 'kind' => 'enum:booking,clearance,contract,inspection,hold', 'scheduled_on' => 'date|null', 'scheduled_time' => 'str:5|null',
            'details' => 'json|null', 'printed_at' => 'datetime|null', 'printed_by_account_id' => 'fk:web_accounts|null',
            'done_on' => 'date|null', 'done_by_account_id' => 'fk:web_accounts|null',
        ]],
        'funding_tranches' => ['group' => 'finance', 'scope' => 'city', 'addendum' => 'v1.14: جديد — دفعات التمويل لكل مدينة، الرصيد بكل عملة (X13)', 'columns' => [
            'donor_id' => 'fk:donors', 'donor_group_id' => 'fk:donor_groups|null', 'tranche_number' => 'str:50', 'amount' => 'dec:15,2', 'currency' => 'str:3',
            'valid_from' => 'date|null', 'valid_to' => 'date|null', 'note' => 'text|null',
        ]],
        'logistics_queue_items' => ['group' => 'finance', 'scope' => 'city', 'addendum' => 'v1.14: جديد — طابور اللوجستي بتيكين (X13)', 'note' => 'done only when both the logistics tick and the team tick are set', 'columns' => [
            'project_id' => 'fk:projects', 'purchase_request_id' => 'fk:purchase_requests|null', 'disbursement_request_id' => 'fk:disbursement_requests|null',
            'logistics_done_on' => 'date|null', 'logistics_done_by_account_id' => 'fk:web_accounts|null', 'team_done_on' => 'date|null', 'team_done_by_account_id' => 'fk:web_accounts|null',
            'funding_tranche_id' => 'fk:funding_tranches|null', 'final_amount' => 'dec:15,2|null', 'hold_amount' => 'dec:15,2|null', 'currency' => 'str:3|null',
        ]],
        'activity_kinds' => ['group' => 'field', 'scope' => 'lookup', 'addendum' => 'v1.14: جديد — أنواع الأنشطة، داخلي أو خارجي (X13)', 'columns' => [
            'place' => 'enum:internal,external', 'needs_project' => 'bool', 'follow_step_id' => 'fk:follow_steps|null',
        ]],
        'activities' => ['group' => 'field', 'scope' => 'city', 'addendum' => 'v1.14: جديد — أجندة أنشطة الفريق (X13)', 'columns' => [
            'activity_kind_id' => 'fk:activity_kinds', 'project_id' => 'fk:projects|null', 'on_date' => 'date|index', 'starts_at' => 'str:5|null', 'ends_at' => 'str:5|null',
            'place' => 'str:255|null', 'status' => 'enum:scheduled,in_progress,done,delayed,canceled', 'result' => 'text|null', 'note' => 'text|null',
            'created_by_account_id' => 'fk:web_accounts|null', 'updated_by_account_id' => 'fk:web_accounts|null',
        ]],
        'activity_assignees' => ['group' => 'field', 'scope' => 'explicit', 'addendum' => 'v1.14: جديد — من ينفّذ النشاط (X13)', 'unique' => [['activity_id', 'account_id']], 'fk_index' => false, 'indexes' => [['account_id']], 'columns' => [
            'id' => 'id', 'activity_id' => 'fk:activities', 'account_id' => 'fk:web_accounts', 'created_at' => 'datetime|null',
        ]],
        'monthly_targets' => ['group' => 'field', 'scope' => 'city', 'addendum' => 'v1.14: جديد — أهداف الخطة الشهرية لكل نوع نشاط (X13)', 'unique' => [['city_id', 'month', 'activity_kind_id']], 'columns' => [
            'month' => 'char:7', 'activity_kind_id' => 'fk:activity_kinds', 'target' => 'uint',
        ]],
        'monthly_report_notes' => ['group' => 'field', 'scope' => 'city', 'addendum' => 'v1.14: جديد — ملاحظات مدير المشروع على التقرير الشهري (X13)', 'unique' => [['city_id', 'month']], 'columns' => [
            'month' => 'char:7', 'body' => 'text', 'account_id' => 'fk:web_accounts|null',
        ]],
        'complaints' => ['group' => 'field', 'scope' => 'city', 'addendum' => 'v1.14: جديد — الشكاوى (X13)', 'columns' => [
            'project_id' => 'fk:projects|null', 'area' => 'str:255|null', 'body' => 'text', 'received_on' => 'date', 'status' => 'enum:new,answered,confirmed,closed',
            'created_by_account_id' => 'fk:web_accounts|null', 'confirmed_by_account_id' => 'fk:web_accounts|null', 'confirmed_on' => 'date|null',
        ]],
        'complaint_replies' => ['group' => 'field', 'scope' => 'explicit', 'addendum' => 'v1.14: جديد — ردود الشكوى (X13)', 'columns' => [
            'id' => 'id', 'complaint_id' => 'fk:complaints', 'account_id' => 'fk:web_accounts', 'outcome' => 'enum:solved,will_solve,cannot_solve', 'body' => 'text|null', 'created_at' => 'datetime|null',
        ]],
        'project_tasks' => ['group' => 'assessment', 'scope' => 'city', 'source' => 'task_microproject', 'columns' => [
            'project_id' => 'fk:projects|src:MicroProject_ID|tx:project', 'task_definition_id' => 'fk:task_definitions|src:Task_ID|tx:lookup',
            'state' => 'int|null|src:State', 'task_date' => 'datetime|null|src:Date|tx:date',
        ]],
        'special_cases' => ['group' => 'assessment', 'scope' => 'city', 'source' => 'specialcase', 'columns' => [
            'project_id' => 'fk:projects|src:MicroProject_ID|tx:project', 'account_id' => 'fk:web_accounts|null|src:User_ID|tx:account',
            'special_case_type_id' => 'fk:special_case_types|null|src:Type_ID|tx:lookup', 'case_date' => 'date|null|src:Date|tx:date',
            'reason' => 'text|null|src:Reason', 'description' => 'text|null|src:Description', 'action' => 'text|null|src:Action',
        ]],

        // ---------------------------------------------------------------- finance
        'loans' => ['group' => 'finance', 'scope' => 'city', 'source' => 'loan', 'legacy_key' => 'Loan_ID', 'columns' => [
            'project_id' => 'fk:projects|src:MicroProject_ID|tx:project', 'currency' => 'str:3|src:Currency|tx:currency', 'exchange_rate' => 'dec:15,4|null|src:ExchangeRate',
            'amount' => 'dec:15,2|src:Loan_Amount|tx:money', 'taken_on' => 'date|null|src:Loan_DateTaken|tx:date',
            'installments_count' => 'dec:8,2|null|src:Loan_PaymentsCount', 'rate' => 'dec:8,4|null|src:Loan_Rate',
            'returned_amount' => 'dec:15,2|null|src:Loan_ReturnedAmount|tx:money', 'installment_amount' => 'dec:15,2|null|src:Loan_PaymentsAmount|tx:money',
            'note' => 'text|null|src:Loan_Note', 'receipt_number' => 'str:50|null|src:Loan_ReceiptID',
        ]],
        'loan_installments' => ['group' => 'finance', 'scope' => 'city', 'source' => 'payment', 'legacy_key' => 'Pay_ID', 'columns' => [
            'loan_id' => 'fk:loans|src:Loan_ID', 'amount' => 'dec:15,2|src:Pay_Amount|tx:money', 'due_on' => 'date|null|src:Pay_DueDate|tx:date',
            'is_paid' => 'bool|src:Pay_IsPaid|tx:bool01', 'received_on' => 'date|null|src:Pay_RecievedOnDate|tx:date', 'note' => 'text|null|src:Pay_Note',
        ]],
        'executive_files' => ['group' => 'finance', 'scope' => 'city', 'source' => 'exefile', 'legacy_key' => 'ExeF_ID', 'columns' => [
            'project_id' => 'fk:projects|src:MicroProject_ID|tx:project', 'file_number' => 'str:50|null|src:ExeF_No', 'begin_on' => 'date|null|src:ExeF_BeginDate|tx:date',
            'current_on' => 'date|null|src:ExeF_CurrentDate|tx:date', 'impound_on' => 'date|null|src:ExeF_ImpoundDate|tx:date',
            'impound_type' => 'str:100|null|src:ExeF_ImpoundType', 'months' => 'int|null|src:ExeF_NumOfMonths',
        ]],
        'purchases' => ['group' => 'finance', 'scope' => 'city', 'source' => 'purchasing', 'note' => 'empty in all cities; kept (user decision M0.5)', 'columns' => [
            'project_id' => 'fk:projects|src:MicroProject_ID|tx:project', 'item_name' => 'str:255|src:ItemName', 'brand' => 'str:255|null|src:Brand',
            'purchasing_category_id' => 'fk:purchasing_categories|null|src:ItemCategory_ID|tx:lookup', 'quantity' => 'int|null|src:Quantity',
            'price' => 'dec:15,2|null|src:Price|tx:money', 'currency' => 'str:3|null|src:Currency|tx:currency', 'invoice_date' => 'date|null|src:InvoiceDate|tx:date',
            'invoice_number' => 'str:100|null|src:InvoiceNumber', 'trader_name' => 'str:255|null|src:TraderName',
        ]],

        // ---------------------------------------------------------------- field
        'visits' => ['group' => 'field', 'scope' => 'city', 'source' => 'visit', 'legacy_key' => 'ID', 'columns' => [
            'project_id' => 'fk:projects|src:MicroProject_ID|tx:project', 'kind' => 'str:30|null|src:Kind', 'type' => 'str:30|null|src:Type',
            'visit_date' => 'date|null|src:Date|tx:date', 'indicators' => 'text|null|src:Indicators', 'vehicle_number' => 'str:30|null|src:VehicleNumber',
            'office_comments' => 'text|null|src:office_monitoring.OtherComments',
            'created_by_name' => 'str:100|null|src:Created_By', 'edited_by_name' => 'str:100|null|src:Edited_By',
        ]],
        'visit_answers' => ['group' => 'field', 'scope' => 'city', 'source' => 'visit.Ans1..7 + rehabvisit.Ans1..15 + office_monitoring.Ans1..6', 'note' => 'one row per question; replaces the wide AnsN / AnsN_Value columns of three tables', 'columns' => [
            'visit_id' => 'fk:visits', 'form' => 'enum:visit,rehab,office_monitoring', 'question_number' => 'tinyint',
            'answer_text' => 'text|null', 'answer_value' => 'int|null',
        ]],
        'visit_visitors' => ['group' => 'field', 'scope' => 'city', 'source' => 'visit_user', 'columns' => [
            'visit_id' => 'fk:visits|src:Visit_ID', 'account_id' => 'fk:web_accounts|src:User_ID|tx:account',
        ]],
        'me_visits' => ['group' => 'field', 'scope' => 'city', 'source' => 'mevisit', 'legacy_key' => 'ID', 'note' => 'the desktop keys M&E visits by person; project_id is filled from the Kobo monitoring record or the person\'s only project', 'columns' => [
            'person_id' => 'fk:people|src:Person_ID|tx:person', 'project_id' => 'fk:projects|null', 'visit_number' => 'str:20|null|src:Number',
            'kind' => 'str:30|null|src:Kind', 'type' => 'str:30|null|src:Type', 'visit_date' => 'date|null|src:Date|tx:date',
            'profit' => 'dec:15,2|null|src:Profit|tx:money', 'answer_1' => 'text|null|src:Ans1', 'answer_2' => 'text|null|src:Ans2',
            'indicators' => 'text|null|src:Indicators', 'notes' => 'text|null|src:Notes', 'result' => 'int|null|src:Result',
            'created_by_name' => 'str:100|null|src:Created_By', 'edited_by_name' => 'str:100|null|src:Edited_By',
        ]],
        'me_visit_answers' => ['group' => 'field', 'scope' => 'city', 'source' => 'mevisit_answer', 'columns' => [
            'me_visit_id' => 'fk:me_visits|src:Visit_ID', 'me_question_id' => 'fk:me_questions|src:Question_ID|tx:lookup',
            'me_answer_id' => 'fk:me_answers|null|src:Answer_ID|tx:lookup', 'notes' => 'text|null|src:Notes',
        ]],
        'me_visit_visitors' => ['group' => 'field', 'scope' => 'city', 'source' => 'mevisit_user', 'columns' => [
            'me_visit_id' => 'fk:me_visits|src:Visit_ID', 'account_id' => 'fk:web_accounts|src:User_ID|tx:account', 'mark' => 'str:20|null|src:Mark',
        ]],

        // ---------------------------------------------------------------- Kobo
        'kobo_forms' => ['group' => 'kobo', 'scope' => 'city', 'source' => 'kobo_form_mapping + kobo_monitoring_field_mapping + kobo_opening_field_mapping + kobo_monitoring_stage_mapping (joined on Kobo_Form_UID)', 'note' => 'UNIQUE(city_id, form_uid)', 'columns' => [
            'form_uid' => 'str:64|src:Kobo_Form_UID', 'form_name' => 'str:255|null|src:Kobo_Form_Name', 'governorate' => 'str:50|null|src:Governorate',
            'visit_type' => 'str:50|null|src:Visit_Type', 'visit_category' => 'str:50|null|src:Visit_Category', 'target_table' => 'str:60|null|src:Target_Table',
            'is_active' => 'bool|src:Is_Active', 'project_number_field' => 'str:255|null', 'visitor_choice_field' => 'str:255|null',
            'visitor_text_field' => 'str:255|null', 'vehicle_number_field' => 'str:255|null', 'stage_field' => 'str:255|null', 'fixed_stage' => 'tinyint|null',
        ]],
        'kobo_submissions' => ['group' => 'kobo', 'scope' => 'city', 'source' => 'kobo_submission', 'columns' => [
            'root_uuid' => 'str:64|index|src:Kobo_Root_UUID', 'current_uuid' => 'str:64|null|src:Kobo_Current_UUID', 'kobo_submission_id' => 'str:64|null|src:Kobo_Submission_ID',
            'form_uid' => 'str:64|null|src:Kobo_Form_ID', 'form_version' => 'str:64|null|src:Kobo_Form_Version', 'form_name' => 'str:255|null|src:Kobo_Form_Name',
            'submitted_at' => 'datetime|null|src:Kobo_Submission_Time', 'submitted_by' => 'str:100|null|src:Kobo_Submitted_By', 'kobo_status' => 'str:50|null|src:Kobo_Status',
            'validation_status' => 'text|null|src:Kobo_Validation_Status', 'is_deleted_in_kobo' => 'bool|src:Kobo_Is_Deleted', 'deleted_in_kobo_at' => 'datetime|null|src:Kobo_Deleted_At',
            'sync_status' => 'str:30|null|src:Sync_Status', 'local_table' => 'str:60|null|src:Local_Table_Name', 'local_record_id' => 'uint|null|src:Local_Record_ID',
            'raw_json' => 'json|null|src:Raw_JSON', 'raw_json_hash' => 'char:64|null|src:Raw_JSON_Hash', 'error_message' => 'text|null|src:Error_Message',
            'created_at' => 'datetime|null|src:Created_At|tx:date', 'updated_at' => 'datetime|null|src:Updated_At|tx:date',
        ], 'note' => 'local_table/local_record_id are re-pointed to visits.id or me_visits.id'],
        'kobo_questions' => ['group' => 'kobo', 'scope' => 'city', 'source' => 'kobo_question', 'columns' => [
            'governorate' => 'str:50|null|src:Governorate', 'question_key' => 'char:64|src:Question_Key', 'label' => 'text|null|src:Label', 'answer_family' => 'str:50|null|src:Answer_Family',
        ]],
        'kobo_question_versions' => ['group' => 'kobo', 'scope' => 'city', 'source' => 'kobo_question_version', 'columns' => [
            'governorate' => 'str:50|null|src:Governorate', 'form_uid' => 'str:64|src:Kobo_Form_UID', 'form_version' => 'str:64|src:Form_Version',
            'field_path' => 'str:255|src:Field_Path', 'question_key' => 'char:64|src:Question_Key',
        ]],
        'kobo_monitoring_records' => ['group' => 'kobo', 'scope' => 'city', 'source' => 'kobo_monitoring_record', 'columns' => [
            'kobo_submission_id' => 'fk:kobo_submissions|src:Submission_ID', 'project_id' => 'fk:projects|null|src:MicroProject_ID|tx:project',
            'person_id' => 'fk:people|null|src:Person_ID|tx:person', 'person_role' => 'str:30|null|src:Person_Role', 'visit_number' => 'str:20|null|src:Visit_Number',
            'visit_kind' => 'str:30|null|src:Visit_Kind', 'visit_date' => 'date|null|src:Visit_Date|tx:date', 'me_visit_id' => 'fk:me_visits|null|src:Legacy_Visit_ID',
            'legacy_content_hash' => 'char:64|null|src:Legacy_Content_Hash', 'legacy_profit_known' => 'bool|null|src:Legacy_Profit_Known', 'legacy_answers_complete' => 'bool|null|src:Legacy_Answers_Complete',
        ]],
        'kobo_person_reviews' => ['group' => 'kobo', 'scope' => 'city', 'source' => 'kobo_person_review', 'columns' => [
            'kobo_submission_id' => 'fk:kobo_submissions|src:Submission_ID', 'project_id' => 'fk:projects|null|src:Project_ID|tx:project',
            'source_hash' => 'char:64|null|src:Source_Hash', 'kobo_name' => 'text|null|src:Kobo_Name', 'person_id' => 'fk:people|null|src:Person_ID|tx:person',
            'relationship_hash' => 'char:64|null|src:Relationship_Hash', 'state' => 'str:30|src:State', 'revision' => 'int|src:Revision',
        ]],
        'kobo_person_review_audits' => ['group' => 'kobo', 'scope' => 'city', 'source' => 'kobo_person_review_audit', 'columns' => [
            'kobo_submission_id' => 'fk:kobo_submissions|src:Submission_ID', 'project_id' => 'fk:projects|null|src:Project_ID|tx:project', 'person_id' => 'fk:people|null|src:Person_ID|tx:person',
            'decision' => 'str:30|src:Decision', 'reason' => 'text|null|src:Reason', 'actor_name' => 'str:100|null|src:Actor', 'actor_account_id' => 'fk:web_accounts|null|src:Actor_ID|tx:account',
            'recorded_at' => 'datetime|src:Recorded_UTC', 'source_hash' => 'char:64|null|src:Source_Hash', 'relationship_hash' => 'char:64|null|src:Relationship_Hash',
            'kobo_name' => 'text|null|src:Kobo_Name', 'candidate_json' => 'json|null|src:Candidate_JSON',
        ]],
        'kobo_sync_conflicts' => ['group' => 'kobo', 'scope' => 'city', 'source' => 'kobo_sync_conflict', 'columns' => [
            'incoming_submission_id' => 'fk:kobo_submissions|src:Incoming_ID', 'existing_submission_id' => 'fk:kobo_submissions|null|src:Existing_ID',
            'me_visit_id' => 'fk:me_visits|null|src:Visit_ID', 'incoming_hash' => 'char:64|null|src:Incoming_Hash', 'existing_hash' => 'char:64|null|src:Existing_Hash',
            'state' => 'str:30|src:State', 'revision' => 'int|src:Revision', 'decision' => 'str:30|null|src:Decision', 'reason' => 'text|null|src:Reason',
            'decided_by_name' => 'str:100|null|src:Decided_By', 'decided_by_account_id' => 'fk:web_accounts|null|src:Decided_User_ID|tx:account',
            'decided_at' => 'datetime|null|src:Decided_At', 'applied_at' => 'datetime|null|src:Applied_At',
        ]],
        'kobo_sync_conflict_audits' => ['group' => 'kobo', 'scope' => 'city', 'source' => 'kobo_sync_conflict_audit', 'columns' => [
            'kobo_sync_conflict_id' => 'fk:kobo_sync_conflicts|src:Conflict_ID', 'event' => 'str:30|src:Event', 'decision' => 'str:30|null|src:Decision',
            'reason' => 'text|null|src:Reason', 'actor_name' => 'str:100|null|src:Actor', 'actor_account_id' => 'fk:web_accounts|null|src:Actor_User_ID|tx:account',
            'recorded_at' => 'datetime|src:Recorded_At', 'incoming_json' => 'json|null|src:Incoming_JSON', 'existing_json' => 'json|null|src:Existing_JSON',
        ]],
        'kobo_user_mappings' => ['group' => 'kobo', 'scope' => 'city', 'source' => 'kobo_user_mapping', 'columns' => [
            'form_uid' => 'str:64|src:Kobo_Form_UID', 'kobo_name' => 'str:100|src:Kobo_Name', 'display_name' => 'str:255|null|src:Display_Name',
            'account_id' => 'fk:web_accounts|null|src:User_ID|tx:account', 'is_ignored' => 'bool|src:Is_Ignored', 'is_active' => 'bool|src:Is_Active',
        ]],
        'kobo_visit_visitors' => ['group' => 'kobo', 'scope' => 'city', 'source' => 'kobo_visit_visitor', 'columns' => [
            'kobo_submission_id' => 'fk:kobo_submissions|src:Submission_ID', 'visitor_order' => 'tinyint|src:Visitor_Order', 'kobo_name' => 'text|null|src:Kobo_Name',
            'display_name' => 'text|null|src:Display_Name', 'account_id' => 'fk:web_accounts|null|src:User_ID|tx:account',
        ]],

        // ---------------------------------------------------------------- profession meetings
        'profession_meetings' => ['group' => 'meetings', 'scope' => 'city', 'source' => 'profession_meeting', 'columns' => [
            'career_id' => 'fk:careers|null|src:Career_ID|tx:lookup', 'project_subcategory_id' => 'fk:project_subcategories|null|src:SubCategory_ID|tx:lookup',
            'meeting_date' => 'date|null|src:MeetingDate|tx:date', 'place' => 'str:255|null|src:Place', 'invited_count' => 'smallint|null|src:InvitedCount',
            'attendance_count' => 'smallint|null|src:AttendanceCount', 'absence_count' => 'smallint|null|src:AbsenceCount',
            'paper_registrar_account_id' => 'fk:web_accounts|null|src:PaperRegistrar_UserID|tx:account', 'program_registrar_account_id' => 'fk:web_accounts|null|src:ProgramRegistrar_UserID|tx:account',
            'edited_by_account_id' => 'fk:web_accounts|null|src:Edited_By_UserID|tx:account', 'record_state' => 'enum:draft,final|src:Record_State',
            'minutes_notes' => 'text|null|src:Minutes_Notes',
            'created_at' => 'datetime|null|src:Created_At|tx:date', 'updated_at' => 'datetime|null|src:Updated_At|tx:date',
        ], 'note' => 'Aleppo 22 Oct rows have no Record_State: imported as final'],
        'profession_meeting_careers' => ['group' => 'meetings', 'scope' => 'city', 'source' => 'profession_meeting_career', 'columns' => [
            'profession_meeting_id' => 'fk:profession_meetings|src:Meeting_ID', 'career_id' => 'fk:careers|src:Career_ID|tx:lookup',
        ]],
        'profession_meeting_answers' => ['group' => 'meetings', 'scope' => 'city', 'source' => 'profession_meeting_answer', 'columns' => [
            'profession_meeting_id' => 'fk:profession_meetings|src:Meeting_ID', 'profession_question_id' => 'fk:profession_questions|src:Question_ID|tx:lookup',
            'value_text' => 'text|null|src:Value_Text', 'value_number' => 'int|null|src:Value_Number',
        ]],
        'profession_meeting_option_answers' => ['group' => 'meetings', 'scope' => 'city', 'source' => 'profession_meeting_option_answer', 'columns' => [
            'profession_meeting_id' => 'fk:profession_meetings|src:Meeting_ID', 'profession_option_id' => 'fk:profession_options|src:Option_ID|tx:lookup',
            'is_selected' => 'bool|src:Is_Selected', 'rank_value' => 'int|null|src:Rank_Value', 'other_text' => 'str:255|null|src:Other_Text',
        ]],
        'profession_meeting_attendees' => ['group' => 'meetings', 'scope' => 'city', 'source' => 'profession_meeting_attendee', 'columns' => [
            'profession_meeting_id' => 'fk:profession_meetings|src:Meeting_ID', 'person_id' => 'fk:people|null|src:Person_ID|tx:person',
            'project_id' => 'fk:projects|null|src:MicroProject_ID|tx:project', 'attendee_name' => 'str:255|null|src:Attendee_Name',
            'speciality' => 'str:255|null|src:Speciality', 'sort_order' => 'smallint|src:Sort_Order',
        ]],
        'profession_meeting_participants' => ['group' => 'meetings', 'scope' => 'city', 'source' => 'profession_meeting_participant', 'columns' => [
            'profession_meeting_id' => 'fk:profession_meetings|src:Meeting_ID', 'profession_question_id' => 'fk:profession_questions|null|src:Question_ID|tx:lookup',
            'person_id' => 'fk:people|null|src:Person_ID|tx:person', 'project_id' => 'fk:projects|null|src:MicroProject_ID|tx:project',
            'person_name' => 'str:255|null|src:Person_Name', 'speciality' => 'str:255|null|src:Speciality', 'notes' => 'str:255|null|src:Notes', 'sort_order' => 'smallint|src:Sort_Order',
        ]],
        'profession_meeting_brands' => ['group' => 'meetings', 'scope' => 'city', 'source' => 'profession_meeting_brand', 'columns' => [
            'profession_meeting_id' => 'fk:profession_meetings|src:Meeting_ID', 'brand_name' => 'str:255|src:Brand_Name', 'sort_order' => 'smallint|src:Sort_Order',
        ]],
        'profession_meeting_challenges' => ['group' => 'meetings', 'scope' => 'city', 'source' => 'profession_meeting_challenge', 'columns' => [
            'profession_meeting_id' => 'fk:profession_meetings|src:Meeting_ID', 'challenge' => 'str:255|src:Challenge', 'challenge_count' => 'int|null|src:Challenge_Count',
            'suggested_solution' => 'str:255|null|src:Suggested_Solution', 'sort_order' => 'smallint|src:Sort_Order',
        ]],
        'profession_meeting_competitions' => ['group' => 'meetings', 'scope' => 'city', 'source' => 'profession_meeting_competition', 'columns' => [
            'profession_meeting_id' => 'fk:profession_meetings|src:Meeting_ID', 'competition_level' => 'str:100|src:Competition_Level', 'count_value' => 'int|null|src:CountValue',
            'reason' => 'str:255|null|src:Reason', 'sort_order' => 'smallint|src:Sort_Order',
        ]],
        'profession_meeting_equipment' => ['group' => 'meetings', 'scope' => 'city', 'source' => 'profession_meeting_equipment', 'columns' => [
            'profession_meeting_id' => 'fk:profession_meetings|src:Meeting_ID', 'specialization' => 'str:255|null|src:Specialization', 'equipment' => 'text|null|src:Equipment', 'sort_order' => 'smallint|src:Sort_Order',
        ]],
        'profession_meeting_seasons' => ['group' => 'meetings', 'scope' => 'city', 'source' => 'profession_meeting_season', 'columns' => [
            'profession_meeting_id' => 'fk:profession_meetings|src:Meeting_ID', 'season_count' => 'int|null|src:Season_Count', 'from_period' => 'str:50|null|src:From_Period',
            'to_period' => 'str:50|null|src:To_Period', 'reason' => 'str:255|null|src:Reason', 'sort_order' => 'smallint|src:Sort_Order',
        ]],
        'profession_meeting_minutes' => ['group' => 'meetings', 'scope' => 'city', 'source' => 'profession_meeting_minute', 'columns' => [
            'profession_meeting_id' => 'fk:profession_meetings|src:Meeting_ID', 'profession_section_id' => 'fk:profession_sections|src:Section_ID|tx:lookup', 'notes' => 'text|null|src:Notes',
        ]],

        // ---------------------------------------------------------------- staff, notices, files, log
        // v1.1 addendum: the account tables are defined explicitly. Their columns are kept from the
        // web app (migrations 000005/000009); only the links to the removed layers change.
        'legacy_staff_users' => ['group' => 'staff', 'scope' => 'explicit', 'source' => 'user', 'legacy_key' => 'UserID', 'addendum' => 'جديد: بدل web_principals. مستخدمو البرنامج لكل مدينة مع كلمة مرورهم المشفرة، لأول دخول وربط السجلات القديمة بالحسابات', 'unique' => [['city_id', 'legacy_user_id']], 'columns' => [
            'id' => 'id', 'city_id' => 'fk:cities', 'legacy_user_id' => 'int|src:UserID', 'username' => 'str:100|src:UserName',
            'email' => 'str:190|null|src:Email', 'password_hash' => 'str:255|null|src:Password', 'legacy_role_id' => 'int|null|src:UserRoleID',
            'is_visitor' => 'bool|src:IsVisitor|tx:bool01', 'is_me' => 'bool|src:IsME|tx:bool01', 'is_communication' => 'bool|src:IsCommunication|tx:bool01',
            'is_cashier' => 'bool|src:IsCashier|tx:bool01', 'disabled_at' => 'datetime|null', 'created_at' => 'datetime', 'updated_at' => 'datetime',
        ], 'note' => 'password_hash keeps the desktop PBKDF2-SHA256 value; it is checked on first web login and the account then gets an Argon2id hash. Role 6 (out of service) gets disabled_at. ProfilePicture is not imported'],
        'web_accounts' => ['group' => 'staff', 'scope' => 'explicit', 'addendum' => 'تعديل: credential_principal_id يصبح credential_legacy_user_id ويرتبط بـ legacy_staff_users', 'note' => 'CHECK (password_hash IS NOT NULL OR credential_legacy_user_id IS NOT NULL)', 'columns' => [
            'id' => 'id', 'username' => 'varbinary:800|unique', 'email' => 'str:190|null|unique', 'password_hash' => 'str:255|null',
            'password_changed_at' => 'datetime|null', 'remember_token' => 'str:100|null', 'credential_legacy_user_id' => 'fk:legacy_staff_users|null', 'disabled_at' => 'datetime|null',
            'created_at' => 'datetime', 'updated_at' => 'datetime',
        ]],
        'account_legacy_links' => ['group' => 'staff', 'scope' => 'explicit', 'addendum' => 'تعديل: الربط بـ (city_id, legacy_staff_user_id) بدل (source_id, principal_id)', 'unique' => [['legacy_staff_user_id'], ['account_id', 'legacy_staff_user_id']], 'note' => 'used by tx:account: (city, legacy UserID) -> account', 'columns' => [
            'id' => 'id', 'account_id' => 'fk:web_accounts', 'city_id' => 'fk:cities', 'legacy_staff_user_id' => 'fk:legacy_staff_users',
            'decision_locator' => 'varbinary:1024', 'reviewed_at' => 'datetime', 'revoked_at' => 'datetime|null',
        ]],
        'account_city_capabilities' => ['group' => 'staff', 'scope' => 'explicit', 'addendum' => 'بدون تغيير', 'unique' => [['account_id', 'city_id', 'capability']], 'columns' => [
            'id' => 'id', 'account_id' => 'fk:web_accounts', 'city_id' => 'fk:cities', 'capability' => 'str:64',
            'decision_locator' => 'varbinary:1024', 'granted_at' => 'datetime', 'revoked_at' => 'datetime|null',
        ]],
        'account_city_roles' => ['group' => 'staff', 'scope' => 'explicit', 'source' => 'user.UserRoleID + role', 'addendum' => 'بدون تغيير', 'unique' => [['account_id', 'city_id', 'role']], 'columns' => [
            'id' => 'id', 'account_id' => 'fk:web_accounts', 'city_id' => 'fk:cities', 'role' => 'str:32',
            'decision_locator' => 'varbinary:1024', 'assigned_at' => 'datetime', 'revoked_at' => 'datetime|null',
        ]],
        'account_city_tasks' => ['group' => 'staff', 'scope' => 'explicit', 'source' => 'task_user', 'addendum' => 'تعديل: المهمة ترتبط بـ task_definitions (task_definition_id) بدل op_task', 'unique' => [['account_id', 'city_id', 'task_definition_id']], 'columns' => [
            'id' => 'id', 'account_id' => 'fk:web_accounts|src:User_ID|tx:account', 'city_id' => 'fk:cities', 'task_definition_id' => 'fk:task_definitions|src:Task_ID|tx:lookup',
            'assigned_at' => 'datetime', 'revoked_at' => 'datetime|null',
        ]],
        'account_password_resets' => ['group' => 'staff', 'scope' => 'explicit', 'addendum' => 'بدون تغيير', 'unique' => [['token_sha256']], 'columns' => [
            'id' => 'id', 'account_id' => 'fk:web_accounts', 'token_sha256' => 'binary:32', 'requested_at' => 'datetime',
            'expires_at' => 'datetime', 'used_at' => 'datetime|null',
        ]],
        'account_audit_events' => ['group' => 'staff', 'scope' => 'explicit', 'addendum' => 'v1.3: إضافة details (الحقول التي تغيّرت، قبل وبعد)', 'columns' => [
            'id' => 'id', 'actor_account_id' => 'fk:web_accounts|null', 'subject_account_id' => 'fk:web_accounts|null', 'city_id' => 'fk:cities|null',
            'event_type' => 'str:64', 'outcome' => 'enum:succeeded,denied,failed', 'subject_type' => 'str:32|null', 'subject_id' => 'uint|null',
            'decision_locator' => 'varbinary:1024|null', 'details' => 'json|null', 'occurred_at' => 'datetime',
        ]],
        'audit_events' => ['group' => 'staff', 'scope' => 'explicit', 'addendum' => 'تعديل: city_id بدل source_id، وactor_account_id (الحساب) بدل actor_principal_id', 'note' => 'every web action from now on', 'columns' => [
            'id' => 'id', 'city_id' => 'fk:cities|null', 'actor_account_id' => 'fk:web_accounts|null', 'event_type' => 'str:64',
            'outcome' => 'enum:succeeded,denied,failed', 'subject_type' => 'str:32|null', 'subject_id' => 'uint|null', 'request_id' => 'binary:16|null',
            'decision_locator' => 'varbinary:1024|null', 'occurred_at' => 'datetime',
        ]],
        'saved_views' => ['group' => 'staff', 'scope' => 'explicit', 'addendum' => 'v1.5 (مسودة): جديد — العروض والتقارير المحفوظة', 'note' => 'spec/columns hold field keys and lookup ids only; never personal data or free-text search terms. No city_id: results are always scoped to the viewer\'s permitted cities at run time', 'unique' => [['account_id', 'dataset', 'kind', 'name']], 'indexes' => [['account_id', 'dataset']], 'columns' => [
            'id' => 'id', 'account_id' => 'fk:web_accounts', 'dataset' => 'str:32', 'kind' => 'enum:view,report', 'name' => 'str:120',
            'spec' => 'json', 'columns' => 'json|null', 'is_shared' => 'bool', 'is_default' => 'bool',
            'created_at' => 'datetime', 'updated_at' => 'datetime',
        ]],
        'ai_queries' => ['group' => 'staff', 'scope' => 'explicit', 'addendum' => 'v1.5 (مسودة): جديد — سجل استعلامات الذكاء الاصطناعي', 'note' => 'append-only; prompt stored only after local redaction of national numbers and names; index serves the per-user daily limit', 'indexes' => [['account_id', 'created_at']], 'columns' => [
            'id' => 'id', 'account_id' => 'fk:web_accounts', 'dataset' => 'str:32', 'prompt' => 'text', 'spec' => 'json|null',
            'status' => 'enum:ok,rejected,error', 'model' => 'str:64', 'input_tokens' => 'uint', 'output_tokens' => 'uint', 'duration_ms' => 'uint',
            'created_at' => 'datetime',
        ]],
        'reports' => ['group' => 'staff', 'scope' => 'explicit', 'addendum' => 'v1.9: جديد — تقارير صفحة التقارير المحفوظة', 'note' => 'pages hold author text and data definitions only, never computed values or records; params hold city ids and a year range. No city_id: values are computed at view time within the cities and permissions of whoever views the report. fk_index false: the unique (account_id, name) serves the foreign key, no further index is approved', 'unique' => [['account_id', 'name']], 'fk_index' => false, 'columns' => [
            'id' => 'id', 'account_id' => 'fk:web_accounts', 'name' => 'str:160', 'template_key' => 'str:32|null', 'params' => 'json', 'pages' => 'json',
            'is_shared' => 'bool|index', 'lock_version' => 'uint', 'created_at' => 'datetime', 'updated_at' => 'datetime',
        ]],
        'desk_layouts' => ['group' => 'staff', 'scope' => 'explicit', 'addendum' => 'v1.11: جديد — ترتيب صفحة «مكتبي» لكل حساب', 'note' => 'layout holds card keys (kinds, saved view ids, project ids) and a hidden flag only, never personal data; checked against permissions and cities on every read, so it grants nothing. fk_index false: the unique (account_id) serves the foreign key', 'unique' => [['account_id']], 'fk_index' => false, 'columns' => [
            'id' => 'id', 'account_id' => 'fk:web_accounts', 'layout' => 'json', 'created_at' => 'datetime', 'updated_at' => 'datetime',
        ]],
        'web_notices' => ['group' => 'staff', 'scope' => 'explicit', 'source' => 'user_notification', 'legacy_key' => 'ID', 'addendum' => 'تعديل: حذف source_id، وproject_id يرتبط بـ projects، وloan_installment_id (القسط) بدل pay_key، وإضافة legacy_id وretired_by_kobo (معلن عنهما في v1)', 'unique' => [['city_id', 'legacy_id']], 'note' => 'kind IN (visit, clearance, payment, trophy, executive_file, state, purchases, message); kobo_visit_schedule.Retired sets retired_by_kobo', 'columns' => [
            'id' => 'id', 'city_id' => 'fk:cities', 'legacy_id' => 'int|null', 'account_id' => 'fk:web_accounts|null|src:User_ID|tx:account',
            'sender_account_id' => 'fk:web_accounts|null|src:Sender_ID|tx:account', 'project_id' => 'fk:projects|null|src:MicroProject_ID|tx:project',
            'project_number' => 'int|null', 'loan_installment_id' => 'fk:loan_installments|null|src:Pay_ID', 'legacy_pay_key' => 'int|null|src:Pay_ID', 'kind' => 'str:32',
            'notice_date' => 'date|src:Date|tx:date', 'original_date' => 'date|null', 'title' => 'str:255|src:P_Name', 'body' => 'text|src:Body',
            'note' => 'text|null|src:Note', 'change_reason' => 'text|null', 'seen' => 'bool|src:Seen|tx:bool01', 'retired_by_kobo' => 'bool',
            'created_at' => 'datetime',
        ]],
        'attachments' => ['group' => 'staff', 'scope' => 'city', 'source' => 'image + file + profession_meeting_attachment', 'note' => 'image rows point to FTP files (image_NewPath); file rows hold the content in the database (Aleppo, 32 rows) and are written to private storage', 'columns' => [
            'project_id' => 'fk:projects|null|tx:project', 'person_id' => 'fk:people|null|tx:person', 'profession_meeting_id' => 'fk:profession_meetings|null',
            'attachment_type_id' => 'fk:attachment_types|null|tx:lookup', 'original_name' => 'str:255|null', 'stored_path' => 'str:500|null|tx:file',
            'extension' => 'str:10|null', 'legacy_source' => 'enum:image,file,meeting', 'uploaded_by_account_id' => 'fk:web_accounts|null|tx:account', 'uploaded_at' => 'datetime|null',
        ]],
        'desktop_activity_log' => ['group' => 'staff', 'scope' => 'city', 'source' => 'log', 'note' => 'read-only history of the desktop log (about 660,000 rows); new activity goes to audit_events', 'columns' => [
            'log_type' => 'str:255|null|src:Log_Type', 'on_table' => 'str:100|null|src:Log_OnTable', 'user_name' => 'str:100|null|src:Log_User',
            'logged_at' => 'datetime|null|src:Log_Date|tx:date', 'seen' => 'bool|null|src:Log_Seen|tx:bool01',
        ]],

        // ---------------------------------------------------------------- official papers (v1.6, draft)
        'city_paper_settings' => ['group' => 'papers', 'scope' => 'city', 'unique' => [['city_id']], 'addendum' => 'v1.6 (مسودة): جديد — إعدادات الفرع التي تطبعها كل ورقة', 'columns' => [
            'address_ar' => 'str:255|null', 'address_en' => 'str:255|null', 'phone_1' => 'str:40|null', 'phone_2' => 'str:40|null', 'complaints_phone' => 'str:40|null',
            'office_days' => 'str:255|null', 'office_hours' => 'str:255|null', 'notes' => 'text|null',
        ]],
        'city_paper_signatories' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — أصحاب التواقيع والممثل القانوني لكل مدينة', 'columns' => [
            'role' => 'enum:director,projects_manager,finance_manager,purchasing_officer,legal_representative', 'full_name' => 'str:200',
            'father_name' => 'str:100|null', 'mother_name' => 'str:100|null', 'birth_date' => 'date|null', 'registration_place' => 'str:100|null',
            'national_number' => 'str:60|null', 'id_issue_text' => 'str:100|null', 'valid_from' => 'date|null', 'valid_to' => 'date|null',
        ]],
        'project_vehicles' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — مركبة المشروع', 'columns' => [
            'project_id' => 'fk:projects', 'purchase_id' => 'fk:purchases|null', 'plate_number' => 'str:30|null', 'chassis_number' => 'str:60|null', 'engine_number' => 'str:60|null',
            'make' => 'str:100|null', 'model' => 'str:100|null', 'model_year' => 'str:10|null', 'color' => 'str:50|null', 'registration_place' => 'str:100|null', 'ownership_note' => 'text|null',
        ]],
        'project_solar_systems' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — منظومة الطاقة الشمسية', 'columns' => [
            'project_id' => 'fk:projects', 'purchase_id' => 'fk:purchases|null', 'description' => 'text|null', 'panels_count' => 'smallint|null', 'panel_watts' => 'int|null',
            'inverter_text' => 'str:255|null', 'batteries_text' => 'str:255|null',
        ]],
        'project_equipment_items' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — بنود المعدات', 'columns' => [
            'project_id' => 'fk:projects', 'purchase_id' => 'fk:purchases|null', 'name' => 'str:255', 'brand' => 'str:255|null', 'serial_number' => 'str:100|null', 'quantity' => 'int|null',
            'item_condition' => 'enum:new,used|null', 'price' => 'dec:15,2|null', 'notes' => 'text|null',
        ]],
        'project_deed_terms' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — شروط الصك لكل مشروع ونوع', 'columns' => [
            'project_id' => 'fk:projects', 'deed_kind' => 'enum:tools,tools_agri,solar,solar_agri,vehicles', 'grace_months' => 'smallint|null', 'recovery_rate' => 'dec:5,2|null',
            'season_start_on' => 'date|null', 'medicines_amount' => 'dec:15,2|null', 'delivery_month_year' => 'str:20|null', 'notes' => 'text|null',
        ]],
        'sale_contracts' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — عقدا البيع (مركبة / معدات)', 'columns' => [
            'project_id' => 'fk:projects', 'purchase_id' => 'fk:purchases|null', 'kind' => 'enum:vehicle,equipment', 'seller_name' => 'str:255|null', 'seller_details' => 'text|null',
            'subject_text' => 'text|null', 'price' => 'dec:15,2|null', 'currency' => 'str:3|null', 'signed_on' => 'date|null', 'handover_on' => 'date|null', 'handover_time' => 'str:10|null',
            'notice_address' => 'text|null', 'witness_1' => 'str:200|null', 'witness_2' => 'str:200|null',
        ]],
        'partnership_contracts' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — عقد شركة المحاصة', 'columns' => [
            'project_id' => 'fk:projects', 'purpose' => 'text|null', 'financed_equipment' => 'text|null', 'work_text' => 'text|null', 'duration_months' => 'smallint|null',
            'starts_on' => 'date|null', 'ends_on' => 'date|null', 'profit_period' => 'str:100|null', 'signed_on' => 'date|null', 'notice_address' => 'text|null',
        ]],
        'purchase_requests' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — طلب مشتريات', 'columns' => [
            'project_id' => 'fk:projects', 'requested_on' => 'date|null', 'notes' => 'text|null',
        ]],
        'purchase_request_items' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — بنود طلب المشتريات', 'columns' => [
            'purchase_request_id' => 'fk:purchase_requests', 'material' => 'str:255', 'item_kind' => 'str:100|null', 'quantity' => 'int|null', 'material_state' => 'enum:new,used|null',
        ]],
        'price_quotes' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — قائمة عرض أسعار', 'columns' => [
            'project_id' => 'fk:projects', 'supplier_name' => 'str:255|null', 'quoted_on' => 'date|null', 'notes' => 'text|null',
        ]],
        'price_quote_items' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — بنود عرض الأسعار', 'columns' => [
            'price_quote_id' => 'fk:price_quotes', 'item_name' => 'str:255', 'quantity' => 'int|null', 'unit_price' => 'dec:15,2|null',
        ]],
        'equipment_receipts' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — تعهد استلام المعدات', 'columns' => [
            'project_id' => 'fk:projects', 'received_on' => 'date|null', 'notes' => 'text|null',
        ]],
        'equipment_returns' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — مرتجع معدات وبضائع', 'columns' => [
            'project_id' => 'fk:projects', 'returned_on' => 'date|null', 'notes' => 'text|null',
        ]],
        'equipment_return_items' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — بنود المرتجع', 'columns' => [
            'equipment_return_id' => 'fk:equipment_returns', 'equipment_item_id' => 'fk:project_equipment_items|null', 'item_name' => 'str:255', 'brand' => 'str:255|null',
            'serial_number' => 'str:100|null', 'technical_state' => 'str:255|null', 'notes' => 'text|null',
        ]],
        'disbursement_requests' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — طلب صرف', 'columns' => [
            'project_id' => 'fk:projects', 'request_number' => 'str:30|null', 'requested_on' => 'date|null', 'hold_amount' => 'dec:15,2|null', 'extra_amount' => 'dec:15,2|null',
            'extra_reason' => 'text|null', 'notes' => 'text|null',
        ]],
        'skills_tests' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — نموذج فحص الخبرة', 'columns' => [
            'project_id' => 'fk:projects', 'checklist_id' => 'fk:checklists|null', 'tested_on' => 'date|null', 'field_text' => 'str:255|null', 'tradesperson_name' => 'str:200|null',
            'volunteer_name' => 'str:200|null', 'level_text' => 'str:100|null', 'applicant_notes' => 'text|null', 'tradesperson_notes' => 'text|null', 'extra_notes' => 'text|null',
        ]],
        'skills_test_stages' => ['group' => 'papers', 'scope' => 'city', 'addendum' => 'v1.6 (مسودة): جديد — مراحل فحص الخبرة التسع', 'columns' => [
            'skills_test_id' => 'fk:skills_tests', 'sort_order' => 'smallint', 'stage_name' => 'str:255|null', 'is_capable' => 'bool|null', 'notes' => 'text|null',
        ]],    ],

    // Source tables that are archived only (kept in the hashed source archive, not imported).
    'not_imported' => [
        'backgrounds' => 'desktop home-screen image',
        'databases' => 'desktop city list; replaced by cities',
        'version' => 'desktop version check',
        'role' => 'role names; mapped to the web roles',
        'level' => 'need levels A/BP/BF/C; not used by the desktop code (v1.2)',
        'manualfile' => 'desktop manual (Aleppo, Latakia 1 row); the web has its own help page',
        'profession_meeting_migration' => 'desktop upgrade marker',
        't1' => 'temporary calculation table',
        'temp_gender' => 'Damascus temporary table',
        'dept' => 'Damascus temporary copy of person_microproject.P_HasDebts; all 2,043 values equal the main table (checked 19 Nov)',
        'work_exp' => 'Damascus older copy of person_microproject.P_WorkYears; 14 of 2,371 values were edited later in the main table, which stays authoritative',
        'resultstable' => 'Homs/AlWadi temporary report table',
        'visit_schedule_temp' => 'Homs temporary table',
        'kobo_monitoring_field_mapping' => 'merged into kobo_forms',
        'kobo_opening_field_mapping' => 'merged into kobo_forms',
        'kobo_monitoring_stage_mapping' => 'merged into kobo_forms',
        'kobo_visit_schedule' => 'merged into web_notices',
        'office_monitoring' => 'merged into visits (office_comments) and visit_answers',
        'rehabvisit' => 'merged into visit_answers',
    ],
];
