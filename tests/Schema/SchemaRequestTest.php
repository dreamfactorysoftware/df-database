<?php

namespace DreamFactory\Core\Database\Tests\Schema;

use DreamFactory\Core\Database\Components\Schema;
use DreamFactory\Core\Database\Resources\DbSchemaResource;
use DreamFactory\Core\Database\Schema\ColumnSchema;
use DreamFactory\Core\Database\Schema\TableSchema;
use DreamFactory\Core\Exceptions\BadRequestException;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Table and field definitions sent to the _schema resource, by system administrators and by other users whose role
 * allows schema changes.
 */
class SchemaRequestTest extends TestCase
{
    private ?Container $previous = null;

    protected function setUp(): void
    {
        if (!class_exists('Log')) {
            class_alias(Log::class, 'Log');
        }
        $this->previous = Container::getInstance();
        $this->useConfig(true);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
        Facade::setFacadeApplication($this->previous);
        Facade::clearResolvedInstances();
    }

    private function useConfig(bool $adminOnly): void
    {
        $app = new Container();
        $app->instance('config', new Repository(['df' => ['db_schema' => ['sql_admin_only' => $adminOnly]]]));
        $app->instance('log', new NullLogger());
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
    }

    private function resource(bool $admin): RecordingSchemaResource
    {
        return RecordingSchemaResource::make($admin);
    }

    private function create(RecordingSchemaResource $resource, array $table): array
    {
        return $resource->updateSchema([$table]);
    }

    public function testRoleUserCreatesATableWithPlainDefinitions(): void
    {
        $resource = $this->resource(false);
        $this->create($resource, [
            'name'    => 'orders',
            'options' => 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'field'   => [
                ['name' => 'id', 'type' => 'id'],
                ['name' => 'note', 'type' => 'string', 'length' => 80, 'default' => 'none', 'allow_null' => true],
                ['name' => 'Placed On', 'type' => 'timestamp', 'default' => ['expression' => 'CURRENT_TIMESTAMP']],
            ],
        ]);

        $created = $resource->recording->created[0];
        $this->assertSame('orders', $created['table']['name']);
        $this->assertSame(['id', 'note', 'Placed On'], array_keys($created['options']['columns']));
    }

    private function ordersTable(RecordingSchemaResource $resource): void
    {
        $table = new TableSchema(['name' => 'orders', 'internalName' => 'public.orders', 'quotedName' => '"orders"']);
        $table->addColumn(new ColumnSchema(['name' => 'customer_id', 'type' => 'integer', 'dbType' => 'integer']));
        $resource->tables['orders'] = $table;
    }

    private function makeReference(RecordingSchemaResource $resource, string $onDelete, string $refTable = 'customers'): void
    {
        $this->ordersTable($resource);
        $resource->updateSchema([[
            'name'  => 'orders',
            'field' => [[
                'name'           => 'customer_id',
                'type'           => 'integer',
                'is_foreign_key' => true,
                'ref_table'      => $refTable,
                'ref_field'      => 'id',
                'ref_on_delete'  => $onDelete,
                'allow_null'     => false,
            ]],
        ]], true);
    }

    public function testRoleUserMakesAColumnAReference(): void
    {
        $resource = $this->resource(false);
        $this->makeReference($resource, 'set null');
        $reference = $resource->recording->references[0][0];
        $this->assertSame('SET NULL', $reference['delete']);
        $this->assertSame('public.customers', $reference['ref_table']);
    }

    public function testReferenceToATableOfAnotherSchema(): void
    {
        $resource = $this->resource(true);
        $this->expectException(BadRequestException::class);
        $this->makeReference($resource, 'CASCADE', 'other_db.customers');
    }

    public function testRoleUserGetsBadRequestForSqlText(): void
    {
        $cases = [
            ['name' => 'copy1', 'options' => 'SELECT id, word FROM other_table', 'field' => [['name' => 'a', 'type' => 'integer']]],
            ['name' => 'copy1', 'options' => 'WITH (fillfactor=70)', 'field' => [['name' => 'a', 'type' => 'integer']]],
            ['name' => 't1', 'field' => [['name' => 'a', 'sql' => 'int NULL']]],
            ['name' => 't1', 'field' => [['name' => 'a', 'type' => 'integer', 'default' => ['expression' => '(1+1)']]]],
            ['name' => 't1', 'field' => [['name' => 'a', 'type' => 'int AS (id * 2)']]],
            ['name' => 't1', 'field' => [['name' => 'a', 'type' => 'string', 'length' => '1) NULL, b int']]],
            ['name' => 't1', 'field' => [['name' => 'a', 'type' => 'string', 'db_function' => [['use' => ['SELECT'], 'function' => 'UPPER({value})']]]]],
        ];
        foreach ($cases as $i => $table) {
            $resource = $this->resource(false);
            try {
                $this->create($resource, $table);
                $this->fail("case $i was accepted");
            } catch (BadRequestException $ex) {
                $this->assertSame([], $resource->recording->created, "case $i");
            }
        }
    }

    public function testAdministratorSendsSqlText(): void
    {
        $resource = $this->resource(true);
        $this->create($resource, [
            'name'    => 't1',
            'options' => 'PARTITION BY HASH(a) PARTITIONS 2',
            'field'   => [
                ['name' => 'a', 'sql' => 'int NULL'],
                ['name' => 'b', 'type' => 'integer', 'default' => ['expression' => '(1+1)']],
                ['name' => 'c', 'type' => 'int unsigned zerofill'],
            ],
        ]);
        $this->assertCount(1, $resource->recording->created);
    }

    public function testSettingAcceptsSqlTextFromRoleUsers(): void
    {
        $this->useConfig(false);
        $resource = $this->resource(false);
        $this->create($resource, ['name' => 't1', 'field' => [['name' => 'a', 'sql' => 'int NULL']]]);
        $this->assertCount(1, $resource->recording->created);
    }

    public function testEveryCallerGetsBadRequestForTableOptionsThatAreQueries(): void
    {
        $resource = $this->resource(true);
        $this->expectException(BadRequestException::class);
        $this->create($resource, [
            'name'    => 'copy1',
            'options' => 'SELECT id, word FROM other_table',
            'field'   => [['name' => 'a', 'type' => 'integer']],
        ]);
    }

    public function testNamesAndSchemaPrefixes(): void
    {
        foreach ([true, false] as $admin) {
            $resource = $this->resource($admin);
            $this->create($resource, ['name' => 'sales.orders', 'field' => [['name' => 'a', 'type' => 'integer']]]);
            $this->assertCount(1, $resource->recording->created);

            foreach (['other_db.orders', 'a`b', 'a.b.c'] as $name) {
                try {
                    $this->create($resource, ['name' => $name, 'field' => [['name' => 'a', 'type' => 'integer']]]);
                    $this->fail("$name was accepted");
                } catch (BadRequestException $ex) {
                    $this->addToAssertionCount(1);
                }
            }
            foreach (['we`ird', 'a.b', 'x(y)'] as $name) {
                try {
                    $this->create($resource, ['name' => 't2', 'field' => [['name' => $name, 'type' => 'integer', 'is_index' => true]]]);
                    $this->fail("$name was accepted");
                } catch (BadRequestException $ex) {
                    $this->addToAssertionCount(1);
                }
            }
            $this->assertCount(1, $resource->recording->created);
        }
    }

    public function testReferenceToAnExistingTableKeepsItsNames(): void
    {
        foreach ([true, false] as $admin) {
            $resource = $this->resource($admin);
            $target = new TableSchema(['name' => 'parts & labor', 'internalName' => 'public.parts & labor', 'quotedName' => '"parts & labor"']);
            $target->addColumn(new ColumnSchema(['name' => 'part/no', 'type' => 'integer', 'dbType' => 'integer']));
            $resource->tables['parts & labor'] = $target;
            $this->makeReference($resource, 'CASCADE', 'parts & labor');
            $reference = $resource->recording->references[0][0];
            $this->assertSame('public.parts & labor', $reference['ref_table']);
        }
    }

    public function testReferenceNamesNotFoundFollowTheRulesForNewNames(): void
    {
        $cases = [
            ['parts & labor', 'id'],
            ['customers', 'part/no'],
        ];
        foreach ($cases as [$refTable, $refField]) {
            $resource = $this->resource(true);
            $resource->tables['customers'] = new TableSchema(['name' => 'customers', 'internalName' => 'public.customers', 'quotedName' => '"customers"']);
            $this->ordersTable($resource);
            try {
                $resource->updateSchema([[
                    'name'  => 'orders',
                    'field' => [[
                        'name'           => 'customer_id',
                        'type'           => 'integer',
                        'is_foreign_key' => true,
                        'ref_table'      => $refTable,
                        'ref_field'      => $refField,
                        'allow_null'     => false,
                    ]],
                ]], true);
                $this->fail("$refTable.$refField was accepted");
            } catch (BadRequestException $ex) {
                $this->assertSame([], $resource->recording->references);
            }
        }
    }

    public function testRoleUserTableOptions(): void
    {
        $resource = $this->resource(false);
        $this->create($resource, [
            'name'    => 't1',
            'options' => "ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Orders'",
            'field'   => [['name' => 'a', 'type' => 'integer']],
        ]);
        $this->assertCount(1, $resource->recording->created);

        foreach (["ENGINE=FEDERATED CONNECTION='mysql://host/db/t'", "DATA DIRECTORY='/var/data'"] as $options) {
            try {
                $this->create($resource, ['name' => 't2', 'options' => $options, 'field' => [['name' => 'a', 'type' => 'integer']]]);
                $this->fail("$options was accepted");
            } catch (BadRequestException $ex) {
                $this->assertCount(1, $resource->recording->created);
            }
        }

        $admin = $this->resource(true);
        $this->create($admin, ['name' => 't2', 'options' => "DATA DIRECTORY='/var/data'", 'field' => [['name' => 'a', 'type' => 'integer']]]);
        $this->assertCount(1, $admin->recording->created);
    }

    public function testForeignKeyActions(): void
    {
        $resource = $this->resource(true);
        $this->expectExceptionObject(new BadRequestException(
            "Foreign key action 'CASCADE ON UPDATE CASCADE' is not one of CASCADE, SET NULL, SET DEFAULT, RESTRICT, NO ACTION."
        ));
        $this->makeReference($resource, 'CASCADE ON UPDATE CASCADE');
    }

    public function testRoleUserUpdatesAnExistingColumnWithItsDescribedValues(): void
    {
        $resource = $this->resource(false);
        $table = new TableSchema(['name' => 'orders', 'internalName' => 'public.orders', 'quotedName' => '"orders"']);
        $table->addColumn(new ColumnSchema([
            'name'         => 'placed',
            'type'         => 'timestamp_on_update',
            'dbType'       => 'timestamp(0) without time zone',
            'defaultValue' => ['expression' => 'CURRENT_TIMESTAMP on update CURRENT_TIMESTAMP'],
            'refOnDelete'  => 'A',
        ]));
        $resource->tables['orders'] = $table;

        $resource->updateSchema([[
            'name'  => 'orders',
            'field' => [[
                'name'          => 'placed',
                'type'          => 'timestamp_on_update',
                'db_type'       => 'timestamp(0) without time zone',
                'default'       => ['expression' => 'CURRENT_TIMESTAMP on update CURRENT_TIMESTAMP'],
                'ref_on_delete' => 'A',
                'allow_null'    => false,
            ]],
        ]], true);
        $this->assertCount(1, $resource->recording->updated);
    }
}

class RecordingSchemaResource extends DbSchemaResource
{
    public bool $admin = false;
    public RecordingSchema $recording;
    public array $tables = [];

    public static function make(bool $admin): self
    {
        /** @var self $resource */
        $resource = (new \ReflectionClass(static::class))->newInstanceWithoutConstructor();
        $resource->admin = $admin;
        $resource->recording = new RecordingSchema(null);
        $resource->parent = new class($resource) {
            public function __construct(private RecordingSchemaResource $resource)
            {
            }

            public function getSchema()
            {
                return $this->resource->recording;
            }

            public function getNamingSchema()
            {
                return 'public';
            }

            public function getSchemas()
            {
                return ['public', 'sales'];
            }

            public function getTableSchema($name)
            {
                return $this->resource->tables[strtolower($name)] ?? null;
            }
        };

        return $resource;
    }

    protected function isAdministrativeCaller()
    {
        return $this->admin;
    }

    public function setSchemaFieldExtras($extras)
    {
    }

    public function setSchemaTableExtras($extras)
    {
    }

    public function removeSchemaExtrasForFields($table_name, $field_names)
    {
    }
}

class RecordingSchema extends Schema
{
    const LEFT_QUOTE_CHARACTER = '"';
    const RIGHT_QUOTE_CHARACTER = '"';

    public array $created = [];
    public array $updated = [];
    public array $references = [];

    public function supportsResourceType($type)
    {
        return true;
    }

    public function createTable($table, $options)
    {
        if (!empty($addOn = array_get($table, 'options'))) {
            self::assertSafeTableOptions($addOn);
        }
        $this->created[] = ['table' => $table, 'options' => $options];

        return true;
    }

    public function updateTable($tableSchema, $changes)
    {
        $this->updated[] = $changes;
    }

    public function createFieldReferences($references)
    {
        $this->references[] = $references;
    }
}
