<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/** X7: the table density toggle (comfortable or compact), kept per browser. */
class TableDensityTest extends TestCase
{
    public function test_the_toolbar_renders_the_density_control_in_both_languages(): void
    {
        $picker = ['items' => [], 'error' => null, 'is_default' => true, 'can_export' => false];
        foreach (['en' => 'Compact table rows', 'ar' => 'تصغير ارتفاع صفوف الجداول'] as $locale => $label) {
            app()->setLocale($locale);
            $html = Blade::render('<x-hc.column-picker :picker="$p"/>', ['p' => $picker]);
            $this->assertStringContainsString('hc-density-toggle', $html);
            $this->assertStringContainsString('aria-label="'.$label.'"', $html);
            $this->assertStringContainsString("'hc-density'", $html);
            $this->assertStringContainsString(__('hc.density.comfortable'), html_entity_decode($html));
        }
    }

    public function test_the_layout_applies_the_saved_density_before_first_paint(): void
    {
        $layout = file_get_contents(resource_path('views/components/layouts/hc.blade.php'));
        $this->assertStringContainsString("localStorage.getItem('hc-density') === 'compact'", $layout);
        $this->assertLessThan(strpos($layout, '@vite'), strpos($layout, "hc-density"));
    }
}
