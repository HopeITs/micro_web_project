<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * X13 (owner, 15 December 2026): four steps of the follow-up path that were ticked by hand now follow the records that prove them —
 * the church's opinion and the key people in the checklist, the team meeting date, and the checklist's printing. Data only, in the
 * approved table `follow_steps` (v1.14); a step whose proof was changed since is left as it is.
 */
return new class extends Migration
{
    private const PROOFS = ['رأي الطائفة' => 'church_opinion', 'المفتاحيين' => 'key_people', 'اللجنة الأولى' => 'team_meeting', 'طباعة الـChecklist' => 'checklist_print'];

    public function up(): void
    {
        foreach (self::PROOFS as $name => $proof) {
            DB::table('follow_steps')->where('name_ar', $name)->where('proof', 'manual')->update(['proof' => $proof, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        foreach (self::PROOFS as $name => $proof) {
            DB::table('follow_steps')->where('name_ar', $name)->where('proof', $proof)->update(['proof' => 'manual', 'updated_at' => now()]);
        }
    }
};
