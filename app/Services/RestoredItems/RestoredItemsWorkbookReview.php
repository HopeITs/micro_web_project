<?php

declare(strict_types=1);

namespace App\Services\RestoredItems;

use DateTimeInterface;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;

/** Read-only workbook inventory. It deliberately produces a review report, never an approved import manifest. */
final class RestoredItemsWorkbookReview
{
    public function review(string $path): array
    {
        if (! is_file($path) || ! is_readable($path) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new RuntimeException('Choose a readable XLSX file.');
        }
        $reader = new Reader(new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));
        $reader->open($path);
        $sheets = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = [];
                foreach ($sheet->getRowIterator() as $number => $row) {
                    $rows[(int) $number] = array_map(fn ($value) => $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value, $row->toArray());
                }
                $sheets[$sheet->getName()] = $rows;
            }
        } finally {
            $reader->close();
        }

        return ['report_version' => 1, 'source_sha256' => hash_file('sha256', $path), 'review_only' => true] + $this->candidates($sheets);
    }

    /** Preserve each original value. Match exact identity occurrences across sheets, never collapse duplicates within one sheet. */
    public function candidates(array $sheets): array
    {
        $candidates = [];
        $summary = [];
        foreach ($sheets as $name => $rows) {
            $headers = $rows[1] ?? [];
            $hasMaterials = $this->text($headers[1] ?? null) === 'رقم المشروع' && $this->text($headers[4] ?? null) === 'المادة';
            $counts = ['material_candidates' => 0, 'incomplete_rows' => 0, 'blank_rows' => 0, 'reference_rows' => 0];
            $occurrences = [];
            foreach ($rows as $number => $values) {
                if ($number === 1) {
                    continue;
                }
                if (count(array_filter($values, fn ($v) => $v !== null && $v !== '')) === 0) {
                    $counts['blank_rows']++;

                    continue;
                }
                if (! $hasMaterials) {
                    $counts['reference_rows']++;

                    continue;
                }
                $identity = array_map(fn ($v) => $this->text($v), array_pad(array_slice($values, 0, 7), 7, null));
                $identityHash = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                $occurrence = ($occurrences[$identityHash] ?? 0) + 1;
                $occurrences[$identityHash] = $occurrence;
                $key = hash('sha256', $identityHash.':'.$occurrence);
                $cells = [];
                $issues = ['quantity_requires_review', 'currency_requires_review', 'unit_price_basis_requires_review'];
                if ($identity[0] === '' || $identity[1] === '' || $identity[4] === '' || $identity[4] === '.') {
                    $issues[] = 'incomplete_material_identity';
                    $counts['incomplete_rows']++;
                }
                foreach ($values as $column => $value) {
                    if ($value === null || $value === '') {
                        continue;
                    }
                    $header = $this->text($headers[$column] ?? null);
                    $cells[(string) ($column + 1)] = ['header' => $header, 'value' => $value];
                    if ($header === '') {
                        $issues[] = 'value_without_header:'.($column + 1);
                    }
                    if (str_contains($header, 'تاريخ') && is_numeric($value)) {
                        $issues[] = 'numeric_value_under_date_header:'.($column + 1);
                    }
                }
                $sha = hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                $source = ['sheet' => $name, 'row' => $number, 'sha256' => $sha, 'cells' => $cells];
                if (! isset($candidates[$key])) {
                    $candidates[$key] = ['candidate_key' => $key, 'identity' => $identity, 'sources' => [], 'issues' => [], 'status' => 'needs_review'];
                }
                $candidates[$key]['sources'][] = $source;
                $candidates[$key]['issues'] = array_values(array_unique([...$candidates[$key]['issues'], ...$issues]));
                $counts['material_candidates']++;
            }
            $summary[$name] = $counts;
        }
        foreach ($candidates as &$candidate) {
            $byHeader = [];
            foreach ($candidate['sources'] as $source) {
                foreach ($source['cells'] as $cell) {
                    if ($cell['header'] !== '') {
                        $byHeader[$cell['header']][] = $cell['value'];
                    }
                }
            }
            foreach ($byHeader as $header => $values) {
                if (count(array_unique(array_map(fn ($v) => json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $values))) > 1) {
                    $candidate['issues'][] = 'conflicting_values:'.$header;
                }
            }
        }
        unset($candidate);

        return ['sheets' => $summary, 'candidate_count' => count($candidates), 'candidates' => array_values($candidates)];
    }

    private function text(mixed $value): string
    {
        return preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '';
    }
}
