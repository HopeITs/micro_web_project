<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * What the log keeps of a failed database call (X5.2). The framework's message holds the statement with its values, and the server's
 * own message can repeat one ("Duplicate entry '…'"), so a name or a national number would end up in a file on the host. The log gets
 * the error codes, the statement with its placeholders, where in the application it was run, and nothing else.
 */
final class DatabaseErrorReport
{
    /** Logs the failure without its values; false when the exception is not a database one (it is then reported as usual). */
    public static function log(Throwable $error): bool
    {
        for ($cause = $error; $cause !== null && ! $cause instanceof PDOException; $cause = $cause->getPrevious());
        if ($cause === null) {
            return false;
        }
        Log::error('Database error', array_filter([
            'exception' => $cause::class,
            'sqlstate' => (string) ($cause->errorInfo[0] ?? $cause->getCode()),
            'driver_code' => $cause->errorInfo[1] ?? null,
            'sql' => $cause instanceof QueryException ? $cause->getSql() : null,
            'at' => self::origin($cause),
        ], fn ($value) => $value !== null && $value !== ''));

        return true;
    }

    /** The first line of the application's own code in the trace (never the arguments). */
    private static function origin(Throwable $error): ?string
    {
        $root = base_path().DIRECTORY_SEPARATOR;
        foreach ($error->getTrace() as $frame) {
            $file = $frame['file'] ?? '';
            if (str_starts_with($file, $root) && ! str_starts_with($file, $root.'vendor'.DIRECTORY_SEPARATOR)) {
                return substr($file, strlen($root)).':'.($frame['line'] ?? 0);
            }
        }

        return null;
    }
}
