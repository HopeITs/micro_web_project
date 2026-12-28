<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/** X17.1 (owner, 28 December 2026): every list has one row height; the "comfortable / compact" setting of X7 is gone. */
class TableDensityTest extends TestCase
{
    public function test_nothing_of_the_density_setting_is_left(): void
    {
        $left = [];
        foreach (Finder::create()->files()->in([resource_path('views'), resource_path('css'), resource_path('js'), lang_path()]) as $file) {
            // The one line that removes the stored value is the only trace.
            $text = str_replace("localStorage.removeItem('hc-density')", '', $file->getContents());
            if (preg_match("~hc-density|data-density|dataset\\.density|hc\\.density|'density' =>~", $text) === 1) {
                $left[] = $file->getRelativePathname();
            }
        }
        $this->assertSame([], $left);

        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $html = Blade::render('<x-hc.column-picker :picker="$p"/>', ['p' => ['items' => [], 'error' => null, 'is_default' => true, 'can_export' => false]]);
            $this->assertStringContainsString('hc-column-picker', $html);
        }
    }

    public function test_the_stored_value_is_dropped_and_the_one_row_height_exists(): void
    {
        $this->assertStringContainsString("localStorage.removeItem('hc-density')", file_get_contents(resource_path('js/modules/frame.js')));
        $this->assertStringContainsString("import './modules/frame'", file_get_contents(resource_path('js/app.js')));

        $css = file_get_contents(resource_path('css/modules/frame.css'));
        $this->assertStringContainsString("@import './modules/frame.css';", file_get_contents(resource_path('css/app.css')));
        $this->assertStringContainsString('height: 44px; padding-block: 5px;', $css);
        $this->assertStringContainsString('font-size: max(.9rem, 14.4px);', $css);
        $this->assertStringContainsString('-webkit-line-clamp: 2;', $css);
        $this->assertStringContainsString('max-width: 1240px;', $css);
        // A table whose rows hold fields is a form: the rule leaves it alone.
        $this->assertStringContainsString(':not(:has(tbody :is(input:not([type="checkbox"], [type="hidden"]), select, textarea)))', $css);
    }
}
