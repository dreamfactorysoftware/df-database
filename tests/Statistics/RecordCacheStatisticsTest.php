<?php

namespace DreamFactory\Core\Database\Tests\Statistics;

use DreamFactory\Core\Database\Resources\BaseDbTableResource;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Utility\ServiceRequest;
use Orchestra\Testbench\TestCase;

/**
 * Request statistics note a cache hit when a GET on table records is answered from the record cache
 * (by id, by ids and by filter), and not when the records are read from the database.
 */
class RecordCacheStatisticsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!class_exists(StatContext::class)) {
            $this->markTestSkipped('df-core without request statistics');
        }
    }

    protected function tearDown(): void
    {
        if (class_exists(StatContext::class)) {
            StatContext::reset();
        }
        parent::tearDown();
    }

    /** Runs one GET as the request's entry call; returns [entry cache hit, database reads]. */
    private function entryGet(CacheParent $parent, ?string $id, array $params): array
    {
        StatContext::reset();
        StatContext::setMode(StatContext::MODE_WEB);
        StatContext::expectEntry('db');
        $token = StatContext::enter($parent, Verbs::GET);
        $before = $parent->reads;
        TableProbe::make($parent, $id, $params)->get();
        StatContext::leave($token, 200, false);

        return [StatContext::snapshot()['entry_cache'], $parent->reads - $before];
    }

    public static function readKinds(): array
    {
        return [
            'by id'     => ['5', []],
            'by ids'    => [null, ['ids' => '1,2']],
            'by filter' => [null, ['filter' => 'a=1']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('readKinds')]
    public function testCachedReadIsNotedAsCacheHit(?string $id, array $params): void
    {
        $parent = new CacheParent(true);

        $this->assertSame([false, 1], $this->entryGet($parent, $id, $params), 'first read goes to the database');
        $this->assertSame([true, 0], $this->entryGet($parent, $id, $params), 'second read comes from the cache');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('readKinds')]
    public function testRefreshIsNotACacheHit(?string $id, array $params): void
    {
        $parent = new CacheParent(true);
        $this->entryGet($parent, $id, $params);

        $this->assertSame([false, 1], $this->entryGet($parent, $id, $params + ['refresh' => true]));
    }

    public function testCachedReadIsAnsweredWhateverTheNoteDoes(): void
    {
        foreach ([NotesThatThrow::class, NotesWithoutCacheHit::class, 'DreamFactory\\Core\\Statistics\\NoSuchClass']
                 as $notes) {
            TableProbe::useNotes($notes);
            try {
                $parent = new CacheParent(true);
                TableProbe::make($parent, '5', [])->get();
                $this->assertSame(['id' => '5'], TableProbe::make($parent, '5', [])->get(), $notes);
                $this->assertSame(1, $parent->reads, $notes);
            } finally {
                TableProbe::useNotes(StatContext::class);
            }
        }
        $this->assertSame(1, NotesThatThrow::$calls);
    }

    public function testNoCacheHitWhenTheServiceCacheIsOff(): void
    {
        $parent = new CacheParent(false);
        $this->entryGet($parent, '5', []);

        $this->assertSame([false, 1], $this->entryGet($parent, '5', []));
    }
}

/** Database service stand-in with an in-memory record cache. */
class CacheParent
{
    public int $reads = 0;
    private array $cache = [];

    public function __construct(private bool $cacheEnabled)
    {
    }

    public function getName()
    {
        return 'db';
    }

    public function getType()
    {
        return 'sqlite';
    }

    public function getServiceId()
    {
        return 9;
    }

    public function getSettingsCacheKey()
    {
        return '';
    }

    public function getTableSchema($name)
    {
        return null;
    }

    public function getCacheEnabled()
    {
        return $this->cacheEnabled;
    }

    public function getFromCache($key, $default = null)
    {
        return $this->cache[$key] ?? $default;
    }

    public function addToCache($key, $value, $forever = false)
    {
        $this->cache[$key] = $value;
    }
}

/** Table resource whose database reads are replaced by a counter on the parent. */
class TableProbe extends BaseDbTableResource
{
    public static function make(CacheParent $parent, ?string $id, array $params): self
    {
        /** @var self $r */
        $r = (new \ReflectionClass(static::class))->newInstanceWithoutConstructor();
        $r->parent = $parent;
        $r->resource = 'items';
        $r->resourceId = $id;
        $r->request = new ServiceRequest();
        $r->request->setMethod(Verbs::GET);
        foreach ($params as $k => $v) {
            $r->request->setParameter($k, $v);
        }

        return $r;
    }

    public function get()
    {
        return $this->handleGET();
    }

    public static function useNotes(string $class): void
    {
        self::$statisticsNotes = $class;
    }

    public function doesTableExist($name, $returnName = false)
    {
        return $name;
    }

    public function retrieveRecordsByIds($table, $ids, $extras = [])
    {
        $this->parent->reads++;

        return [['id' => 1]];
    }

    public function retrieveRecordById($table, $id, $extras = [])
    {
        $this->parent->reads++;

        return ['id' => $id];
    }

    public function retrieveRecordsByFilter($table, $filter = null, $params = [], $extras = [])
    {
        $this->parent->reads++;

        return [['id' => 1]];
    }

    public function getResourceName()
    {
        return '_table';
    }

    public function listResources($schema = null, $refresh = false)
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

class NotesThatThrow
{
    public static int $calls = 0;

    public static function cacheHit(): void
    {
        self::$calls++;
        throw new \Error('note failed');
    }
}

class NotesWithoutCacheHit
{
}
