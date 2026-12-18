<?php

namespace DreamFactory\Core\Database\Tests\Security;

use DreamFactory\Core\Database\Resources\BaseDbTableResource;
use DreamFactory\Core\Database\Schema\RelationSchema;
use DreamFactory\Core\Database\Schema\TableSchema;
use DreamFactory\Core\Enums\ApiOptions;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Exceptions\BadRequestException;
use PHPUnit\Framework\TestCase;

/**
 * Security: relationship-handling code in BaseDbTableResource interpolates
 * primary-key values directly into ApiOptions::FILTER strings. Until those
 * filters are parameterized end-to-end, the package must validate PK values
 * before interpolation.
 *
 * The April 2026 audit (df-database F-02) found 6 inconsistent sites:
 *
 *     "$pkFieldAlias = $filterVal"               // line ~2365
 *     $refFieldAlias . ' = ' . $parent_id        // line ~2460
 *     $pkFieldAlias . ' = ' . $id                // line ~2512
 *     $pkFieldAlias . ' IN (' . implode(',', $checkIds) . ')'   // line ~2641
 *
 * Some wrap strings in single quotes, others don't, none escape interior
 * single quotes. After the fix, BaseDbTableResource exposes a static helper
 * `formatPkFilterValue()` that validates+quotes a PK value safely, and the
 * 6 call sites delegate to it.
 */
class RelationshipFilterPkValidationTest extends TestCase
{
    private string $sourcePath;
    private string $contents;

    protected function setUp(): void
    {
        $this->sourcePath = __DIR__ . '/../../src/Resources/BaseDbTableResource.php';
        $this->assertFileExists($this->sourcePath);
        $this->contents = file_get_contents($this->sourcePath);
    }

    /**
     * @dataProvider validPkProvider
     */
    public function testFormatPkAcceptsLegitimateIds($input, string $expected): void
    {
        $this->assertSame(
            $expected,
            BaseDbTableResource::formatPkFilterValue($input)
        );
    }

    public static function validPkProvider(): array
    {
        return [
            'positive int'   => [42, '42'],
            'zero'           => [0, '0'],
            'negative int'   => [-7, '-7'],
            'float'          => [3.14, '3.14'],
            'numeric string' => ['1234', "'1234'"],
            'uuid-like'      => ['550e8400-e29b-41d4-a716-446655440000', "'550e8400-e29b-41d4-a716-446655440000'"],
            'slug'           => ['user_42', "'user_42'"],
            'alphanumeric'   => ['abc123', "'abc123'"],
        ];
    }

    /**
     * @dataProvider injectionPkProvider
     */
    public function testFormatPkRejectsInjectionPayloads($input): void
    {
        $this->expectException(BadRequestException::class);
        BaseDbTableResource::formatPkFilterValue($input);
    }

    public static function injectionPkProvider(): array
    {
        return [
            'single quote'           => ["1' OR '1'='1"],
            'closing paren OR'       => ["1) OR (1=1"],
            'comment terminator'     => ["1 -- "],
            'stacked statement'      => ["1; DROP TABLE users"],
            'union select'           => ["1 UNION SELECT password FROM user"],
            'whitespace AND'         => ['1 AND 1=1'],
            'newline'                => ["1\n2"],
            'null byte'              => ["1\x00"],
            'array'                  => [['evil']],
            'object'                 => [(object) ['x' => 1]],
        ];
    }

    public function testSingleUpsertIdPathAlsoUsesFormatter(): void
    {
        $start = strpos($this->contents, 'if (!empty($upsertMany))');
        $this->assertNotFalse($start, 'upsertMany branch must exist');
        $end = strpos($this->contents, "\n            if (!empty($insertMany))", $start);
        $body = substr($this->contents, $start, $end === false ? null : ($end - $start));

        $this->assertStringContainsString(
            'self::formatPkFilterValue($checkIds[0])',
            $body,
            'Single-ID upsert filter path must route values through formatPkFilterValue()'
        );
    }

    public function testJunctionFiltersQuoteAStringParentKey(): void
    {
        $resource = new JunctionRecordingTableResource();
        $resource->assign(['id' => 'post-5'], [['id' => 1, 'posts.id' => null], ['id' => 2]]);

        $this->assertSame(
            [
                [Verbs::GET, '_table/post_tags', "(post_id = 'post-5') AND (tag_id IS NOT NULL)"],
                [Verbs::POST, '_table/post_tags', null],
                [Verbs::DELETE, '_table/post_tags', "(tag_id IN (1)) AND (post_id = 'post-5')"],
            ],
            $resource->filters()
        );
        $this->assertSame([['tag_id' => 2, 'post_id' => 'post-5']], $resource->requests[1]['records']);
    }

    public function testJunctionFiltersKeepAnIntegerParentKeyUnquoted(): void
    {
        $resource = new JunctionRecordingTableResource();
        $resource->assign(['id' => 5], [['id' => 1, 'posts.id' => null]]);

        $this->assertSame(
            [
                [Verbs::GET, '_table/post_tags', '(post_id = 5) AND (tag_id IS NOT NULL)'],
                [Verbs::DELETE, '_table/post_tags', '(tag_id IN (1)) AND (post_id = 5)'],
            ],
            $resource->filters()
        );
    }

    public function testJunctionParentKeyOutsideTheAllowedCharactersIsRefusedBeforeAnyRequest(): void
    {
        $resource = new JunctionRecordingTableResource();
        try {
            $resource->assign(['id' => '5 (draft)'], [['id' => 1, 'posts.id' => null]]);
            $this->fail('Expected a 400 for the parent key');
        } catch (BadRequestException $ex) {
            $this->assertSame(400, $ex->getCode());
        }
        $this->assertSame([], $resource->requests);
    }

    public function testDeleteConditionValuesAreFormattedLikeKeys(): void
    {
        $resource = new JunctionRecordingTableResource();
        $resource->deleteLinks([3, 'tag-4'], ['post_id' => 'post-5']);
        $this->assertSame(
            [[Verbs::DELETE, '_table/post_tags', "(tag_id IN (3,'tag-4')) AND (post_id = 'post-5')"]],
            $resource->filters()
        );

        $this->expectException(BadRequestException::class);
        $resource->deleteLinks([3], ['post_id' => '5 (draft)']);
    }
}

/**
 * Table resource with a posts / tags / post_tags many-to-many relationship that records the related
 * requests it would make, so the filters built for the junction table can be checked.
 */
class JunctionRecordingTableResource extends BaseDbTableResource
{
    public array $requests = [];
    private array $schemas = [];
    private RelationSchema $relation;

    public function __construct()
    {
        $this->schemas['posts'] = new TableSchema([
            'name'        => 'posts',
            'primary_key' => ['id'],
            'field'       => [['name' => 'id', 'type' => 'id', 'auto_increment' => true]],
        ]);
        $this->schemas['tags'] = new TableSchema([
            'name'        => 'tags',
            'primary_key' => ['id'],
            'field'       => [['name' => 'id', 'type' => 'id', 'auto_increment' => true], ['name' => 'label']],
        ]);
        $this->schemas['post_tags'] = new TableSchema([
            'name'        => 'post_tags',
            'primary_key' => ['id'],
            'field'       => [
                ['name' => 'id', 'type' => 'id', 'auto_increment' => true],
                ['name' => 'post_id', 'type' => 'reference'],
                ['name' => 'tag_id', 'type' => 'reference'],
            ],
        ]);
        $this->relation = new RelationSchema([
            'type'                => RelationSchema::MANY_MANY,
            'field'               => ['id'],
            'ref_service_id'      => 1,
            'ref_table'           => 'tags',
            'ref_field'           => ['id'],
            'junction_service_id' => 1,
            'junction_table'      => 'post_tags',
            'junction_field'      => ['post_id'],
            'junction_ref_field'  => ['tag_id'],
        ]);
    }

    public function assign(array $post, array $tags): void
    {
        $this->assignManyToOneByJunction($this->schemas['posts'], $post, $this->relation, $tags);
    }

    public function deleteLinks(array $tagIds, array $condition): void
    {
        $junction = $this->schemas['post_tags'];
        $this->deleteForeignRecords('db', $junction, $junction->getColumn('tag_id'), $tagIds, $condition);
    }

    /** @return array<int, array{0: string, 1: string, 2: ?string}> */
    public function filters(): array
    {
        return array_map(
            static fn ($r) => [$r['verb'], $r['resource'], $r['params'][ApiOptions::FILTER] ?? null],
            $this->requests
        );
    }

    public function getServiceId()
    {
        return 1;
    }

    public function getServiceName()
    {
        return 'db';
    }

    protected function getTableSchema($service, $table)
    {
        return $this->schemas[$table];
    }

    protected function retrieveVirtualRecords($serviceName, $resource, $params = null)
    {
        $this->requests[] = ['verb' => Verbs::GET, 'resource' => $resource, 'params' => $params, 'records' => null];

        // tag 1 is linked to the post already
        return [['tag_id' => 1]];
    }

    protected function handleVirtualRecords($serviceName, $resource, $verb, $records = null, $params = null, $context = null)
    {
        $this->requests[] = ['verb' => $verb, 'resource' => $resource, 'params' => $params, 'records' => $records];

        return [];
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
