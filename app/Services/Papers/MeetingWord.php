<?php

declare(strict_types=1);

namespace App\Services\Papers;

/** M4.18: the profession meeting minutes and survey as a Word file, from the same data as the printed page ({@see MeetingPaper::forPrint}). */
final class MeetingWord
{
    /** @param  array<string, mixed>  $d */
    public function build(array $d): string
    {
        $L = fn (string $key) => __('paper_meeting.'.$key);
        $s = $d['state'];
        $en = (bool) $d['en'];
        $w = new DocxWriter(! $en, $d['city']['code']);
        $name = fn ($o) => $en && $o->name_en ? $o->name_en : $o->name_ar;
        $minutes = $d['kind'] === 'minutes';

        $w->title($L($minutes ? 'minutes_title' : 'survey_title'));
        $w->fields([[$L('careers'), implode('، ', $d['careers'])]]);
        $dateAndPlace = [[$L('date'), $d['date']], [$L('place'), $d['place']]];
        if ($minutes) {
            $w->fields($dateAndPlace)->fields([
                [$L('invited'), $d['invited']], [$L('attendance'), $d['attendance']], [$L('absence'), $d['absence']],
            ]);
        } else {
            $w->fields([...$dateAndPlace, [$L('attendance'), $d['attendance']]]);
        }
        $w->fields([[$L('paper_registrar'), $d['paper_registrar']], [$L('program_registrar'), $d['program_registrar']]]);

        if ($minutes) {
            $w->bar($L('attendees'))->table([$L('project'), $L('name'), $L('speciality')],
                array_map(fn ($r) => [$r['project'], $r['name'], $r['speciality']], $s['attendees']), 5, [18, 50, 32]);
            foreach ($d['sections'] as $section) {
                $w->bar($section->label)->lined((string) ($s['minutes'][$section->id] ?? ''), 4);
            }

            return $w->bar($L('notes'))->lined((string) $s['notes'], 4)->toString();
        }

        $levels = [1 => __('field.meeting.level.1'), 2 => __('field.meeting.level.2'), 3 => __('field.meeting.level.3')];
        $filled = fn (array $rows) => array_values(array_filter($rows, fn ($r) => implode('', array_map('strval', $r)) !== ''));
        $part = fn ($rows) => array_map(fn ($r) => [$r['project'] ?? '', $r['name'] ?? '', $r['speciality'] ?? ''], $rows);
        foreach ($d['sections'] as $i => $section) {
            $w->bar($section->label, newPage: $i !== 0);
            foreach ($section->questions as $q) {
                $w->question($q->number.'. '.$q->label);
                $type = $q->answer_type;
                if (in_array($type, ['option_number', 'multi_option'], true)) {
                    foreach ($q->options as $o) {
                        $a = $s['opt'][$o->id] ?? [];
                        $mark = $type === 'option_number' ? (string) ($a['n'] ?? '') : (! empty($a['on']) ? '✓' : '');
                        $w->option($name($o).(($a['text'] ?? '') !== '' ? ' — '.$a['text'] : ''), $mark);
                    }
                } elseif ($type === 'text') {
                    $w->lined((string) ($s['tx'][$q->id] ?? ''), 2);
                } elseif ($type === 'competition') {
                    $w->table([$L('competition'), $L('count'), $L('reason')], collect($levels)->map(fn ($label, $k) => [$label, $s['comp'][$k]['n'] ?? '', $s['comp'][$k]['reason'] ?? ''])->values()->all(), 3, [30, 15, 55]);
                } elseif ($type === 'season_table') {
                    $w->table([$L('count'), $L('from'), $L('to'), $L('reason')], array_map(fn ($r) => [$r['n'] ?? '', $r['from'] ?? '', $r['to'] ?? '', $r['reason'] ?? ''], $filled($s['seasons'])), 2, [15, 20, 20, 45]);
                } elseif ($type === 'brand_table') {
                    $w->table([$L('brand')], array_map(fn ($b) => [$b], array_values(array_filter(preg_split('/\R/u', (string) $s['brands'])))), 2, [100]);
                } elseif ($type === 'equipment_table') {
                    $w->table([$L('spec'), $L('items')], array_map(fn ($r) => [$r['spec'] ?? '', $r['items'] ?? ''], $filled($s['equipment'])), 2, [35, 65]);
                } elseif ($type === 'challenge_table') {
                    $w->table([$L('challenge'), $L('count'), $L('solution')], array_map(fn ($r) => [$r['name'] ?? '', $r['n'] ?? '', $r['solution'] ?? ''],
                        array_values(array_filter($s['challenges'], fn ($r) => ($r['n'] ?? '') !== '' || ($r['solution'] ?? '') !== ''))), 2, [35, 15, 50]);
                } elseif ($type === 'participant_table') {
                    $w->table([$L('project'), $L('name'), $L('speciality')], $part($s['part'][$q->id] ?? []), 2, [18, 50, 32]);
                }
            }
        }

        return $w->toString();
    }
}
