<?php

namespace DreamFactory\Core\Database\Tests\Records;

use DreamFactory\Core\Database\Components\Schema;
use DreamFactory\Core\Database\Resources\BaseDbTableResource;
use DreamFactory\Core\Database\Resources\BaseNoSqlDbTableResource;
use DreamFactory\Core\Database\Schema\ColumnSchema;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\InternalServerErrorException;
use DreamFactory\Core\Utility\Session;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Written records and the server-side filter of a role: a record is taken when it could be read afterwards.
 */
class RecordFilterTest extends TestCase
{
    private static function fields(): array
    {
        $fields = [];
        foreach (['id' => 'integer', 'region' => 'string', 'amount' => 'decimal', 'paid' => 'boolean', 'day' => 'date'] as $name => $type) {
            $fields[$name] = new ColumnSchema(['name' => $name, 'type' => $type, 'allow_null' => true, 'db_type' => $type]);
        }

        return $fields;
    }

    private static function condition(string $name, string $operator, $value = null): array
    {
        return compact('name', 'operator', 'value');
    }

    private function takes(array $record, array $filters, string $combiner = 'AND', bool $update = false): bool
    {
        try {
            (new FilteredTable())->parse($record, static::fields(), ['filters' => $filters, 'filter_op' => $combiner], $update);

            return true;
        } catch (ForbiddenException $ex) {
            return false;
        }
    }

    public static function conditions(): array
    {
        return [
            'list'                     => ['id', 'in', '(3,4)', [3, '4'], [5, 34, null]],
            'list in capitals'         => ['id', 'IN', '( 3 , 4 )', [3, 4], [5]],
            'list of text'             => ['region', 'In', "('North', 'south')", ['North', 'south'], ['north', "'North'", 'East']],
            'text without quotes'      => ['region', 'in', '(north,south)', ['north'], ['(north', 'nor']],
            'text that looks like yes' => ['region', 'in', '(true,1)', ['true', '1'], ['north', '']],
            'text of digits'           => ['region', 'in', '(7)', ['7', 7], ['007', '7.0']],
            'decimals'                 => ['amount', 'in', '(10.5,20)', ['10.50', 20], ['10.51']],
            'yes and no'               => ['paid', 'in', '(true)', [true, 1, 'true'], [false, 0]],
            'days'                     => ['day', 'in', '(2026-01-05,2026-01-06)', ['2026-01-06'], ['2026-01-07']],
            'not in a list'            => ['id', 'not in', '(3,4)', [5, 34], [3, 4, null]],
            'not in a list, capitals'  => ['id', 'NOT IN', '(3,4)', [5], [3, 4]],
            'contains'                 => ['region', 'contains', 'ort', ['north'], ['east', 'NORTH', null]],
            'contains a wildcard'      => ['region', 'contains', 'n%h', ['a north', 'nh'], ['hn']],
            'contains digits'          => ['region', 'Contains', '007', ['a007'], ['a7']],
            'starts with'              => ['region', 'starts with', 'no', ['north'], ['a north', null]],
            'starts with digits'       => ['region', 'Starts With', '12', ['123', 12], ['312']],
            'ends with'                => ['region', 'ends with', 'th', ['north', 'south'], ['the', null]],
            'ends with one letter'     => ['region', 'ENDS WITH', '_h', ['th'], ['h']],
            'like'                     => ['region', 'like', 'n_rth%', ['north', 'north a'], ['nrth', 'a north']],
            'equal in letters'         => ['region', 'eq', 'north', ['north'], ['south', null]],
            'not equal'                => ['region', '!=', 'north', ['south'], ['north', null]],
            'not equal, other form'    => ['region', '<>', 'north', ['south'], ['north']],
            'less'                     => ['id', 'lt', '5', [4], [5, null]],
            'at least'                 => ['id', 'gte', '5', [5, 6], [4]],
            'null'                     => ['region', 'is null', null, [null], ['', 'north']],
            'not null'                 => ['region', 'Is Not Null', null, ['', 'north'], [null]],
        ];
    }

    #[DataProvider('conditions')]
    public function testRecordsByCondition(string $field, string $operator, $value, array $taken, array $refused): void
    {
        foreach ([false, true] as $update) {
            foreach ($taken as $each) {
                $this->assertTrue($this->takes([$field => $each], [self::condition($field, $operator, $value)], 'AND', $update), json_encode($each));
            }
            foreach ($refused as $each) {
                $this->assertFalse($this->takes([$field => $each], [self::condition($field, $operator, $value)], 'AND', $update), json_encode($each));
            }
        }
    }

    public function testListWithAValueOfTheCaller(): void
    {
        Session::put('lookup', ['region' => 'north,south']);
        $filter = [self::condition('region', 'in', '({region})')];
        $this->assertTrue($this->takes(['region' => 'south'], $filter));
        $this->assertFalse($this->takes(['region' => 'east'], $filter));
    }

    public function testOneOfSeveralConditions(): void
    {
        $filters = [self::condition('id', 'in', '(3,4)'), self::condition('region', 'starts with', 'no')];

        $this->assertTrue($this->takes(['id' => 3, 'region' => 'east'], $filters, 'or'));
        $this->assertTrue($this->takes(['id' => 9, 'region' => 'north'], $filters, 'OR'));
        $this->assertFalse($this->takes(['id' => 9, 'region' => 'east'], $filters, 'OR'));
        $this->assertFalse($this->takes(['id' => 3, 'region' => 'east'], $filters, 'AND'));
        // the other field of the stored record is not known here, the statement looks at it
        $this->assertTrue($this->takes(['id' => 9], $filters, 'OR', true));
    }

    public function testAnUpdateWithoutTheFieldIsLeftToTheStatement(): void
    {
        $this->assertTrue($this->takes(['region' => 'east'], [self::condition('id', 'in', '(3,4)')], 'AND', true));
        $this->assertFalse($this->takes(['region' => 'east'], [self::condition('id', 'in', '(3,4)')]));
    }

    #[DataProvider('unknown')]
    public function testAnUnknownOperator(string $operator): void
    {
        $this->expectException(InternalServerErrorException::class);
        $this->takes(['id' => 3], [self::condition('id', $operator, '(3)')]);
    }

    public static function unknown(): array
    {
        return [['among'], ['all'], ['between'], ['']];
    }

    public function testComparisonWithoutAColumn(): void
    {
        $this->assertTrue(BaseDbTableResource::compareByOperator('in', true, 3, '(3,4)'));
        $this->assertFalse(BaseDbTableResource::compareByOperator('not in', true, 3, '(3,4)'));
        $this->assertTrue(BaseDbTableResource::compareByOperator('IN', true, 'b', 'a, b'));
        // a field that is not sent gets its default from the database
        $this->assertTrue(BaseDbTableResource::compareByOperator('!=', false, null, 'north'));
    }

    public function testStoresWithoutSql(): void
    {
        $this->assertTrue(BaseNoSqlDbTableResource::compareByOperator('!=', true, null, 'north'));
        $this->assertTrue(BaseNoSqlDbTableResource::compareByOperator('contains', true, 'a_b', '_'));
        $this->assertFalse(BaseNoSqlDbTableResource::compareByOperator('contains', true, 'ab', '_'));
        $this->assertTrue(BaseNoSqlDbTableResource::compareByOperator('in', true, 3, '(3,4)'));
    }
}

class FilteredTable extends BaseDbTableResource
{
    public function __construct()
    {
        $this->parent = new class {
            public function getSchema()
            {
                return new class extends Schema {
                    public function __construct()
                    {
                    }
                };
            }
        };
    }

    public function parse(array $record, array $fields, array $filter, bool $update): array
    {
        return $this->parseRecord($record, $fields, $filter, $update);
    }

    public function getResourceName()
    {
        return '_table';
    }

    public function listResources($schema = null, $refresh = false)
    {
        return [];
    }

    public function retrieveRecordsByFilter($table, $filter = null, $params = [], $extras = [])
    {
        return [];
    }

    protected function commitTransaction($extras = null)
    {
    }

    protected function rollbackTransaction()
    {
    }

    protected function getIdsInfo($table, $fields_info = null, &$requested_fields = null, $requested_types = null)
    {
        return [];
    }
}
