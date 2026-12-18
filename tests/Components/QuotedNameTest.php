<?php

namespace DreamFactory\Core\Database\Tests\Components;

use DreamFactory\Core\Database\Components\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DoubleQuoteNameSchema extends Schema
{
    const LEFT_QUOTE_CHARACTER = '"';
    const RIGHT_QUOTE_CHARACTER = '"';
}

class BacktickNameSchema extends Schema
{
    const LEFT_QUOTE_CHARACTER = '`';
    const RIGHT_QUOTE_CHARACTER = '`';
}

class BracketNameSchema extends Schema
{
    const LEFT_QUOTE_CHARACTER = '[';
    const RIGHT_QUOTE_CHARACTER = ']';
}

/**
 * Table and column names quoted by Schema: each closing quote character in a name is doubled, for every
 * dialect's quote characters, and names without one are quoted as written.
 */
class QuotedNameTest extends TestCase
{
    private function schema(string $class): Schema
    {
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    public static function names(): array
    {
        return [
            'double quote, plain'          => [DoubleQuoteNameSchema::class, 'orders', '"orders"'],
            'double quote, embedded'       => [DoubleQuoteNameSchema::class, 'a"b', '"a""b"'],
            'double quote, edges'          => [DoubleQuoteNameSchema::class, '"ab"', '"""ab"""'],
            'backtick, plain'              => [BacktickNameSchema::class, 'order items', '`order items`'],
            'backtick, embedded'           => [BacktickNameSchema::class, 'a`b', '`a``b`'],
            'brackets, plain'              => [BracketNameSchema::class, 'Order Items', '[Order Items]'],
            'brackets, closing bracket'    => [BracketNameSchema::class, 'a]b', '[a]]b]'],
            'brackets, opening bracket'    => [BracketNameSchema::class, 'a[b', '[a[b]'],
            'no quote characters'          => [Schema::class, 'a"b', 'a"b'],
        ];
    }

    #[DataProvider('names')]
    public function testSimpleNames(string $class, string $name, string $quoted): void
    {
        $schema = $this->schema($class);

        $this->assertSame($quoted, $schema->quoteSimpleTableName($name));
        $this->assertSame($quoted, $schema->quoteSimpleColumnName($name));
    }

    public function testQualifiedNamesQuoteEachPart(): void
    {
        $schema = $this->schema(DoubleQuoteNameSchema::class);

        $this->assertSame('"sales"."order""items"', $schema->quoteTableName('sales.order"items'));
        $this->assertSame('"t"."c""1"', $schema->quoteColumnName('t.c"1'));
        $this->assertSame('"t".*', $schema->quoteColumnName('t.*'));

        $mysql = $this->schema(BacktickNameSchema::class);
        $this->assertSame('`db`.`a``b`', $mysql->quoteTableName('db.a`b'));

        $sqlsrv = $this->schema(BracketNameSchema::class);
        $this->assertSame('[dbo].[a]]b]', $sqlsrv->quoteTableName('dbo.a]b'));
    }
}
