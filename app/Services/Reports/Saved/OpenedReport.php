<?php

namespace App\Services\Reports\Saved;

use App\Models\Report;

/** A saved report as one account may use it: compute it with `params`, never with the stored `$report->params`. */
final readonly class OpenedReport
{
    /**
     * @param  array{cities: list<int>, year_from: ?int, year_to: ?int}  $params  the stored parameters, cities narrowed to the viewer's
     * @param  bool  $own  the viewer may change, delete and share it
     * @param  int  $citiesDropped  how many of the report's cities the viewer may not see
     * @param  bool  $outOfScope  the report names cities and the viewer sees none of them: show no figures (an empty list otherwise means every permitted city)
     */
    public function __construct(
        public Report $report,
        public array $params,
        public bool $own,
        public int $citiesDropped,
        public bool $outOfScope,
    ) {}
}
