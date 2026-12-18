<?php

namespace DreamFactory\Core\Database\Tests\Records;

use DreamFactory\Core\Database\Resources\BaseDbTableResource;
use DreamFactory\Core\Database\Schema\ColumnSchema;
use DreamFactory\Core\Exceptions\BadRequestException;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

/**
 * How record values for binary fields are parsed for create and update.
 */
class BinaryFieldValueTest extends TestCase
{
    private ?Container $previous = null;

    protected function setUp(): void
    {
        $this->previous = Container::getInstance();
        $app = new Container();
        $app->instance('config', new Repository(['df' => ['db_binary_url' => ['fetch' => true]]]));
        Container::setInstance($app);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
    }

    private function fields(bool $allowNull = true): array
    {
        return [
            'name' => new ColumnSchema(['name' => 'name', 'type' => 'string']),
            'data' => new ColumnSchema(['name' => 'data', 'type' => 'binary', 'allow_null' => $allowNull]),
        ];
    }

    private function parse(array $record, bool $forUpdate = false, bool $allowNull = true): array
    {
        return (new BinaryFieldTableResource())->parse($record, $this->fields($allowNull), $forUpdate);
    }

    public function testBase64ContentIsDecoded(): void
    {
        $this->assertSame(['name' => 'f1', 'data' => 'MARKER'], $this->parse(['name' => 'f1', 'data' => 'TUFSS0VS']));
    }

    public function testUpdateWithoutTheBinaryFieldLeavesItOut(): void
    {
        $this->assertSame(['name' => 'f1-renamed'], $this->parse(['name' => 'f1-renamed'], true));
    }

    public function testCreateWithoutAnOptionalBinaryFieldLeavesItOut(): void
    {
        $this->assertSame(['name' => 'f2'], $this->parse(['name' => 'f2']));
    }

    public function testCreateWithoutARequiredBinaryField(): void
    {
        $this->expectExceptionObject(new BadRequestException("Required field 'data' can not be NULL."));
        $this->parse(['name' => 'f2'], false, false);
    }

    public function testNullIsStoredAsNull(): void
    {
        $this->assertSame(['name' => 'f1', 'data' => null], $this->parse(['name' => 'f1', 'data' => null], true));
        $this->assertSame(['data' => null], $this->parse(['data' => []], true));
    }

    public function testNullForAColumnThatRequiresAValue(): void
    {
        $this->expectExceptionObject(new BadRequestException("Field 'data' can not be NULL."));
        $this->parse(['data' => null], true, false);
    }

    public function testStructuredValue(): void
    {
        $this->expectExceptionObject(
            new BadRequestException("Field 'data' takes base64-encoded content or an http or https URL.")
        );
        $this->parse(['data' => ['content' => 'TUFSS0VS']]);
    }

    public function testUrlOnAHostOutsidePublicRanges(): void
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage("The URL for field 'data' must be on a public host.");
        $this->parse(['name' => 'f2', 'data' => 'http://127.0.0.1/marker.txt']);
    }

    public function testUrlWhileReadingUrlsIsTurnedOff(): void
    {
        Container::getInstance()->make('config')->set('df.db_binary_url.fetch', false);
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('DF_DB_BINARY_URL_FETCH');
        $this->parse(['name' => 'f2', 'data' => 'https://files.example.test/marker.txt']);
    }
}

/**
 * Table resource that exposes parseRecord() and keeps other field values as given.
 */
class BinaryFieldTableResource extends BaseDbTableResource
{
    public function __construct()
    {
    }

    public function parse(array $record, array $fields, bool $forUpdate): array
    {
        return $this->parseRecord($record, $fields, null, $forUpdate);
    }

    protected function parseValueForSet($value, $field_info, $for_update = false)
    {
        return $value;
    }

    public function retrieveRecordsByFilter($table, $filter = null, $params = [], $extras = [])
    {
        return [];
    }

    protected function getIdsInfo($table, $fields_info = null, &$requested_fields = null, $requested_types = null)
    {
        return [];
    }

    protected function commitTransaction($extras = null)
    {
        return null;
    }

    protected function rollbackTransaction()
    {
        return null;
    }
}
