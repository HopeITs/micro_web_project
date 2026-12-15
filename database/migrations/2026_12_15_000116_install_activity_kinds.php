<?php

use App\Services\Agenda\ActivityKindDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * X13.2 (15 December 2026): the owner's 23 activity kinds (approved table `activity_kinds` of v1.14), each linked to the follow-up
 * step it carries out, so a deployed database has them after `php artisan migrate`. Data only; no table changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        ActivityKindDefaults::install();
    }

    public function down(): void
    {
        if (! DB::table('activities')->exists() && ! DB::table('monthly_targets')->exists()) {
            DB::table('activity_kinds')->delete();
        }
    }
};
