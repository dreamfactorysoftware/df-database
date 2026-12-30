<?php

namespace DreamFactory\Core\Database\Tests\Schema;

use DreamFactory\Core\Database\Schema\TableSchema;
use DreamFactory\Core\Database\Services\BaseDbService;
use PHPUnit\Framework\TestCase;

/** The list of tables a service keeps in the cache. */
class TableListCacheTest extends TestCase
{
    public function testAKeptListIsReadOnce(): void
    {
        $list = ['orders' => new TableSchema(['name' => 'orders'])];
        $service = new ListingService($list);
        $this->assertSame($list, $service->getTableNames());
        $this->assertSame([1, 0], [$service->reads, $service->listed]);
    }

    public function testAnEmptyListIsAnAnswer(): void
    {
        $service = new ListingService([]);
        $this->assertSame([], $service->getTableNames());
        $this->assertSame(0, $service->listed);
    }

    /** @return array<string, array{0: mixed, 1: bool}> */
    public static function listsThatAreMadeAgain(): array
    {
        return [
            'nothing kept'         => [null, false],
            'something else in it' => [['orders' => 'orders'], false],
            'asked for'            => [['orders' => new TableSchema(['name' => 'orders'])], true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('listsThatAreMadeAgain')]
    public function testTheListIsMadeAgain(mixed $kept, bool $refresh): void
    {
        $service = new ListingService($kept);
        $this->assertSame([], $service->getTableNames(null, $refresh));
        $this->assertSame(1, $service->listed);
        $this->assertSame([], $service->kept);
    }
}

/** A service with a cache of its own and a database without schemas. */
class ListingService extends BaseDbService
{
    public int $reads = 0;
    public int $listed = 0;

    public function __construct(public mixed $kept)
    {
    }

    public function getFromCache($key, $default = null)
    {
        $this->reads++;

        return $this->kept ?? $default;
    }

    public function addToCache($key, $value, $forever = false)
    {
        $this->kept = $value;
    }

    public function removeFromCache($key)
    {
        $this->kept = null;

        return true;
    }

    public function getNamingSchema()
    {
        return '';
    }

    public function getSchema()
    {
        return null;
    }

    public function getSchemas($refresh = false)
    {
        $this->listed++;

        return [];
    }

    public function getSchemaExtrasForTables($table_names, $include_fields = true, $select = '*')
    {
        return [];
    }
}
