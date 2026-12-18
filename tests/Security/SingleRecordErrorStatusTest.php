<?php

namespace DreamFactory\Core\Database\Tests\Security;

use DreamFactory\Core\Database\Resources\BaseDbTableResource;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\InternalServerErrorException;
use DreamFactory\Core\Exceptions\NotFoundException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Requests for a single record (createRecord(), retrieveRecordById(), ...) answer
 * a request error, such as an unknown id field (400) or a missing table (404),
 * with its own status. Other errors are reported as 500 with the table name.
 */
class SingleRecordErrorStatusTest extends TestCase
{
    /** Every single-record method, with the call it makes for the record. */
    private const CALLS = [
        'createRecord'       => ['t', ['a' => 1]],
        'updateRecord'       => ['t', ['a' => 1]],
        'updateRecordById'   => ['t', ['a' => 1], 1],
        'patchRecord'        => ['t', ['a' => 1]],
        'patchRecordById'    => ['t', ['a' => 1], 1],
        'deleteRecord'       => ['t', ['a' => 1]],
        'deleteRecordById'   => ['t', 1],
        'retrieveRecord'     => ['t', ['a' => 1]],
        'retrieveRecordById' => ['t', 1],
    ];

    private function resource(\Exception $error): BaseDbTableResource
    {
        $class = new class extends BaseDbTableResource {
            public static $error;

            public function createRecords($table, $records, $extras = [])
            {
                throw static::$error;
            }

            public function updateRecords($table, $records, $extras = [])
            {
                throw static::$error;
            }

            public function updateRecordsByIds($table, $record, $ids, $extras = [])
            {
                throw static::$error;
            }

            public function patchRecords($table, $records, $extras = [])
            {
                throw static::$error;
            }

            public function patchRecordsByIds($table, $record, $ids, $extras = [])
            {
                throw static::$error;
            }

            public function deleteRecords($table, $records, $extras = [])
            {
                throw static::$error;
            }

            public function deleteRecordsByIds($table, $ids, $extras = [])
            {
                throw static::$error;
            }

            public function retrieveRecords($table, $records, $extras = [])
            {
                throw static::$error;
            }

            public function retrieveRecordsByIds($table, $ids, $extras = [])
            {
                throw static::$error;
            }

            public function retrieveRecordsByFilter($table, $filter = null, $params = [], $extras = [])
            {
                return [];
            }

            protected function commitTransaction($extras = null)
            {
                return null;
            }

            protected function rollbackTransaction()
            {
                return true;
            }

            protected function getIdsInfo($table, $fields_info = null, &$requested_fields = null, $requested_types = null)
            {
                return [];
            }
        };
        $class::$error = $error;

        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    public function testRequestErrorsKeepTheirStatus(): void
    {
        foreach ([new BadRequestException("Invalid id field 'x'."), new NotFoundException('Table "t" does not exist.')] as $error) {
            foreach (self::CALLS as $method => $args) {
                try {
                    $this->resource($error)->$method(...$args);
                    $this->fail("$method returned without an error");
                } catch (\Exception $ex) {
                    $this->assertSame($error, $ex, $method);
                }
            }
        }
    }

    public function testOtherErrorsAreReportedWithTheTable(): void
    {
        foreach (self::CALLS as $method => $args) {
            try {
                $this->resource(new \RuntimeException('connection lost'))->$method(...$args);
                $this->fail("$method returned without an error");
            } catch (InternalServerErrorException $ex) {
                $this->assertStringContainsString("from 't'.\nconnection lost", $ex->getMessage(), $method);
                $this->assertSame(500, $ex->getStatusCode(), $method);
            }
        }
    }
}
