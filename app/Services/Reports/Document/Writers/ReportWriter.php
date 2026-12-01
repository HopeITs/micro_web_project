<?php

declare(strict_types=1);

namespace App\Services\Reports\Document\Writers;

use App\Services\Reports\Document\ReportDocument;
use RuntimeException;

/** Turns a computed report document into one file. */
abstract class ReportWriter
{
    /** The file name extension, without the dot. */
    abstract public function extension(): string;

    abstract public function contentType(): string;

    /** The file's bytes. */
    abstract public function toString(ReportDocument $document): string;

    public function save(ReportDocument $document, string $path): void
    {
        if (file_put_contents($path, $this->toString($document)) === false) {
            throw new RuntimeException('The report file could not be written.');
        }
    }
}
