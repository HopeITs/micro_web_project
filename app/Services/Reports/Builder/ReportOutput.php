<?php

declare(strict_types=1);

namespace App\Services\Reports\Builder;

use App\Models\WebAccount;
use App\Services\AccountAuditTrail;
use App\Services\Reports\Document\ReportDocument;
use App\Services\Reports\Document\Writers\ExcelWriter;
use App\Services\Reports\Document\Writers\PowerPointWriter;
use App\Services\Reports\Document\Writers\ReportWriter;
use App\Services\Reports\Document\Writers\WordWriter;
use App\Services\Reports\Saved\ReportDefinition;
use App\Services\Reports\Saved\ReportStore;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * X6.3 R3a: what the Reports page shows and hands out (docs/planning/x6-simple-ui/reports-api.md).
 *
 * - preview(): the computed document for the screen (the viewer's cities and view permissions; no export permission needed).
 * - print and files ("print" = the landscape A4 print view, "pptx", "docx", "xlsx"), of a saved report (saved()) or of an unsaved
 *   definition through a single-use token (issueToken() then fromToken(), five minutes, the definition never travels in an address).
 *   They cover only the cities where the account holds reports.export (and a source's own export capabilities, finance.export for
 *   money and instalments); the cover says which cities are covered; with none left the answer is 403. Each one is audited by
 *   ReportStore::recordDownload() ("pdf" for the print view) before the first byte.
 */
final class ReportOutput
{
    public const TOKEN_PREFIX = 'report-document:';

    public const FORMATS = ['print', 'pptx', 'docx', 'xlsx'];

    public const TOKEN_MINUTES = 5;

    public function __construct(
        private ReportComputer $computer,
        private ReportStore $store,
        private ReportDefinition $definition,
        private HtmlReport $html,
        private AccountAuditTrail $audit,
    ) {}

    /**
     * The document as the account sees it on screen.
     *
     * @param  array{cities?: list<int>, year_from?: ?int, year_to?: ?int}  $params
     *
     * @throws ValidationException when the pages are not a valid definition
     */
    public function preview(WebAccount $account, array $params, array $pages, string $locale, ?string $title = null): ReportDocument
    {
        $this->allowed($account);

        return $this->computer->compute($account, $this->computer->scope($account, $params), $pages, $locale, $title);
    }

    /** The document preview() has just computed for one item, for the screen: its numbers open their lists (ReportNumberLinks). */
    public function screenHtml(WebAccount $account, ReportDocument $document): string
    {
        return $this->html->fragment($document, app(ReportNumberLinks::class)->for($account, $this->computer->traces));
    }

    /** The preview as HTML to place inside a page (styles included, no page shell). */
    public function previewHtml(WebAccount $account, array $params, array $pages, string $locale, ?string $title = null): string
    {
        return $this->html->fragment($this->preview($account, $params, $pages, $locale, $title));
    }

    /**
     * Leaves an unsaved definition server-side for one print or download; the link is route('reports.document', [$locale, $token]).
     *
     * @throws ValidationException on `format` or `pages`
     */
    public function issueToken(WebAccount $account, string $format, array $params, array $pages, ?string $name = null): string
    {
        $this->allowed($account);
        if (! in_array($format, self::FORMATS, true)) {
            throw ValidationException::withMessages(['format' => __('report_saved.errors.format')]);
        }
        $this->definition->validate($pages);
        $token = Str::random(40);
        Cache::put(self::TOKEN_PREFIX.$token, [
            'account' => $account->id, 'format' => $format, 'name' => $name === null ? null : mb_substr($name, 0, ReportStore::MAX_NAME),
            'params' => array_intersect_key($params, array_flip(['cities', 'year_from', 'year_to'])), 'pages' => $pages,
        ], now()->addMinutes(self::TOKEN_MINUTES));

        return $token;
    }

    /** The print view or file of an unsaved definition, once. */
    public function fromToken(WebAccount $account, string $token, string $locale): Response
    {
        $payload = preg_match('/\A[A-Za-z0-9]{40}\z/', $token) === 1 ? Cache::pull(self::TOKEN_PREFIX.$token) : null;
        abort_if(! is_array($payload) || ($payload['account'] ?? null) !== $account->id || ! in_array($payload['format'] ?? null, self::FORMATS, true), 404);

        return $this->respond($account, null, $payload['name'] ?? null, (array) $payload['params'], (array) $payload['pages'], $payload['format'], $locale);
    }

    /** The print view or file of a saved report the account may read (ReportStore rules: own or shared, else 404). */
    public function saved(WebAccount $account, int $id, string $format, string $locale): Response
    {
        abort_unless(in_array($format, self::FORMATS, true), 404);
        $opened = $this->store->open($account, $id);
        if ($opened->outOfScope) {
            $this->refuse($account);
        }

        return $this->respond($account, $id, $opened->report->name, $opened->params, (array) $opened->report->pages, $format, $locale);
    }

    private function respond(WebAccount $account, ?int $id, ?string $name, array $params, array $pages, string $format, string $locale): Response
    {
        $scope = $this->computer->scope($account, $params, export: true);
        if ($scope['cities'] === []) {
            $this->refuse($account);
        }
        $document = $this->computer->compute($account, $scope, $pages, $locale, $name);
        $this->store->recordDownload($account, $id, $format === 'print' ? 'pdf' : $format);

        if ($format === 'print') {
            return response($this->html->page($document), 200, [
                'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store, private',
            ]);
        }
        $writer = $this->writer($format);
        $base = Str::slug((string) $name) ?: 'report';
        $file = $base.'-'.now()->format('Ymd-His').'.'.$writer->extension();
        $readable = trim((string) preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', ' ', (string) $name));

        return response($writer->toString($document), 200, [
            'Content-Type' => $writer->contentType(),
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', ($readable === '' ? $base : $readable).'.'.$writer->extension(), $file),
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function writer(string $format): ReportWriter
    {
        return match ($format) {
            'pptx' => app(PowerPointWriter::class),
            'docx' => app(WordWriter::class),
            'xlsx' => app(ExcelWriter::class),
        };
    }

    private function allowed(WebAccount $account): void
    {
        if (! $this->store->allowed($account)) {
            $this->refuse($account);
        }
    }

    private function refuse(WebAccount $account): never
    {
        $this->audit->record($account->id, 'access.denied', 'denied');
        abort(403);
    }
}
