<?php

use App\Services\FollowUp\FollowStepDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * X13.1 (14 December 2026): the first list of follow-up steps, so a deployed database has them after `php artisan migrate`.
 * An empty task-definition list (a fresh test database) only leaves the old-task links empty; they are filled by follow:seed-from-old.
 */
return new class extends Migration
{
    public function up(): void
    {
        FollowStepDefaults::install();
    }

    public function down(): void
    {
        if (! DB::table('project_follow_steps')->exists() && ! DB::table('activity_kinds')->whereNotNull('follow_step_id')->exists()) {
            DB::table('follow_steps')->delete();
        }
    }
};
