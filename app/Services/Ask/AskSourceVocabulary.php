<?php

namespace App\Services\Ask;

use App\Support\Datasets\Dataset;
use App\Support\Datasets\DatasetRegistry;

/**
 * The words of the further sources (every DatasetRegistry key outside the four main ones): their own lookup and enum values,
 * yes/no fields by name, date and number fields by name, and the nouns of the source. Arabic and English, read from the
 * field registry, so nothing is listed that the source cannot filter. Contact and sensitive fields are never read.
 * The four main datasets are not extended: their reading of a question stays as it was.
 */
final class AskSourceVocabulary
{
    /** The date a plain "من 2024" means, per source; the other sources use the request date when they have one. */
    public const DATE_FIELDS = [
        'search_loans' => 'loan_date', 'search_meetings' => 'meeting_date', 'search_special_cases' => 'case_date',
        'search_me_visits' => 'visit_date', 'search_visit_dates' => 'opening_visit', 'search_attachments' => 'uploaded_at',
        'search_checklists' => 'home_visit_date', 'search_kobo' => 'date', 'search_strength' => 'updated', 'search_family' => 'birth_date',
    ];

    /** The number a bare amount ("أكثر من 1000", "بالدولار") means, per source. */
    public const AMOUNT_FIELDS = [
        'search_loans' => 'amount', 'search_applications' => 'fund_amount', 'search_materials' => 'unit_price',
        'search_current_works' => 'salary', 'search_home_power' => 'monthly_cost', 'search_project_power' => 'monthly_cost',
    ];

    /** Looked at last when one word is a value of several fields. */
    public const BROAD = ['career', 'category', 'subcategory', 'subtype', 'work'];

    /** Read by AskLexicon / AskScan already. */
    private const SKIP = ['currency', 'form', 'due_year', 'due_month'];

    private const NUMBER_WORDS = [
        'amount' => ['مبلغ', 'القرض', 'amount'], 'remaining' => ['متبقي', 'باقي', 'remaining'], 'paid' => ['مدفوع', 'مسدد', 'paid'],
        'installment' => ['قسط', 'installment'], 'months_late' => ['تأخير', 'مدة التأخير', 'late'], 'salary' => ['راتب', 'ربح', 'salary'],
        'profit' => ['ربح', 'profit'], 'monthly_cost' => ['كلفة', 'تكلفة', 'cost'], 'quantity' => ['كمية', 'quantity'],
        'invited' => ['مدعوين'], 'attended' => ['حاضرين', 'الحضور'], 'absent' => ['غائبين', 'الغياب'], 'result' => ['نتيجة'],
        'fund_amount' => ['القرض', 'مبلغ'], 'unit_price' => ['سعر'],
    ];

    private const DATE_WORDS = [
        'due_date' => ['استحقاق', 'مستحقة', 'due'], 'last_paid' => ['آخر دفعة', 'last payment'], 'opening_visit' => ['افتتاح', 'opening'],
        'closing_visit' => ['اغلاق', 'closing'], 'loan_date' => ['قرض بتاريخ'], 'uploaded_at' => ['رفع', 'uploaded'],
    ];

    private const NOUNS = [
        'قرض', 'قروض', 'loans', 'زيارة', 'زيارات', 'متابعة', 'visit', 'visits', 'اجتماع', 'اجتماعات', 'meeting', 'meetings',
        'حالة خاصة', 'خاصة', 'حالات', 'special', 'case', 'cases', 'مرفق', 'مرفقات', 'attachment', 'attachments', 'مادة', 'مواد',
        'material', 'materials', 'دورة', 'دورات', 'course', 'courses', 'مرض', 'أمراض', 'مرضى', 'خسارة', 'خسائر', 'loss', 'losses',
        'مساعدة', 'مساعدات', 'aid', 'ممتلكات', 'asset', 'assets', 'أهداف', 'goals', 'أعمال', 'طلبات', 'قائمة التدقيق', 'قوائم',
        'تدقيق', 'checklists', 'checklist', 'نماذج', 'كوبو', 'kobo', 'forms', 'أفراد', 'عائلة', 'العائلات', 'members', 'family',
    ];

    /** Kinds that give a single word a meaning of its own. */
    private const MEANINGS = ['stop', 'sep', 'neg', 'with', 'gt', 'lt', 'ge', 'le', 'between', 'from', 'to', 'after', 'before', 'tunit', 'unit', 'mult',
        'dual', 'last', 'next', 'rel', 'month', 'group', 'measure', 'pnum', 'pay', 'funded', 'entity', 'entity_en', 'fieldword', 'currencyword'];

    public static function extends(Dataset $dataset): bool
    {
        return ! isset(DatasetRegistry::DATASETS[$dataset->key()]);
    }

    public static function extend(Dataset $dataset, AskLexicon $lex): void
    {
        $locale = app()->getLocale();
        $labels = [];
        try {
            foreach (['ar', 'en'] as $loc) {
                app()->setLocale($loc);
                $labels[] = $dataset->label();
                // a fresh instance: a field keeps the option names of the first language it was asked in
                foreach (DatasetRegistry::find($dataset->key())->filterable() as $key => $field) {
                    if ($field->contact || $field->sensitive || in_array($key, self::SKIP, true)) {
                        continue;
                    }
                    $name = trim((string) preg_replace('/\s*\(.*?\)\s*/u', ' ', $field->label()));
                    if ($field->type === 'lookup' || $field->type === 'enum') {
                        $lex->add($name, 'fieldword', $key); // "حسب المهنة", "نوع الخسارة ..."
                        foreach ($field->options() as $value => $label) {
                            foreach (self::variants((string) $label) as $phrase) {
                                self::value($lex, $phrase, $key, (string) $value);
                            }
                        }
                    } elseif ($field->type === 'bool') {
                        self::value($lex, $name, $key, '1');
                    } elseif ($field->type === 'date') {
                        $lex->add($name, 'datefield', $key);
                    } elseif (($field->type === 'number' || $field->type === 'money') && $key !== 'number') {
                        $lex->add($name, 'numfield', $key);
                    }
                }
            }
        } finally {
            app()->setLocale($locale);
        }

        foreach (self::NUMBER_WORDS as $key => $words) {
            if ($dataset->field($key) !== null) {
                $lex->addAll($words, 'numfield', $key);
            }
        }
        foreach (self::DATE_WORDS as $key => $words) {
            if ($dataset->field($key) !== null) {
                $lex->addAll($words, 'datefield', $key);
            }
        }
        if ($dataset->field('visit_number') !== null) {
            foreach ([1 => ['الأولى', 'first'], 2 => ['الثانية', 'second'], 3 => ['الثالثة', 'third'], 4 => ['الرابعة', 'fourth'], 5 => ['الخامسة', 'fifth']] as $n => [$ar, $en]) {
                $lex->addAll(['الزيارة '.$ar, $en.' visit', 'الزيارة رقم '.$n, 'زيارة رقم '.$n, 'visit '.$n], 'entity', ['visit_number', (string) $n]);
            }
        }

        $lex->add('ولا', 'neg'); // too short for the "و" prefix rule

        // The source's own nouns carry no condition; a word that already means something keeps its meaning.
        $words = self::NOUNS;
        foreach ($labels as $label) {
            array_push($words, ...AskText::tokenize($label));
        }
        foreach ($words as $word) {
            $tokens = AskText::tokenize($word);
            if ($tokens !== [] && (count($tokens) > 1 || $lex->matchAt([['alts' => [AskText::stem($tokens[0])]]], 0, self::MEANINGS) === null)) {
                $lex->add($word, 'stop');
            }
        }
    }

    /** One value of a field; a one-letter word, a number or a word of the question language is not taken as a value. */
    private static function value(AskLexicon $lex, string $phrase, string $key, string $value): void
    {
        $tokens = AskText::tokenize($phrase);
        if ($tokens === [] || preg_match('/^[\d\s<>=\-.]+$/u', $phrase) === 1) {
            return;
        }
        if (count($tokens) === 1) {
            if (mb_strlen($tokens[0]) < 2 || in_array(AskText::norm($tokens[0]), ['نعم', 'yes'], true)) {
                return;
            }
            $probe = [['alts' => [AskText::stem($tokens[0])]]];
            if ($lex->matchAt($probe, 0, ['stop', 'sep', 'neg', 'with', 'gt', 'lt', 'ge', 'le', 'between', 'from', 'to', 'after', 'before', 'tunit', 'unit', 'mult', 'dual', 'last', 'next', 'rel', 'month', 'group', 'measure', 'pnum', 'pay']) !== null) {
                return;
            }
        }
        $lex->add($phrase, 'entity', [$key, $value]);
    }

    /**
     * "مقيم/ة" as مقيم and مقيمة; "عقار (البيت)" also as البيت; "مطلق أو منفصل" also by each part.
     *
     * @return list<string>
     */
    private static function variants(string $label): array
    {
        $label = trim($label);
        if (preg_match('/^(.+?)\/ة(.*)$/u', $label, $m) === 1) {
            return [$m[1].$m[2], $m[1].'ة'.$m[2], $label];
        }
        $out = [$label];
        if (preg_match('/^(.+?)\s*\((.+)\)$/u', $label, $m) === 1) {
            $out[] = $m[2];
        }
        if (preg_match('/\s(أو|or)\s/u', $label) === 1) {
            foreach (preg_split('/\s(?:أو|or)\s/u', $label) ?: [] as $part) {
                if (mb_strlen(trim($part)) >= 3) {
                    $out[] = trim($part);
                }
            }
        }

        return $out;
    }
}
