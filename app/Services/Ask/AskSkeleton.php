<?php

namespace App\Services\Ask;

use Illuminate\Support\Str;

/**
 * The phonetic "skeleton" of a name (X1), so a name stored in Latin letters is found when it is typed in Arabic letters and
 * the reverse («كاريتاس» and "Caritas" both give "krts"). Only consonants are kept: vowels, long vowels (ا و ي), hamza, ع and
 * a final ة/ه are dropped; letters a speaker writes for the same sound are merged (ك ق c k q → k, س ص ز s z → s, ت ط ث th → t,
 * د ض ذ ظ dh → d, ف v ph → f, ب p → b, ج غ g j → j, ح ه h → h, خ kh → k, ش sh ch sch → S; x → ks; ch before r/l → k; c before e/i/y → s);
 * a doubled consonant counts once. Used only across scripts, and only when nothing else matched the word.
 */
final class AskSkeleton
{
    /** Shortest skeleton that may match: fewer consonants would find too many names. */
    public const MIN = 3;

    /** A one-word stored name ("Alma") may match on 2 consonants, but only when no other entry of any list has them. */
    public const MIN_SHORT = 2;

    private const ARABIC = [
        'ب' => 'b', 'پ' => 'b', 'ت' => 't', 'ط' => 't', 'ث' => 't', 'ج' => 'j', 'غ' => 'j', 'گ' => 'j', 'ح' => 'h', 'ه' => 'h',
        'خ' => 'k', 'د' => 'd', 'ض' => 'd', 'ذ' => 'd', 'ظ' => 'd', 'ر' => 'r', 'ز' => 's', 'س' => 's', 'ص' => 's', 'ش' => 'S',
        'ف' => 'f', 'ڤ' => 'f', 'ق' => 'k', 'ك' => 'k', 'ک' => 'k', 'ل' => 'l', 'م' => 'm', 'ن' => 'n',
    ];

    public static function isArabic(string $text): bool
    {
        return preg_match('/\p{Arabic}/u', $text) === 1;
    }

    /**
     * Every skeleton a word may have: a Latin "ch" is read both as ش (Chemonics) and as k (Christian).
     *
     * @return list<string>
     */
    public static function folds(string $word): array
    {
        $out = [self::fold($word)];
        if (! self::isArabic($word) && str_contains(strtolower($word), 'ch')) {
            $out[] = self::fold($word, true);
        }

        return array_values(array_unique(array_filter($out, fn ($s) => $s !== '')));
    }

    /** The skeleton of one word ('' when it has no letters of either script); $chAsK reads every Latin "ch" as k. */
    public static function fold(string $word, bool $chAsK = false): string
    {
        $word = AskText::norm($word);
        if (self::isArabic($word)) {
            if (mb_strlen($word) > 2) {
                $word = preg_replace('/ه$/u', '', $word) ?? $word; // the feminine ending is a vowel
            }
            $out = '';
            foreach (mb_str_split($word) as $ch) {
                $out .= self::ARABIC[$ch] ?? '';
            }

            return self::squeeze($out);
        }
        $word = preg_replace('/[^a-z]/', '', strtolower(Str::ascii($word))) ?? '';
        $word = preg_replace($chAsK ? '/(?<!s)ch/' : '/ch(?=[rl])/', 'k', $word) ?? $word; // "chr", "chl" sound as k
        // the ش sound is written "S" (upper case) so the letter x, which becomes "ks", stays apart from it
        $word = strtr($word, ['sch' => 'S', 'ph' => 'f', 'th' => 't', 'sh' => 'S', 'ch' => 'S', 'kh' => 'k', 'gh' => 'j', 'dh' => 'd', 'ck' => 'k', 'qu' => 'k']);
        $word = preg_replace('/c(?=[eiy])/', 's', $word) ?? $word;
        $word = strtr($word, ['c' => 'k', 'q' => 'k', 'x' => 'ks', 'v' => 'f', 'p' => 'b', 'z' => 's', 'g' => 'j']);
        $word = preg_replace('/[aeiouyw]/', '', $word) ?? $word;

        return self::squeeze($word);
    }

    /**
     * The skeletons a typed word may stand for: the word itself and, in Arabic, without a one-letter prefix (و ب ل ف ك),
     * "لل" or the article "ال".
     *
     * @return list<string>
     */
    public static function alternatives(string $word, int $min = self::MIN): array
    {
        $plain = AskText::norm($word);
        $forms = [$plain];
        if (self::isArabic($plain) && mb_strlen($plain) > 4) {
            if (str_starts_with($plain, 'ال') || str_starts_with($plain, 'لل')) {
                $forms[] = mb_substr($plain, 2);
            }
            if (in_array(mb_substr($plain, 0, 1), ['و', 'ب', 'ل', 'ف', 'ك'], true)) {
                $forms[] = mb_substr($plain, 1);
                if (mb_substr($plain, 1, 2) === 'ال') {
                    $forms[] = mb_substr($plain, 3);
                }
            }
        }
        $out = [];
        foreach ($forms as $form) {
            foreach (self::folds($form) as $s) {
                if (strlen($s) >= $min) {
                    $out[] = $s;
                }
            }
        }

        return array_values(array_unique($out));
    }

    private static function squeeze(string $s): string
    {
        return preg_replace('/(.)\1+/', '$1', $s) ?? $s;
    }
}
