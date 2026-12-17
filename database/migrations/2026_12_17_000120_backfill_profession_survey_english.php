<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $catalog = json_decode(file_get_contents(database_path('seeders/data/reference-lists.json')), true, 512, JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($catalog): void {
            foreach (['profession_sections', 'profession_questions', 'profession_options'] as $table) {
                foreach ($catalog['lists'][$table] as $entry) {
                    if (empty($entry['name_en'])) {
                        continue;
                    }

                    DB::table($table)->where('name_ar', $entry['name_ar'])
                        ->where(fn ($query) => $query->whereNull('name_en')->orWhere('name_en', ''))
                        ->update(['name_en' => $entry['name_en']]);
                }
            }
        });
    }

    public function down(): void
    {
        // Keep translations, including any later edits, when rolling back application code.
    }
};
