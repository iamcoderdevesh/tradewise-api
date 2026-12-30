<?php

namespace Tests\Unit;

use App\Services\MarketData\DatabaseExceptionClassifier;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\TestCase;

class DatabaseExceptionClassifierTest extends TestCase
{
    private DatabaseExceptionClassifier $classifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classifier = new DatabaseExceptionClassifier();
    }

    public function test_transient_sqlstate_communication_link_failure(): void
    {
        $pdo = $this->pdoException('08S01', 0);

        $this->assertSame(
            DatabaseExceptionClassifier::RESULT_TRANSIENT,
            $this->classifier->classify(new QueryException('mysql', 'SELECT 1', [], $pdo))
        );
    }

    public function test_transient_sqlstate_connection_does_not_exist(): void
    {
        $pdo = $this->pdoException('08003', 0);

        $this->assertSame(
            DatabaseExceptionClassifier::RESULT_TRANSIENT,
            $this->classifier->classify(new QueryException('mysql', 'SELECT 1', [], $pdo))
        );
    }

    public function test_transient_sqlstate_connection_rejected(): void
    {
        $pdo = $this->pdoException('08004', 0);

        $this->assertSame(
            DatabaseExceptionClassifier::RESULT_TRANSIENT,
            $this->classifier->classify(new QueryException('mysql', 'SELECT 1', [], $pdo))
        );
    }

    public function test_transient_mysql_error_server_gone_away(): void
    {
        $pdo = $this->pdoException('HY000', 2006);
        $this->assertSame(
            DatabaseExceptionClassifier::RESULT_TRANSIENT,
            $this->classifier->classify(new QueryException('mysql', 'SELECT 1', [], $pdo))
        );
    }

    public function test_transient_mysql_error_lost_connection_during_query(): void
    {
        $pdo = $this->pdoException('HY000', 2013);
        $this->assertSame(
            DatabaseExceptionClassifier::RESULT_TRANSIENT,
            $this->classifier->classify(new QueryException('mysql', 'SELECT 1', [], $pdo))
        );
    }

    public function test_transient_mysql_error_lock_wait_timeout(): void
    {
        $pdo = $this->pdoException('HY000', 1205);
        $this->assertSame(
            DatabaseExceptionClassifier::RESULT_TRANSIENT,
            $this->classifier->classify(new QueryException('mysql', 'SELECT 1', [], $pdo))
        );
    }

    public function test_transient_mysql_error_deadlock(): void
    {
        $pdo = $this->pdoException('HY000', 1213);
        $this->assertSame(
            DatabaseExceptionClassifier::RESULT_TRANSIENT,
            $this->classifier->classify(new QueryException('mysql', 'SELECT 1', [], $pdo))
        );
    }

    public function test_permanent_sql_syntax_error(): void
    {
        $pdo = $this->pdoException('42S02', 1054); // unknown column

        $this->assertSame(
            DatabaseExceptionClassifier::RESULT_PERMANENT,
            $this->classifier->classify(new QueryException('mysql', 'SELECT bad_col FROM t', [], $pdo))
        );
    }

    public function test_permanent_constraint_violation(): void
    {
        $pdo = $this->pdoException('23000', 1062); // duplicate entry

        $this->assertSame(
            DatabaseExceptionClassifier::RESULT_PERMANENT,
            $this->classifier->classify(new QueryException('mysql', 'INSERT INTO t ...', [], $pdo))
        );
    }

    public function test_permanent_unknown_hy000(): void
    {
        $pdo = $this->pdoException('HY000', 99999); // unknown generic error

        $this->assertSame(
            DatabaseExceptionClassifier::RESULT_PERMANENT,
            $this->classifier->classify(new QueryException('mysql', 'SELECT 1', [], $pdo))
        );
    }

    public function test_permanent_non_query_exception(): void
    {
        $this->assertSame(
            DatabaseExceptionClassifier::RESULT_PERMANENT,
            $this->classifier->classify(new \RuntimeException('Something went wrong'))
        );
    }

    public function test_permanent_via_previous_query_exception_chain(): void
    {
        $inner = new \RuntimeException('Wrapped query failure');
        $queryException = new QueryException('mysql', 'SELECT 1', [], $inner);

        // Wrap the QueryException in another exception; classifier should
        // unwrap to the QueryException and classify it as permanent.
        $wrapper = new \RuntimeException('Outer wrapper', 0, $queryException);

        $this->assertSame(
            DatabaseExceptionClassifier::RESULT_PERMANENT,
            $this->classifier->classify($wrapper)
        );
    }

    public function test_transient_via_previous_query_exception_chain(): void
    {
        $pdo = $this->pdoException('08S01', 0);
        $queryException = new QueryException('mysql', 'SELECT 1', [], $pdo);

        $wrapper = new \RuntimeException('Outer wrapper', 0, $queryException);

        $this->assertSame(
            DatabaseExceptionClassifier::RESULT_TRANSIENT,
            $this->classifier->classify($wrapper)
        );
    }

    private function pdoException(string $sqlState, int $driverCode): PDOException
    {
        $pdoException = new PDOException('Simulated MySQL error', $driverCode);
        $pdoException->errorInfo = [$sqlState, $driverCode, 'Simulated MySQL error message'];

        return $pdoException;
    }
}
