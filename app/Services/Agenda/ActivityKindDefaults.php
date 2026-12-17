<?php

declare(strict_types=1);

namespace App\Services\Agenda;

use Illuminate\Support\Facades\DB;

/**
 * The first list of activity kinds (X13.2): the owner's file «نشاطات المايكرو.xlsx» of 15 Dec 2026, 23 activities with indoor / outdoor.
 * «توقيع عرض» in the file is the contract signing (owner, 15 Dec 2026). `step` names the follow-up step the activity carries out:
 * when the activity is done, the step is ticked, and a step done by any other way shows its activity done. The list stays editable.
 */
final class ActivityKindDefaults
{
    /** @var list<array{0: string, 1: string, 2: string, 3: bool, 4: ?string}> name_ar, name_en, place, needs a project, follow step (name_ar) */
    public const ROWS = [
        ['تسجيل استمارة زيرو', 'Zero form registration', 'external', false, null],
        ['تسجيل استمارة كاملة', 'Full form registration', 'external', false, null],
        ['رأي الطائفة', 'Church opinion', 'internal', true, 'رأي الطائفة'],
        ['المفتاحيين', 'Key people', 'internal', true, 'المفتاحيين'],
        ['زيارة محل', 'Shop visit', 'external', true, 'زيارة المحل'],
        ['زيارة منزل', 'Home visit', 'external', true, 'زيارة المنزل'],
        ['فحص خبرة', 'Skills test', 'external', true, 'فحص الخبرة'],
        ['اللجنة الأولى', 'First committee', 'external', true, 'اللجنة الأولى'],
        ['اللجنة الثانية', 'Second committee', 'external', true, 'اللجنة الثانية'],
        ['تخبير حالة', 'Telling the decision', 'internal', true, 'التخبير بالحالة'],
        ['طباعة Checklist', 'Checklist printing', 'internal', true, 'طباعة الـChecklist'],
        ['كشف محامي', 'Lawyer check', 'internal', true, 'كشف المحامي'],
        ['دورة إدارة مشاريع', 'Project management course', 'external', true, 'دورة إدارة المشاريع'],
        ['عرض سعر', 'Price quote', 'internal', true, 'عرض السعر'],
        ['توقيع العقد', 'Contract signing', 'external', true, 'توقيع العقد'],
        ['أمر صرف', 'Disbursement order', 'internal', true, 'أمر الصرف'],
        ['سكانات أوراق قانونية', 'Legal papers scan', 'internal', true, 'Scan الأوراق القانونية'],
        ['بروتوكول تسليم', 'Handover protocol', 'external', true, 'بروتوكول التسليم'],
        ['حجز', 'Hold', 'internal', true, 'الحجز'],
        ['افتتاحية', 'Opening visit', 'external', true, 'الزيارة الافتتاحية'],
        ['قصة مستفيد', 'Beneficiary story', 'internal', true, 'القصة بالعربي'],
        ['زيارات مراقبة وتقييم', 'M&E visit', 'external', true, null],
        ['اجتماع', 'Meeting', 'internal', false, null],
    ];

    /** Inserts the list into an empty table; a table that already has kinds is left as it is. Returns how many were added. */
    public static function install(): int
    {
        if (DB::table('activity_kinds')->exists()) {
            return 0;
        }
        $now = now();
        $steps = DB::table('follow_steps')->pluck('id', 'name_ar');
        foreach (self::ROWS as $i => [$ar, $en, $place, $project, $step]) {
            DB::table('activity_kinds')->insert([
                'name_ar' => $ar, 'name_en' => $en, 'place' => $place, 'needs_project' => $project,
                'follow_step_id' => $step === null ? null : ($steps[$step] ?? null),
                'sort_order' => ($i + 1) * 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return count(self::ROWS);
    }
}
