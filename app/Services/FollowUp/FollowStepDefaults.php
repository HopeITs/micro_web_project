<?php

declare(strict_types=1);

namespace App\Services\FollowUp;

use Illuminate\Support\Facades\DB;

/**
 * The first list of follow-up steps (X13.1, owner decisions of 14 Dec 2026), in order. Gabi's 20 stages plus the steps of the
 * meeting of 12 Dec. `proof` names the record that marks a step done by itself (FollowPath::proofs); `manual` steps are ticked.
 * `task` is the old task board's task with the same meaning: its ticks seed the new path once (follow:seed-from-old).
 * The list stays editable afterwards: these rows are only the start.
 */
final class FollowStepDefaults
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: ?string, 6: string, 7: ?string}> name_ar, name_en, phase, applies_to, applies_when, role, proof, old task */
    public const ROWS = [
        ['تحديد المتطوع المسؤول', 'Responsible volunteer', 'study', 'all', 'always', 'administrator', 'responsible', null],
        ['رأي الطائفة', 'Church opinion', 'study', 'all', 'always', 'data-entry', 'church_opinion', 'الطائفة'],
        ['المفتاحيين', 'Key people', 'study', 'all', 'always', 'data-entry', 'key_people', 'المفتاحيين'],
        ['زيارة المحل', 'Shop visit', 'study', 'all', 'always', 'data-entry', 'checklist_shop_visit', 'زيارة المحل'],
        ['زيارة المنزل', 'Home visit', 'study', 'all', 'always', 'data-entry', 'checklist_home_visit', 'زيارة المنزل'],
        ['فحص الخبرة', 'Skills test', 'study', 'all', 'always', 'data-entry', 'skills_test', null],
        ['اللجنة الأولى', 'First committee', 'study', 'all', 'always', 'administrator', 'team_meeting', 'اجتماع الفريق'],
        ['اللجنة الثانية', 'Second committee', 'study', 'all', 'always', 'administrator', 'checklist_committee', 'اجتماع اللجنة'],
        ['قرار المشروع', 'Project decision', 'study', 'all', 'always', 'administrator', 'decision', null],
        ['التخبير بالحالة', 'Beneficiary told of the decision', 'study', 'all', 'always', null, 'notified', null],
        ['طباعة الـChecklist', 'Checklist printed', 'study', 'all', 'always', 'data-entry', 'checklist_print', null],
        ['كشف المحامي', 'Lawyer check', 'accepted', 'all', 'accepted', 'legal', 'manual', null],
        ['دورة إدارة المشاريع', 'Project management course', 'accepted', 'new', 'accepted', 'data-entry', 'checklist_management_training', null],
        ['عرض السعر', 'Price quote', 'accepted', 'all', 'accepted', null, 'price_quote', null],
        ['توقيع العقد', 'Contract signed', 'accepted', 'all', 'accepted', 'legal', 'contract', 'توقيع العقود'],
        ['أمر الصرف', 'Disbursement order', 'accepted', 'all', 'accepted', 'financial', 'disbursement', null],
        ['Scan الأوراق القانونية', 'Legal papers scanned', 'accepted', 'all', 'accepted', 'data-entry', 'attachment_legal', null],
        ['Scan الأوراق المالية', 'Financial papers scanned', 'accepted', 'all', 'accepted', 'financial', 'attachment_financial', null],
        ['بروتوكول التسليم', 'Handover protocol', 'financed', 'all', 'accepted', null, 'equipment_receipt', null],
        ['الحجز', 'Hold on the equipment', 'financed', 'all', 'accepted', 'legal', 'attachment_hold', null],
        ['الزيارة الافتتاحية', 'Opening visit', 'financed', 'all', 'accepted', 'monitoring', 'visit_opening', 'Opening Visit'],
        ['الزيارة M1', 'Visit M1', 'financed', 'all', 'accepted', 'monitoring', 'me_visit_1', 'M1'],
        ['الزيارة M2', 'Visit M2', 'financed', 'all', 'accepted', 'monitoring', 'me_visit_2', 'M2'],
        ['الزيارة M3', 'Visit M3', 'financed', 'all', 'accepted', 'monitoring', 'me_visit_3', 'M3'],
        ['الزيارة النهائية MFinal', 'Final visit (MFinal)', 'financed', 'all', 'accepted', 'monitoring', 'me_visit_4', 'MFinal'],
        ['الزيارة M5 (زراعية)', 'Visit M5 (agricultural)', 'financed', 'all', 'accepted', 'monitoring', 'me_visit_5', 'M5'],
        ['القصة بالعربي', 'Story in Arabic', 'financed', 'all', 'accepted', 'data-entry', 'website_story', 'Story'],
        ['القصة بالإنكليزي', 'Story in English', 'financed', 'all', 'accepted', 'data-entry', 'website_english', null],
        ['النشر على الموقع', 'Published on the website', 'financed', 'all', 'accepted', 'data-entry', 'website_published', null],
    ];

    /** Inserts the list into an empty table; a table that already has steps is left as it is. Returns how many were added. */
    public static function install(): int
    {
        if (DB::table('follow_steps')->exists()) {
            return 0;
        }
        $now = now();
        foreach (self::ROWS as $i => [$ar, $en, $phase, $to, $when, $role, $proof, $task]) {
            DB::table('follow_steps')->insert([
                'name_ar' => $ar, 'name_en' => $en, 'phase' => $phase, 'applies_to' => $to, 'applies_when' => $when, 'role' => $role, 'proof' => $proof,
                'task_definition_id' => $task === null ? null : DB::table('task_definitions')->where('name_ar', $task)->orderBy('id')->value('id'),
                'sort_order' => ($i + 1) * 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return count(self::ROWS);
    }
}
