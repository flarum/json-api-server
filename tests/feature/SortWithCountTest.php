<?php

namespace Tobyz\Tests\JsonApiServer\feature;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\DataProvider;
use Tobyz\JsonApiServer\Context;
use Tobyz\JsonApiServer\Endpoint\Index;
use Tobyz\JsonApiServer\JsonApi;
use Tobyz\JsonApiServer\Laravel\EloquentResource;
use Tobyz\JsonApiServer\Laravel\Sort\SortWithCount;
use Tobyz\JsonApiServer\Schema\Field\Attribute;
use Tobyz\Tests\JsonApiServer\AbstractTestCase;

class SortWithCountTest extends AbstractTestCase
{
    private Capsule $db;

    protected function setUp(): void
    {
        $this->db = new Capsule();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->bootEloquent();

        $schema = $this->db->getConnection()->getSchemaBuilder();
        $schema->create('posts', fn(Blueprint $table) => $table->increments('id'));
        $schema->create('comments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('post_id');
            $table->boolean('approved');
        });

        $this->db
            ->getConnection()
            ->table('posts')
            ->insert([['id' => 1], ['id' => 2], ['id' => 3]]);
        $this->db
            ->getConnection()
            ->table('comments')
            ->insert([
                ['post_id' => 1, 'approved' => true],
                ['post_id' => 1, 'approved' => true],
                ['post_id' => 3, 'approved' => true],
                ['post_id' => 3, 'approved' => false],
                ['post_id' => 3, 'approved' => false],
            ]);
    }

    protected function tearDown(): void
    {
        $this->db->getDatabaseManager()->disconnect();
        Model::unsetConnectionResolver();
    }

    public static function sorts(): array
    {
        $approved = fn($query) => $query->where('approved', true);

        return [
            'without scope' => [
                SortWithCount::make('comments'),
                'comments',
                'comments_count',
                [2 => 0, 1 => 2, 3 => 3],
            ],
            'without scope, descending' => [
                SortWithCount::make('comments'),
                '-comments',
                'comments_count',
                [3 => 3, 1 => 2, 2 => 0],
            ],
            'without scope, custom relationship and alias' => [
                SortWithCount::make('popularity')
                    ->relationship('comments')
                    ->countAs('total'),
                '-popularity',
                'total',
                [3 => 3, 1 => 2, 2 => 0],
            ],
            'with scope' => [
                SortWithCount::make('comments')->scope($approved),
                '-comments',
                'comments_count',
                [1 => 2, 3 => 1, 2 => 0],
            ],
        ];
    }

    #[DataProvider('sorts')]
    public function test_sorts_by_relationship_count(
        SortWithCount $sort,
        string $parameter,
        string $countColumn,
        array $expected,
    ) {
        $api = new JsonApi();
        $api->resource(
            new class ($sort, $countColumn) extends EloquentResource {
                public function __construct(
                    private SortWithCount $sort,
                    private string $countColumn,
                ) {
                }

                public function type(): string
                {
                    return 'posts';
                }

                public function newModel(Context $context): object
                {
                    return new SortWithCountPost();
                }

                public function endpoints(): array
                {
                    return [Index::make()];
                }

                public function fields(): array
                {
                    return [Attribute::make('count')->property($this->countColumn)];
                }

                public function sorts(): array
                {
                    return [$this->sort];
                }
            },
        );

        $response = $api->handle($this->buildRequest('GET', "/posts?sort=$parameter"));

        $document = json_decode($response->getBody(), true);

        $this->assertSame(
            $expected,
            array_column(
                array_map(
                    fn($post) => [$post['id'], $post['attributes']['count']],
                    $document['data'],
                ),
                1,
                0,
            ),
        );
    }
}

class SortWithCountPost extends Model
{
    protected $table = 'posts';

    public function comments(): HasMany
    {
        return $this->hasMany(SortWithCountComment::class, 'post_id');
    }
}

class SortWithCountComment extends Model
{
    protected $table = 'comments';
}
