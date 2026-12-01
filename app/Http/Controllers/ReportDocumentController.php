<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Reports\Builder\ReportOutput;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** X6.3 R3a: the print view and the PowerPoint, Word and Excel files of a report (ReportOutput checks the permissions per city). */
final class ReportDocumentController
{
    public function __construct(private ReportOutput $output) {}

    /** A saved report: format print, pptx, docx or xlsx. */
    public function saved(Request $request, string $locale, int $report, string $format): Response
    {
        return $this->output->saved($request->user(), $report, $format, $locale);
    }

    /** An unsaved definition, by the single-use token the page issued (ReportOutput::issueToken()). */
    public function token(Request $request, string $locale, string $token): Response
    {
        return $this->output->fromToken($request->user(), $token, $locale);
    }
}
