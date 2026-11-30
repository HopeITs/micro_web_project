<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\TestCase;

/** X5.2: a failed database call leaves no name or number in the server's log. */
class DatabaseErrorReportTest extends TestCase
{
    private const NUMBER = '99887766554';

    /** @return list<string> every record written while reporting $error, with its context */
    private function reported(\Throwable $error): array
    {
        $records = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$records) {
            $context = array_map(fn ($value) => $value instanceof \Throwable ? (string) $value : $value, $log->context);
            $records[] = $log->message.' '.json_encode($context, JSON_UNESCAPED_UNICODE);
        });
        report($error);

        return $records;
    }

    private function failedQuery(): QueryException
    {
        try {
            DB::select('select * from no_such_table where national_number = ?', [self::NUMBER]);
        } catch (QueryException $e) {
            $this->assertStringContainsString(self::NUMBER, $e->getMessage(), 'the framework message carries the value');

            return $e;
        }
        $this->fail('the query was expected to fail');
    }

    public function test_the_log_keeps_the_statement_but_not_its_values(): void
    {
        $error = $this->failedQuery();
        foreach ([$error, new RuntimeException('while drawing the page: '.$error->getMessage(), 0, $error)] as $reported) {
            $records = $this->reported($reported);
            $this->assertCount(1, $records);
            $this->assertStringContainsString('Database error', $records[0]);
            $this->assertStringContainsString('no_such_table where national_number = ?', $records[0]);
            $this->assertStringNotContainsString(self::NUMBER, $records[0]);
            Event::forget(MessageLogged::class);
        }
    }

    public function test_other_errors_are_reported_as_before(): void
    {
        $records = $this->reported(new RuntimeException('something else broke'));

        $this->assertCount(1, $records);
        $this->assertStringContainsString('something else broke', $records[0]);
    }
}
