<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * X13 (owner, 17 December 2026): the project page keeps the new follow-up path only. The story becomes three steps (Arabic sent from the
 * website tab, English and published ticked by hand until the dashboard link is finished) and the M&E visits (M1–M3, MFinal, and M5 for agricultural projects) become steps proved by
 * the visit number of their record. Data only, in the approved table `follow_steps` (v1.14). A table without steps is filled later by
 * FollowStepDefaults, which already carries these rows; a step that is already there is left as it is.
 */
return new class extends Migration
{
    /** name_ar, name_en, role, proof, sort_order */
    private const ROWS = [
        ['الزيارة M1', 'Visit M1', 'monitoring', 'me_visit_1', 212],
        ['الزيارة M2', 'Visit M2', 'monitoring', 'me_visit_2', 214],
        ['الزيارة M3', 'Visit M3', 'monitoring', 'me_visit_3', 216],
        ['الزيارة النهائية MFinal', 'Final visit (MFinal)', 'monitoring', 'me_visit_4', 217],
        ['الزيارة M5 (زراعية)', 'Visit M5 (agricultural)', 'monitoring', 'me_visit_5', 218],
        ['القصة بالإنكليزي', 'Story in English', 'data-entry', 'manual', 224],
        ['النشر على الموقع', 'Published on the website', 'data-entry', 'manual', 226],
    ];

    public function up(): void
    {
        if (! DB::table('follow_steps')->exists()) {
            return;
        }
        DB::table('follow_steps')->where('name_ar', 'قصة المستفيد')->where('proof', 'website_story')->update(['name_ar' => 'القصة بالعربي', 'name_en' => 'Story in Arabic', 'sort_order' => 222, 'updated_at' => now()]);
        foreach (self::ROWS as [$ar, $en, $role, $proof, $order]) {
            if (DB::table('follow_steps')->where('name_ar', $ar)->exists()) {
                continue;
            }
            DB::table('follow_steps')->insert(['name_ar' => $ar, 'name_en' => $en, 'phase' => 'financed', 'applies_to' => 'all', 'applies_when' => 'accepted', 'role' => $role,
                'proof' => $proof, 'task_definition_id' => null, 'sort_order' => $order, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('follow_steps')->whereIn('name_ar', array_column(self::ROWS, 0))->delete();
        DB::table('follow_steps')->where('name_ar', 'القصة بالعربي')->where('proof', 'website_story')->update(['name_ar' => 'قصة المستفيد', 'name_en' => 'Beneficiary story', 'updated_at' => now()]);
    }
};
