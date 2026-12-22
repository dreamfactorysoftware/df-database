<?php

namespace DreamFactory\Core\Database\Tests\Schema;

use DreamFactory\Core\Database\Components\Schema;
use DreamFactory\Core\Database\Components\SchemaDefinitionRules;
use DreamFactory\Core\Database\Schema\ColumnSchema;
use DreamFactory\Core\Exceptions\BadRequestException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Names, foreign key actions, table options and field definitions accepted by the _schema resource.
 */
class SchemaDefinitionRulesTest extends TestCase
{
    public static function acceptedNames(): array
    {
        return [['orders'], ['Order Details'], ['order_item2'], ['2020_sales'], ['total$'], ['Order#'], ['line-item'],
            ['número'], ['顧客']];
    }

    #[DataProvider('acceptedNames')]
    public function testAcceptedNames(string $name): void
    {
        SchemaDefinitionRules::checkName($name);
        SchemaDefinitionRules::checkTableName($name);
        $this->addToAssertionCount(1);
    }

    public static function refusedNames(): array
    {
        return [['a.b'], ['a`b'], ['a"b'], ['a]b'], ['a[b'], ["a'b"], ['a(b)'], ['a,b'], ['a;b'], ['*'], [''],
            ["a\nb"], ['a\\b'], ['a/*b'], ['   '], [' orders'], ['orders '], ["a\tb"]];
    }

    #[DataProvider('refusedNames')]
    public function testRefusedFieldNames(string $name): void
    {
        $this->expectException(BadRequestException::class);
        SchemaDefinitionRules::checkName($name);
    }

    public function testNonStringName(): void
    {
        $this->expectException(BadRequestException::class);
        SchemaDefinitionRules::checkName(['x']);
    }

    public function testTableNameWithASchemaOfTheService(): void
    {
        SchemaDefinitionRules::checkTableName('sales.orders', ['public', 'Sales']);
        $this->addToAssertionCount(1);
    }

    public function testTableNameWithAnotherSchema(): void
    {
        $this->expectExceptionObject(new BadRequestException(
            "Table name 'other_db.orders' has a schema prefix that is not a schema of this service."
        ));
        SchemaDefinitionRules::checkTableName('other_db.orders', ['public']);
    }

    public function testTableNameWithTwoPrefixes(): void
    {
        $this->expectException(BadRequestException::class);
        SchemaDefinitionRules::checkTableName('a.b.c', ['a', 'a.b']);
    }

    public static function referenceActions(): array
    {
        return [
            ['cascade', 'CASCADE'],
            ['SET NULL', 'SET NULL'],
            ['set  default', 'SET DEFAULT'],
            ['Restrict', 'RESTRICT'],
            ['NO_ACTION', 'NO ACTION'],
            [null, null],
            ['', null],
        ];
    }

    #[DataProvider('referenceActions')]
    public function testReferenceActions($given, $expected): void
    {
        $this->assertSame($expected, SchemaDefinitionRules::referenceAction($given));
    }

    public function testOtherReferenceAction(): void
    {
        $this->expectExceptionObject(new BadRequestException(
            "Foreign key action 'CASCADE ON UPDATE X' is not one of CASCADE, SET NULL, SET DEFAULT, RESTRICT, NO ACTION."
        ));
        SchemaDefinitionRules::referenceAction('CASCADE ON UPDATE X');
    }

    public function testForeignKeyStatementUsesTheAction(): void
    {
        $schema = new QuotingSchema(null);
        $this->assertSame(
            'ALTER TABLE `b` ADD CONSTRAINT `fk` FOREIGN KEY (`a_id`) REFERENCES `a` (`id`) ON DELETE SET NULL',
            $schema->addForeignKey('fk', 'b', 'a_id', 'a', 'id', 'set null')
        );
        $this->expectException(BadRequestException::class);
        $schema->addForeignKey('fk', 'b', 'a_id', 'a', 'id', null, 'CASCADE, x');
    }

    public static function tableOptions(): array
    {
        return [
            ['ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci', true, true],
            ["ENGINE=InnoDB, COMMENT='Orders as placed, from the shop'", true, true],
            ['AUTO_INCREMENT=1000 ROW_FORMAT=COMPRESSED', true, true],
            ['CHARACTER SET = utf8mb4', true, true],
            ['WITH (fillfactor=70)', true, false],
            ['PARTITION BY HASH(id) PARTITIONS 4', true, false],
            ['TABLESPACE fast_disk', true, false],
            ['SELECT id, word FROM other_table', false, false],
            ['ENGINE=InnoDB AS SELECT 1', false, false],
            ['LIKE other_table', false, false],
            ["COMMENT=\"x'\" SELECT a FROM b WHERE c=\"'\"", false, false],
            ['ENGINE=InnoDB TABLE other_table', false, false],
            ['ENGINE=aria STATS_PERSISTENT=1, KEY_BLOCK_SIZE=8', true, true],
            ["ENGINE='MyISAM' DEFAULT CHARACTER SET=latin1", true, true],
            ["ENGINE=FEDERATED CONNECTION='server1/t'", true, false],
            ["DATA DIRECTORY='/var/data'", true, false],
            ["INDEX DIRECTORY='/var/data'", true, false],
            ["ENGINE=CONNECT TABLE_TYPE=MYSQL TABNAME='t'", true, false],
            ["ENGINE=InnoDBCONNECTION='x'", true, false],
            ["COMMENT='a' ENGINE=MERGE", true, false],
            ["COMMENT='ENGINE=InnoDB'", true, true],
            ['', true, false],
        ];
    }

    #[DataProvider('tableOptions')]
    public function testTableOptions(string $options, bool $everyone, bool $plain): void
    {
        $this->assertSame($everyone, $this->passes(fn () => Schema::assertSafeTableOptions($options)));
        $this->assertSame($plain, $this->passes(fn () => SchemaDefinitionRules::checkPlainTableOptions($options)));
    }

    public static function plainTypes(): array
    {
        return [
            ['string', true],
            ['varchar(255)', true],
            ['decimal(10, 2)', true],
            ['double precision', true],
            ['timestamp(6) with time zone', true],
            ['int(10) unsigned', true],
            ["enum('a','b''c')", true],
            ['nvarchar(max)', true],
            ['integer[]', true],
            ['interval day(2) to second(6)', true],
            ['int AS (id * 2)', false],
            ['int, extra int', false],
            ["varchar(10) COMMENT 'x'", false],
            ['int) SELECT 1 FROM t', false],
            ['int -- note', false],
            ['int AS (1)', false],
            ['int generated always as (1) stored', false],
            ['int references other (1)', false],
            ["enum('as','on')", true],
            ['int unsigned', true],
        ];
    }

    #[DataProvider('plainTypes')]
    public function testPlainTypes(string $type, bool $expected): void
    {
        $this->assertSame($expected, SchemaDefinitionRules::isPlainType($type));
    }

    public static function defaults(): array
    {
        return [
            // value, as expression, accepted
            ['CURRENT_TIMESTAMP', true, true],
            ['CURRENT_TIMESTAMP on update CURRENT_TIMESTAMP', true, true],
            ['current_timestamp(6) ON UPDATE current_timestamp(6)', true, true],
            ['(now())', true, true],
            ['gen_random_uuid()', true, true],
            ['42', true, true],
            ["'pending'", true, true],
            ['(1+1)', true, false],
            ['version()', true, false],
            ["concat('a', 'b')", true, false],
            ['pending', false, true],
            ['12.5', false, true],
            ['NOW()', false, true],
            ['O\'Brien', false, false],
            ['a; b', false, false],
            ["pg_read_file('x')", false, false],
        ];
    }

    #[DataProvider('defaults')]
    public function testDefaults(string $value, bool $expression, bool $expected): void
    {
        $this->assertSame(
            $expected,
            $expression ? SchemaDefinitionRules::isDefaultFunction($value) : SchemaDefinitionRules::isPlainDefault($value)
        );
    }

    public static function fieldDefinitions(): array
    {
        return [
            'simple type' => [['name' => 'f', 'type' => 'string', 'length' => 40, 'default' => 'x'], true],
            'type with size' => [['name' => 'f', 'type' => 'decimal(10,2)', 'scale' => '2'], true],
            'db_type only' => [['name' => 'f', 'db_type' => 'varchar(30)'], true],
            'timestamp default' => [['name' => 'f', 'type' => 'timestamp', 'default' => ['expression' => 'CURRENT_TIMESTAMP']], true],
            'numeric default' => [['name' => 'f', 'type' => 'integer', 'default' => 5], true],
            'empty db_function' => [['name' => 'f', 'type' => 'string', 'db_function' => null], true],
            'sql definition' => [['name' => 'f', 'sql' => 'int NULL'], false],
            'type clause' => [['name' => 'f', 'type' => 'int AS (id * 2)'], false],
            'type ignored when sql is empty' => [['name' => 'f', 'sql' => '', 'type' => 'string'], true],
            'db_type clause' => [['name' => 'f', 'db_type' => 'int AS (id + 1)'], false],
            'type_extras' => [['name' => 'f', 'type' => 'varchar', 'type_extras' => '(10) NULL, x int'], false],
            'type_extras size' => [['name' => 'f', 'type' => 'varchar', 'type_extras' => '(10)'], true],
            'length text' => [['name' => 'f', 'type' => 'varchar', 'length' => '1) NULL, x int'], false],
            'length max' => [['name' => 'f', 'type' => 'nvarchar', 'length' => 'max'], true],
            'default expression' => [['name' => 'f', 'type' => 'integer', 'default' => ['expression' => '(1+1)']], false],
            'default with parentheses' => [['name' => 'f', 'type' => 'string', 'default' => "x' || version() || '"], false],
            'db_function' => [['name' => 'f', 'type' => 'string', 'db_function' => [['use' => ['SELECT'], 'function' => 'UPPER({value})']]], false],
            'db_type text with a type' => [['name' => 'f', 'type' => 'integer', 'db_type' => 'int AS (id + 1)'], false],
            'db_type expression with a type' => [['name' => 'f', 'type' => 'integer', 'db_type' => ['expression' => 'int']], false],
            'db_type expression' => [['name' => 'f', 'db_type' => ['expression' => 'int']], false],
            'type expression' => [['name' => 'f', 'type' => ['expression' => 'int']], false],
            'type and db_type' => [['name' => 'f', 'type' => 'string', 'db_type' => 'varchar(40)'], true],
        ];
    }

    #[DataProvider('fieldDefinitions')]
    public function testFieldSqlText(array $field, bool $expected): void
    {
        $this->assertSame($expected, $this->passes(fn () => SchemaDefinitionRules::checkFieldSqlText($field)));
    }

    public function testUnchangedValuesOfAnExistingColumnAreAccepted(): void
    {
        $function = [['use' => ['SELECT'], 'function' => 'UPPER({value})']];
        $old = new ColumnSchema([
            'name'         => 'f',
            'type'         => 'string',
            'dbType'       => 'USER-DEFINED',
            'defaultValue' => "nextval('f_seq'::regclass)",
            'dbFunction'   => $function,
        ]);
        SchemaDefinitionRules::checkFieldSqlText([
            'name'        => 'f',
            'db_type'     => 'USER-DEFINED',
            'default'     => "nextval('f_seq'::regclass)",
            'db_function' => $function,
        ], $old);
        $this->addToAssertionCount(1);

        SchemaDefinitionRules::checkFieldSqlText(['name' => 'f', 'type' => 'string', 'db_type' => 'USER-DEFINED'], $old);
        $this->addToAssertionCount(1);

        $this->expectException(BadRequestException::class);
        SchemaDefinitionRules::checkFieldSqlText([
            'name'        => 'f',
            'type'        => 'string',
            'db_function' => [['use' => ['SELECT'], 'function' => 'LOWER({value})']],
        ], $old);
    }

    private function passes(callable $check): bool
    {
        try {
            $check();

            return true;
        } catch (BadRequestException $ex) {
            return false;
        }
    }
}

class QuotingSchema extends Schema
{
    const LEFT_QUOTE_CHARACTER = '`';
    const RIGHT_QUOTE_CHARACTER = '`';
}
