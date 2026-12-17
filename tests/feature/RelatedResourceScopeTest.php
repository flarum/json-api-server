<?php

namespace Tobyz\Tests\JsonApiServer\feature;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\DataProvider;
use Tobyz\JsonApiServer\Context;
use Tobyz\JsonApiServer\Endpoint\Index;
use Tobyz\JsonApiServer\JsonApi;
use Tobyz\JsonApiServer\Laravel\EloquentCollection;
use Tobyz\JsonApiServer\Laravel\EloquentResource;
use Tobyz\JsonApiServer\Laravel\Field\ToMany;
use Tobyz\JsonApiServer\Laravel\Field\ToOne;
use Tobyz\JsonApiServer\Laravel\Filter\WhereDoesntHave;
use Tobyz\JsonApiServer\Laravel\Filter\WhereHas;
use Tobyz\Tests\JsonApiServer\AbstractTestCase;

class RelatedResourceScopeTest extends AbstractTestCase
{
    private Capsule $db;

    protected function setUp(): void
    {
        $this->db = new Capsule();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->bootEloquent();

        $connection = $this->db->getConnection();
        $schema = $connection->getSchemaBuilder();

        $schema->create('logs', function (Blueprint $table) {
            $table->increments('id');
            $table->string('subject_type');
            $table->unsignedInteger('subject_id');
        });
        $schema->create('posts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('log_id');
            $table->boolean('is_private');
            $table->boolean('is_pinned');
        });
        $schema->create('comments', function (Blueprint $table) {
            $table->increments('id');
            $table->boolean('is_spam');
        });

        $connection
            ->table('posts')
            ->insert([
                ['id' => 1, 'log_id' => 1, 'is_private' => false, 'is_pinned' => false],
                ['id' => 2, 'log_id' => 2, 'is_private' => true, 'is_pinned' => false],
                ['id' => 3, 'log_id' => 1, 'is_private' => false, 'is_pinned' => true],
            ]);
        $connection
            ->table('comments')
            ->insert([['id' => 1, 'is_spam' => false], ['id' => 2, 'is_spam' => true]]);
        $connection
            ->table('logs')
            ->insert([
                ['id' => 1, 'subject_type' => ScopedPost::class, 'subject_id' => 1],
                ['id' => 2, 'subject_type' => ScopedPost::class, 'subject_id' => 2],
                ['id' => 3, 'subject_type' => ScopedComment::class, 'subject_id' => 1],
                ['id' => 4, 'subject_type' => ScopedComment::class, 'subject_id' => 2],
            ]);
    }

    protected function tearDown(): void
    {
        $this->db->getDatabaseManager()->disconnect();
        Model::unsetConnectionResolver();
    }

    public static function collections(): array
    {
        return [
            'resource types' => [['comments', 'posts']],
            'named collection' => ['activity'],
        ];
    }

    #[DataProvider('collections')]
    public function test_polymorphic_to_one_applies_the_scope_of_each_resource(
        string|array $collection,
    ) {
        $document = $this->get(
            '/logs?include=subject',
            ToOne::make('subject')->collection($collection)->includable(),
        );

        $this->assertSame(
            [['posts', '1'], null, ['comments', '1'], null],
            array_map(
                fn($log) => ($data = $log['relationships']['subject']['data'])
                    ? [$data['type'], $data['id']]
                    : null,
                $document['data'],
            ),
        );
        $this->assertSame(
            [['posts', '1'], ['comments', '1']],
            array_map(fn($resource) => [$resource['type'], $resource['id']], $document['included']),
        );
    }

    #[DataProvider('collections')]
    public function test_to_many_applies_the_scope_of_the_related_model(string|array $collection)
    {
        $document = $this->get(
            '/logs?include=posts',
            ToMany::make('posts')->collection($collection)->includable(),
        );

        $this->assertSame(['1', '3'], array_column($document['included'], 'id'));
    }

    #[DataProvider('collections')]
    public function test_to_many_applies_the_relationship_scope(string|array $collection)
    {
        $document = $this->get(
            '/logs?include=posts',
            ToMany::make('posts')
                ->collection($collection)
                ->scope(fn($query) => $query->where('is_pinned', true))
                ->includable(),
        );

        $this->assertSame(['3'], array_column($document['included'], 'id'));
    }

    public static function singleCollections(): array
    {
        return ['resource type' => ['posts'], 'named collection' => ['activity']];
    }

    #[DataProvider('singleCollections')]
    public function test_where_has_filter_applies_the_scope_of_the_related_model(string $collection)
    {
        $document = $this->get(
            '/logs?filter[posts]=1,2',
            ToMany::make('posts')->collection($collection),
        );

        $this->assertSame(['1'], array_column($document['data'], 'id'));
    }

    #[DataProvider('singleCollections')]
    public function test_where_doesnt_have_filter_applies_the_scope_of_the_related_model(
        string $collection,
    ) {
        $document = $this->get(
            '/logs?filter[notPosts]=2',
            ToMany::make('posts')->collection($collection),
        );

        $this->assertSame(['1', '2', '3', '4'], array_column($document['data'], 'id'));
    }

    public function test_where_has_filter_on_polymorphic_relationship_applies_each_scope()
    {
        $this->db
            ->getConnection()
            ->table('logs')
            ->insert([['id' => 5, 'subject_type' => ScopedLog::class, 'subject_id' => 1]]);

        $document = $this->get(
            '/logs?filter[subject]=1,2',
            ToOne::make('subject')->collection('activity'),
        );

        $this->assertSame(['1', '3'], array_column($document['data'], 'id'));
    }

    #[DataProvider('collections')]
    public function test_scope_applies_to_models_extending_the_resource_model(
        string|array $collection,
    ) {
        $this->db
            ->getConnection()
            ->table('logs')
            ->where('subject_type', ScopedPost::class)
            ->update(['subject_type' => ExtendedScopedPost::class]);

        $document = $this->get(
            '/logs?include=subject',
            ToOne::make('subject')->collection($collection)->includable(),
        );

        $this->assertSame(
            [['posts', '1'], ['comments', '1']],
            array_map(fn($resource) => [$resource['type'], $resource['id']], $document['included']),
        );

        $document = $this->get(
            '/logs?include=extendedPosts',
            ToMany::make('extendedPosts')->collection($collection)->includable(),
        );

        $this->assertSame(['1', '3'], array_column($document['included'], 'id'));
    }

    #[DataProvider('collections')]
    public function test_polymorphic_to_one_applies_the_relationship_scope_to_every_type(
        string|array $collection,
    ) {
        $document = $this->get(
            '/logs?include=subject',
            ToOne::make('subject')
                ->collection($collection)
                ->scope(fn($query) => $query->where('id', '>', 1))
                ->includable(),
        );

        $this->assertArrayNotHasKey('included', array_filter($document));
    }

    #[DataProvider('collections')]
    public function test_polymorphic_to_one_keeps_the_constraints_of_the_model(
        string|array $collection,
    ) {
        $document = $this->get(
            '/logs?include=pinnedSubject',
            ToOne::make('pinnedSubject')->collection($collection)->includable(),
        );

        $this->assertSame(['comments'], array_column($document['included'], 'type'));
    }

    public function test_where_doesnt_have_filter_excludes_visible_related_models()
    {
        $document = $this->get(
            '/logs?filter[notPosts]=1',
            ToMany::make('posts')->collection('activity'),
        );

        $this->assertSame(['2', '3', '4'], array_column($document['data'], 'id'));
    }

    public function test_relationship_scope_cannot_bypass_the_resource_scope()
    {
        $scope = fn($query) => $query->where('id', 2)->orWhere('id', 1);

        $document = $this->get(
            '/logs?include=subject',
            ToOne::make('subject')->collection('activity')->scope($scope)->includable(),
        );

        $this->assertSame(
            [['posts', '1'], ['comments', '1']],
            array_map(fn($resource) => [$resource['type'], $resource['id']], $document['included']),
        );

        $document = $this->get(
            '/logs?include=posts',
            ToMany::make('posts')->collection('activity')->scope($scope)->includable(),
        );

        $this->assertSame(['1'], array_column($document['included'], 'id'));
    }

    public function test_scope_is_taken_from_the_resource_that_represents_the_model()
    {
        $document = $this->get(
            '/logs?include=extendedPosts',
            ToMany::make('extendedPosts')
                ->collection(['posts', 'extendedPosts'])
                ->includable(),
        );

        $this->assertSame(
            [['posts', '1'], ['posts', '3']],
            array_map(fn($resource) => [$resource['type'], $resource['id']], $document['included']),
        );
    }

    public function test_models_without_a_matching_resource_are_not_loaded()
    {
        $document = $this->get(
            '/logs?include=subject',
            ToOne::make('subject')->collection('posts')->includable(),
        );

        $this->assertSame(
            [['posts', '1']],
            array_map(fn($resource) => [$resource['type'], $resource['id']], $document['included']),
        );
    }

    public function test_unregistered_types_are_ignored_when_there_is_nothing_to_load()
    {
        $this->db->getConnection()->table('posts')->delete();

        $document = $this->get(
            '/logs',
            ToMany::make('posts')->collection('unregistered')->withLinkage(),
        );

        $this->assertSame([], $document['data'][0]['relationships']['posts']['data']);
    }

    private function get(string $uri, ToOne|ToMany $field): array
    {
        $api = new JsonApi();

        $api->resource(
            new ScopedResource(
                'logs',
                ScopedLog::class,
                fields: [$field],
                filters: [
                    WhereHas::make('posts'),
                    WhereHas::make('subject'),
                    WhereDoesntHave::make('notPosts')->field('posts'),
                ],
            ),
        );
        $api->resource(new ScopedResource('comments', ScopedComment::class, hidden: 'is_spam'));
        $api->resource(new ScopedResource('extendedPosts', ExtendedScopedPost::class));
        $api->resource(new ScopedResource('posts', ScopedPost::class, hidden: 'is_private'));

        $api->collection(
            new class extends EloquentCollection {
                public function name(): string
                {
                    return 'activity';
                }

                public function resources(): array
                {
                    return ['comments', 'posts'];
                }
            },
        );

        $response = $api->handle($this->buildRequest('GET', $uri));

        return json_decode($response->getBody(), true);
    }
}

class ScopedResource extends EloquentResource
{
    public function __construct(
        private string $type,
        private string $model,
        private array $fields = [],
        private array $filters = [],
        private ?string $hidden = null,
    ) {}

    public function type(): string
    {
        return $this->type;
    }

    public function newModel(Context $context): object
    {
        return new $this->model();
    }

    public function endpoints(): array
    {
        return [Index::make()];
    }

    public function fields(): array
    {
        return $this->fields;
    }

    public function filters(): array
    {
        return $this->filters;
    }

    public function scope(Builder $query, Context $context): void
    {
        if ($this->hidden) {
            $query->where($this->hidden, false);
        }
    }
}

class ScopedLog extends Model
{
    protected $table = 'logs';

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function pinnedSubject(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'subject_type', 'subject_id')->constrain([
            ScopedPost::class => fn($query) => $query->where('is_pinned', true),
        ]);
    }

    public function extendedPosts(): HasMany
    {
        return $this->hasMany(ExtendedScopedPost::class, 'log_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(ScopedPost::class, 'log_id');
    }
}

class ScopedPost extends Model
{
    protected $table = 'posts';
}

class ExtendedScopedPost extends ScopedPost {}

class ScopedComment extends Model
{
    protected $table = 'comments';
}
