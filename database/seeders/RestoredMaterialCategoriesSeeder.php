<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Reference categories from the workbook's Sheet17; no material, project or financial rows. */
final class RestoredMaterialCategoriesSeeder extends Seeder
{
    public const CATEGORIES = [
        'معدات صناعية' => 'Industrial equipment', 'بديل طاقة' => 'Alternative energy',
        'مفروشات' => 'Furniture', 'مواد تجميل' => 'Beauty supplies',
        'مواد طبية' => 'Medical supplies', 'معدات طبية' => 'Medical equipment',
        'مواد مكتبية' => 'Office supplies', 'معدات تجميل' => 'Beauty equipment',
        'كهربائيات' => 'Electrical equipment', 'الكترونيات' => 'Electronics',
    ];

    public function run(): void
    {
        DB::transaction(function () {
            $existing = DB::table('purchasing_categories')->get(['name_ar']);
            $names = $existing->pluck('name_ar')->map(fn ($name) => trim((string) $name))->all();
            $order = (int) DB::table('purchasing_categories')->max('sort_order');
            foreach (self::CATEGORIES as $ar => $en) {
                if (in_array($ar, $names, true)) {
                    continue;
                }
                DB::table('purchasing_categories')->insert([
                    'name_ar' => $ar, 'name_en' => $en, 'sort_order' => ++$order,
                    'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });
    }
}
