<?php

namespace App\Services\MarketData;

use Illuminate\Database\QueryException;

/**
 * Classifies database exceptions thrown by QuoteRepository::upsertQuote() as
 * transient (retryable) or permanent (fatal).
 *
 * Transient failures indicate the database is temporarily unavailable and the
 * in-flight quote should be retained for retry. Permanent failures indicate a
 * code, schema, or SQL defect and must surface as a fatal error.
 *
 * No credentials or connection details are ever surfaced in log messages —
 * only SQLSTATE class and a sanitized error category.
 */
final class DatabaseExceptionClassifier
{
    public const RESULT_TRANSIENT = 'transient';
    public const RESULT_PERMANENT = 'permanent';

    /** MySQL driver error codes that indicate a transient connection loss. */
    private const TRANSIENT_MYSQL_ERROR_CODES = [
        2006, // MySQL server has gone away
        2013, // Lost connection to MySQL server during query
        1205, // Lock wait timeout exceeded
        1213, // Deadlock found when trying to get lock
    ];

    /** SQLSTATE classes that always indicate a transient connection failure. */
    private const TRANSIENT_SQLSTATE_CLASSES = [
        '08S01', // Communication link failure
        '08003', // Connection does not exist
        '08004', // Server rejected the connection
    ];

    /**
     * Classify a throwable as transient or permanent.
     *
     * @return 'transient'|'permanent'
     */
    public function classify(\Throwable $e): string
    {
        if ($e instanceof QueryException) {
            return $this->classifyQueryException($e);
        }

        // Any non-query throwable (e.g. PDO connection failure wrapping) is
        // treated as permanent unless we can extract a transient SQLSTATE from
        // its chain.
        $previous = $e->getPrevious();
        while ($previous !== null) {
            if ($previous instanceof QueryException) {
                return $this->classifyQueryException($previous);
            }
            $previous = $previous->getPrevious();
        }

        return self::RESULT_PERMANENT;
    }

    /**
     * @return 'transient'|'permanent'
     */
    private function classifyQueryException(QueryException $e): string
    {
        $sqlState = $this->extractSqlState($e);

        // Transient SQLSTATE classes.
        if (\in_array($sqlState, self::TRANSIENT_SQLSTATE_CLASSES, true)) {
            return self::RESULT_TRANSIENT;
        }

        // HY000 is a generic MySQL error class; inspect the driver error code.
        if ($sqlState === 'HY000' || $sqlState === '') {
            $driverCode = $this->extractDriverCode($e);
            if ($driverCode !== null && \in_array($driverCode, self::TRANSIENT_MYSQL_ERROR_CODES, true)) {
                return self::RESULT_TRANSIENT;
            }
        }

        return self::RESULT_PERMANENT;
    }

    /**
     * Extract the SQLSTATE from a QueryException (errorInfo[0]), or null if it
     * cannot be determined.
     */
    private function extractSqlState(QueryException $e): ?string
    {
        $errorInfo = $e->errorInfo ?? null;

        if (!\is_array($errorInfo) || \count($errorInfo) < 1) {
            return null;
        }

        return (string) ($errorInfo[0] ?? '');
    }

    /**
     * Extract the MySQL driver error code from a QueryException, or null if
     * it cannot be determined.
     */
    private function extractDriverCode(QueryException $e): ?int
    {
        $errorInfo = $e->errorInfo ?? null;

        if (!\is_array($errorInfo) || \count($errorInfo) < 2) {
            return null;
        }

        $code = $errorInfo[1] ?? null;

        if ($code === null) {
            return null;
        }

        return (int) $code;
    }
}
