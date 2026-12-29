<?php

namespace DreamFactory\Core\Database\Tests\Records;

use DreamFactory\Core\Components\ServiceCacheable;
use DreamFactory\Core\Database\Resources\BaseDbTableResource;
use DreamFactory\Core\Database\Services\BaseDbService;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Utility\ServiceRequest;
use DreamFactory\Core\Utility\Session;
use Orchestra\Testbench\TestCase;

/**
 * Keys of the record cache: how they are built, shared and removed.
 */
class RecordCacheKeyTest extends TestCase
{
    private KeyedParent $parent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parent = new KeyedParent();
    }

    /** Signs in with a value for the lookup {region}. */
    private function region(string $region, array $services = []): void
    {
        $this->signIn(1, $services, ['region' => $region]);
    }

    private function signIn(int $id, array $services = [], array $lookups = []): void
    {
        Session::put('user.id', $id);
        Session::put('user.email', "user$id@example.com");
        Session::put('role.id', 1);
        Session::put('role.services', $services);
        Session::put('lookup', $lookups);
    }

    private function key(array $options = [], ?string $id = null): string
    {
        return KeyedTable::make($this->parent, $id, $options)->key();
    }

    /** Runs one GET; returns the number of database reads it took. */
    private function reads(array $options, ?string $id = null): int
    {
        $before = $this->parent->reads;
        KeyedTable::make($this->parent, $id, $options)->get();

        return $this->parent->reads - $before;
    }

    private static function filter(string $value, string $op = '='): array
    {
        return ['ss_filters' => ['filters' => [['name' => 'region', 'operator' => $op, 'value' => $value]], 'filter_op' => 'AND']];
    }

    private static function line(string $component, array $filters = [], int $verbs = 1): array
    {
        return ['service' => 'db', 'component' => $component, 'verb_mask' => $verbs, 'requestor_mask' => 3,
                'filters' => $filters, 'filter_op' => 'AND'];
    }

    public static function kinds(): array
    {
        return [
            'by id'     => ['5', []],
            'by ids'    => [null, ['ids' => '1,2']],
            'by filter' => [null, ['filter' => 'a=1']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function testEntriesByKindOfRead(?string $id, array $options): void
    {
        $options += self::filter('{region}');

        foreach (['north', 'south'] as $region) {
            $this->region($region);
            $this->assertSame(1, $this->reads($options, $id));
            $this->assertSame(0, $this->reads($options, $id), 'same value, from the cache');
        }
        $this->region('north');
        $this->assertSame(0, $this->reads($options, $id), 'the first entry is still there');
    }

    public function testRequestsWithTheSameLookupValuesShareAnEntry(): void
    {
        $options = self::filter('{region}');
        $this->signIn(1, [], ['region' => 'north']);
        $north = $this->key($options);
        $this->signIn(2, [], ['region' => 'north']);
        $this->assertSame($north, $this->key($options));
        $this->signIn(2, [], ['region' => 'south']);
        $this->assertNotSame($north, $this->key($options));
    }

    public function testKeyWithLookupsInTheRequest(): void
    {
        foreach ([['filter' => 'region = {region}'], ['filter' => 'region = :r', 'params' => [':r' => '{region}']]] as $options) {
            $this->region('north');
            $north = $this->key($options);
            $this->assertSame($north, $this->key($options + ['_' => '1700000000']));
            $this->region('south');
            $this->assertNotSame($north, $this->key($options));
        }
    }

    public function testKeyWithServiceSettings(): void
    {
        $this->signIn(1);
        $plain = $this->key(['limit' => 5]);
        $this->parent->settings = 'north';
        $north = $this->key(['limit' => 5]);
        $this->parent->settings = 'south';

        $this->assertCount(3, array_unique([$plain, $north, $this->key(['limit' => 5])]));
    }

    private function settingsKey(array $config): string
    {
        return (new class(['id' => 1, 'name' => 'db', 'config' => $config + ['host' => 'db.example.com', 'cache_ttl' => 5]])
            extends BaseDbService {
        })->getSettingsCacheKey();
    }

    public function testSettingsCacheKey(): void
    {
        $config = ['statements' => ["SET @region = '{region}'"]];
        $this->region('north');
        $north = $this->settingsKey($config);
        $this->assertSame($north, $this->settingsKey($config));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $north);
        $this->region('south');
        $this->assertNotSame($north, $this->settingsKey($config));

        $this->assertSame('', $this->settingsKey(['statements' => ["SET @region = 'north'"]]));
    }

    public function testSettingsCacheKeyWithAnOAuthService(): void
    {
        $this->signIn(1);
        $first = $this->settingsKey(['oauth_service_id' => 4]);
        $this->assertSame($first, $this->settingsKey(['oauth_service_id' => 4]));
        $this->signIn(2);
        $this->assertNotSame($first, $this->settingsKey(['oauth_service_id' => 4]));
        $this->assertSame('', $this->settingsKey(['oauth_service_id' => null]));
    }

    public function testInstancesOfAServiceShareTheListOfCacheKeys(): void
    {
        $make = fn () => new class(['id' => 3, 'name' => 'db', 'config' => ['cache_ttl' => 60]]) extends BaseDbService {
        };
        [$outer, $inner] = [$make(), $make()];
        $outer->addToCache('a', 1);
        $inner->addToCache('b', 2);
        $outer->addToCache('c', 3);

        $make()->flush();

        $this->assertSame([null, null, null], array_map([$make(), 'getFromCache'], ['a', 'b', 'c']));
    }

    public function testKeyIsTheTableAndADigest(): void
    {
        $this->signIn(1);
        foreach ([[], ['limit' => 5], ['filter' => 'note = ' . str_repeat('x', 5000)]] as $options) {
            $this->assertMatchesRegularExpression('/^Items:[0-9a-f]{64}$/', $this->key($options));
            $this->assertMatchesRegularExpression('/^Items:[0-9a-f]{64}$/', $this->key($options, '5'));
        }
    }

    public function testRequestsWithTheSameOptionsShareAnEntry(): void
    {
        $this->signIn(1);
        $key = $this->key(['limit' => 5, 'filter' => 'a=1']);

        $this->assertSame($key, $this->key(['filter' => 'a=1', 'limit' => 5]));
        $this->assertSame($key, $this->key(['filter' => 'a=1', 'limit' => 5, 'fields' => '*', '_' => '9']));
        $this->signIn(2);
        $this->assertSame($key, $this->key(['limit' => 5, 'filter' => 'a=1']));
    }

    public function testOptionsCountByExactNameAndValue(): void
    {
        $this->signIn(1);
        $cases = [
            ['filter' => 'id=1'],
            ['FILTER' => 'id=1'],
            ['filter' => 'ID=1'],
            ['filter' => 'id=1', 'FILTER' => 'id=2'],
            ['filter' => 'id=2', 'FILTER' => 'id=1'],
            ['filter' => 'id=1&limit=5'],
            ['filter' => 'id=1', 'limit' => '5'],
            ['filter' => 'id=1', 'params' => ['a' => 'b']],
            ['filter' => 'id=1', 'params.a' => 'b'],
        ];

        $this->assertCount(count($cases), array_unique(array_map(fn ($options) => $this->key($options), $cases)));
    }

    public function testIdAndListHaveTheirOwnEntries(): void
    {
        $this->signIn(1);
        $keys = [
            $this->key(),
            $this->key([], '5'),
            $this->key(['ids' => '5']),
            $this->key(['fields' => 'id']),
            $this->key([], 'fields=id'),
            $this->key(['fields' => 'id'], '5'),
        ];

        $this->assertCount(count($keys), array_unique($keys));
    }

    public function testRefreshRenewsTheEntry(): void
    {
        $this->signIn(1);
        $this->assertSame(1, $this->reads(['limit' => 5]));
        $this->assertSame(1, $this->reads(['limit' => 5, 'refresh' => 'true']));
        $this->assertSame(0, $this->reads(['limit' => 5]));
        $this->assertSame($this->key(['limit' => 5]), $this->key(['limit' => 5, 'refresh' => 'true']));
    }

    public function testKeyWithRelatedRecords(): void
    {
        $options = ['related' => ['orders' => ['name' => 'orders', 'limit' => 10]]];
        $filtered = [['name' => 'region', 'operator' => '=', 'value' => '{region}']];

        $this->region('north', [self::line('_table/*')]);
        $all = $this->key($options);
        $this->region('south', [self::line('_table/*')]);
        $this->assertSame($all, $this->key($options), 'no values, one entry');

        $this->region('north', [self::line('_table/*'), self::line('_table/orders/*', $filtered)]);
        $north = $this->key($options);
        $this->assertNotSame($all, $north);
        $this->region('south', [self::line('_table/*'), self::line('_table/orders/*', $filtered)]);
        $this->assertNotSame($north, $this->key($options));

        $this->region('north', [self::line('_table/*'), self::line('_table/orders/*', [], 0)]);
        $this->assertNotSame($all, $this->key($options), 'another role configuration');

        // filters for other verbs do not change the key
        $this->region('north', [self::line('_table/*', $filtered, 2)]);
        $write = $this->key($options);
        $this->region('south', [self::line('_table/*', $filtered, 2)]);
        $this->assertSame($write, $this->key($options));
    }

    public function testKeyWithAlwaysFetchedRelationships(): void
    {
        $lines = [self::line('*', [['name' => 'region', 'operator' => '=', 'value' => '{region}']])];
        $this->region('north', $lines);
        $plain = $this->key(['limit' => 5]);
        $this->region('south', $lines);
        $this->assertSame($plain, $this->key(['limit' => 5]));

        $this->parent->alwaysFetch = true;
        $south = $this->key(['limit' => 5]);
        $this->region('north', $lines);
        $this->assertNotSame($south, $this->key(['limit' => 5]));
    }

    public function testFlushRemovesEveryEntry(): void
    {
        $cases = [[self::filter('{region}'), null], [self::filter('{region}'), '5'], [['ids' => str_repeat('1,', 300) . '2'], null]];
        foreach (['north', 'south'] as $region) {
            $this->region($region);
            foreach ($cases as [$options, $id]) {
                $this->reads($options, $id);
                $this->assertSame(0, $this->reads($options, $id));
            }
        }

        $this->parent->flush();

        foreach (['north', 'south'] as $region) {
            $this->region($region);
            foreach ($cases as $i => [$options, $id]) {
                // the request without lookups is one entry for both
                $this->assertSame('south' === $region && 2 === $i ? 0 : 1, $this->reads($options, $id));
            }
        }
    }
}

/** Database service stand-in with the record cache of a service. */
class KeyedParent
{
    use ServiceCacheable;

    public int $reads = 0;
    public string $settings = '';
    public bool $alwaysFetch = false;

    public function __construct()
    {
        $this->cacheTTL = 60;
        $this->setCachePrefix('service_9:');
        $this->setConfigBasedCachePrefix('host3306db:');
    }

    public function getCacheEnabled()
    {
        return true;
    }

    public function getSettingsCacheKey()
    {
        return $this->settings;
    }

    public function getTableSchema($name)
    {
        return (object)['fetchRequiresRelations' => $this->alwaysFetch];
    }
}

/** Table resource whose database reads are replaced by a counter on the parent. */
class KeyedTable extends BaseDbTableResource
{
    public static function make(KeyedParent $parent, ?string $id, array $options): self
    {
        /** @var self $r */
        $r = (new \ReflectionClass(static::class))->newInstanceWithoutConstructor();
        $r->parent = $parent;
        $r->resource = 'Items';
        $r->resourceId = $id;
        $r->request = new ServiceRequest();
        $r->request->setMethod(Verbs::GET);
        $r->request->setParameters($options);

        return $r;
    }

    public function key(): string
    {
        return $this->getRecordCacheKey('Items', (array)$this->request->getParameters());
    }

    public function get()
    {
        return $this->handleGET();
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
