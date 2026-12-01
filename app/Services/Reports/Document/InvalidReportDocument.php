<?php

declare(strict_types=1);

namespace App\Services\Reports\Document;

use InvalidArgumentException;

/** The array given for a report document breaks the contract or its size limits. The message names the offending path. */
final class InvalidReportDocument extends InvalidArgumentException {}
