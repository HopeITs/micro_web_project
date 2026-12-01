<?php

namespace Tests\Unit;

use App\Services\Reports\Saved\ContactNumberCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Rule 2 of the approved `reports` table: author text holding a national or mobile number is refused; ordinary figures pass. Invented numbers. */
class ContactNumberCheckTest extends TestCase
{
    #[DataProvider('numbers')]
    public function test_a_national_or_mobile_number_is_found(string $text): void
    {
        $this->assertTrue(ContactNumberCheck::found($text), $text);
    }

    public static function numbers(): array
    {
        return array_map(fn (string $t) => [$t], [
            'national' => '01010123456',
            'national in a sentence' => 'المستفيد رقم 01010123456، من حمص',
            'national from governorate 10-14' => 'رقم 11234567890',
            'national, Arabic digits' => '٠١٠١٠١٢٣٤٥٦',
            'national, Persian digits' => '۰۱۰۱۰۱۲۳۴۵۶',
            'national, spaces' => '010 1012 3456',
            'national, dashes' => '010-1012-3456',
            'national, spaced dashes' => '010 - 1012 - 3456',
            'national, pairs' => '01 01 01 23 45 6',
            'national, dots' => '010.1012.3456',
            'national, long dash' => '010–1012–3456',
            'national, direction marks' => "010\u{200F}1012\u{200F}3456",
            'national, non-breaking spaces' => "010\u{00A0}1012\u{00A0}3456",
            'national after another figure' => 'الملف 3 0101 0123 456',
            'mobile' => '0933123456',
            'mobile, spaces' => 'للتواصل: 0933 123 456',
            'mobile, dashes' => '0933-123-456',
            'mobile, dots' => '0933.123.456',
            'mobile, brackets' => '(0933) 123456',
            'mobile, brackets and spaces' => '(0933) 123 456',
            'mobile, one dash then spaces' => '0933 - 123 456',
            'mobile after an amount' => 'دفع 250,000 ثم 0933 123 456',
            'mobile, Arabic digits and spaces' => '٠٩٣٣ ١٢٣ ٤٥٦',
            'mobile, one digit at a time' => '0 9 3 3 1 2 3 4 5 6',
            'mobile after a year' => 'منذ 2024 0933123456',
            'international plus' => '+963 933 123 456',
            'international zeros' => '00963933123456',
            'international bare' => '963933123456',
            'international bare, spaced' => '963 933 123 456',
            'international with local zero' => '+963 0933 123 456',
        ]);
    }

    #[DataProvider('figures')]
    public function test_ordinary_figures_pass(string $text): void
    {
        $this->assertFalse(ContactNumberCheck::found($text), $text);
    }

    public static function figures(): array
    {
        return array_map(fn (string $t) => [$t], [
            'commas' => 'المبلغ 1,250,000,000 ل.س',
            'eleven digits with commas' => '15,000,000,000',
            'eleven digits with spaces' => '15 000 000 000',
            'eleven digits with dots' => '15.000.000.000',
            'eleven digits with Arabic marks' => '١٥٬٠٠٠٬٠٠٠٬٠٠٠',
            'spaced amount holding 09' => 'بلغ 1 095 000 000 ليرة',
            'amount with decimals' => '12,500,000,000.50',
            'plain amount' => 'المبلغ 250000000 ليرة',
            'year range' => 'التقرير للأعوام 2019 - 2025',
            'year range, long dash' => '2019–2025',
            'two ranges' => '2019-2021 و2022-2025',
            'listed years' => 'المشاريع 2020 2021 2022',
            'years with commas' => 'في 2020, 2021, 2022',
            'a year before an amount' => 'عام 2024 1500000 ليرة',
            'dates' => 'من 15/03/2024 إلى 20/04/2024',
            'a September date' => '09/12/2024 - 10/12/2024',
            'ISO date and count' => '2024-03-15 120 مشروعاً',
            'percentages' => '45.5% ثم 30.25%',
            'long decimal' => '12345.678901',
            'counts' => '1,200 مشروع و3,450 مستفيداً و12000 فرد',
            'age bands' => 'من 18-25 ومن 26-40 ومن 41-60',
            'project number' => 'المشروع DAM-2354',
            'live number' => 'عدد المشاريع {{n:projects_2024}}',
            'ten digits not a mobile' => 'القيمة 1234567890',
        ]);
    }
}
