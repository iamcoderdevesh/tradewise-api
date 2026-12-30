<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Read-only safety gate: verifies the effective database name is tradewise_test
 * before any MySQL-specific tests run. Performs only a SELECT (no writes).
 *
 * This test must run first in the MySQL test suite. If tradewise_test is
 * unreachable or the connected database name is not tradewise_test, stop and
 * report — never run tests against tradewise.
 */
class DatabaseNameCheckTest extends TestCase
{
    /**
     * @group mysql
     */
    public function test_effective_database_is_tradewise_test(): void
    {
        $this->assertSame('tradewise_test', DB::connection()->getDatabaseName());
    }
}
