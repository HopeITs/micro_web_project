<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('attachment_types')->where('name_en', 'Meeting minutes')->exists()) {
            return;
        }

        DB::table('attachment_types')->insert([
            'name_ar' => 'مرفقات المحضر',
            'name_en' => 'Meeting minutes',
            'category' => 'أوراق قانونية - Legal',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Keep the lookup and any existing files intact when rolling back application code.
    }
};
