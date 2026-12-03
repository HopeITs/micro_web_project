<?php

namespace App\Livewire;

/**
 * X6.4 (owner, 3 Dec 2026): the quick summary, first tab of Reports (`reports.summary`). It is the data page's own component
 * (ExplorePage: the same datasets, cities, filters, saved views, pivot engine, audit and export token) drawn as a summary: rows and
 * columns, the 15 statistics axes, the ready questions, pivot or chart, and the summary's download. Its filters arrive from the data
 * page ("Turn this result into a report") and go back to it ("Edit filters"); a pivot cell lists its rows on the data page.
 */
class ReportSummary extends ExplorePage
{
    protected function isSummary(): bool
    {
        return true;
    }
}
