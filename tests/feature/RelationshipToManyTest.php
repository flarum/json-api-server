<?php

namespace Tobyz\Tests\JsonApiServer\feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tobyz\JsonApiServer\Endpoint\Create;
use Tobyz\JsonApiServer\Endpoint\Show;
use Tobyz\JsonApiServer\Exception\BadRequestException;
use Tobyz\JsonApiServer\JsonApi;
use Tobyz\JsonApiServer\Schema\Field\ToMany;
use Tobyz\Tests\JsonApiServer\AbstractTestCase;
use Tobyz\Tests\JsonApiServer\MockResource;

class RelationshipToManyTest extends AbstractTestCase
{
    private JsonApi $api;

    public function setUp(): void
    {
        $this->api = new JsonApi();
    }

    public function test_to_many_with_linkage()
    {
        $this->api->resource(
            new MockResource(
                'users',
                models: [
                    ($user1 = (object) ['id' => '1']),
                    ($user2 = (object) ['id' => '2']),
                    (object) ['id' => '3', 'friends' => [$user1, $user2]],
                ],
                endpoints: [Show::make()],
                fields: [
                    ToMany::make('friends')
                        ->withLinkage()
                        ->type('users'),
                ],
            ),
        );

        $response = $this->api->handle($this->buildRequest('GET', '/users/3'));

        $this->assertJsonApiDocumentSubset(
            [
                'data' => [
                    'type' => 'users',
                    'id' => '3',
                    'relationships' => [
                        'friends' => [
                            'data' => [
                                ['type' => 'users', 'id' => '1'],
                                ['type' => 'users', 'id' => '2'],
                            ],
                        ],
                    ],
                ],
            ],
            $response->getBody(),
        );
    }

    public function test_empty_to_many_with_linkage()
    {
        $this->api->resource(
            new MockResource(
                'users',
                models: [(object) ['id' => '3', 'friends' => []]],
                endpoints: [Show::make()],
                fields: [
                    ToMany::make('friends')
                        ->withLinkage()
                        ->type('users'),
                ],
            ),
        );

        $response = $this->api->handle($this->buildRequest('GET', '/users/3'));

        $this->assertJsonApiDocumentSubset(
            [
                'data' => [
                    'type' => 'users',
                    'id' => '3',
                    'relationships' => [
                        'friends' => ['data' => []],
                    ],
                ],
            ],
            $response->getBody(),
        );
    }

    public function test_to_many_without_linkage()
    {
        $this->api->resource(
            new MockResource(
                'users',
                models: [
                    ($user1 = (object) ['id' => '1']),
                    ($user2 = (object) ['id' => '2']),
                    (object) ['id' => '3', 'friends' => [$user1, $user2]],
                ],
                endpoints: [Show::make()],
                fields: [ToMany::make('friends')->type('users')],
            ),
        );

        $response = $this->api->handle($this->buildRequest('GET', '/users/3'));
        $document = json_decode($response->getBody(), true);

        $this->assertArrayNotHasKey('friends', $document['data']['relationships'] ?? []);
    }

    public function test_to_many_not_includable()
    {
        $this->api->resource(
            new MockResource(
                'users',
                models: [(object) ['id' => '1']],
                endpoints: [Show::make()],
                fields: [ToMany::make('friends')->type('users')],
            ),
        );

        $this->expectException(BadRequestException::class);

        $this->api->handle($this->buildRequest('GET', '/users/1?include=friend'));
    }

    public function test_to_many_included()
    {
        $this->api->resource(
            new MockResource(
                'users',
                models: [
                    ($user1 = (object) ['id' => '1']),
                    ($user2 = (object) ['id' => '2']),
                    (object) ['id' => '3', 'friends' => [$user1, $user2]],
                ],
                endpoints: [Show::make()],
                fields: [
                    ToMany::make('friends')
                        ->type('users')
                        ->includable(),
                ],
            ),
        );

        $response = $this->api->handle($this->buildRequest('GET', '/users/3?include=friends'));

        $this->assertJsonApiDocumentSubset(
            [
                'data' => [
                    'type' => 'users',
                    'id' => '3',
                    'relationships' => [
                        'friends' => [
                            'data' => [
                                ['type' => 'users', 'id' => '1'],
                                ['type' => 'users', 'id' => '2'],
                            ],
                        ],
                    ],
                ],
                'included' => [['type' => 'users', 'id' => '1'], ['type' => 'users', 'id' => '2']],
            ],
            $response->getBody(),
        );
    }

    public function test_to_many_create_and_include()
    {
        $this->api->resource(
            new MockResource(
                'users',
                models: [(object) ['id' => '1'], (object) ['id' => '2']],
                endpoints: [Create::make()],
                fields: [
                    ToMany::make('friends')
                        ->type('users')
                        ->writable()
                        ->includable(),
                ],
            ),
        );

        $response = $this->api->handle(
            $this->buildRequest('POST', '/users?include=friends')->withParsedBody([
                'data' => [
                    'type' => 'users',
                    'relationships' => [
                        'friends' => [
                            'data' => [
                                ['type' => 'users', 'id' => '1'],
                                ['type' => 'users', 'id' => '2'],
                            ],
                        ],
                    ],
                ],
            ]),
        );

        $this->assertEquals(201, $response->getStatusCode());
        $this->assertJsonApiDocumentSubset(
            [
                'data' => [
                    'type' => 'users',
                    'relationships' => [
                        'friends' => [
                            'data' => [
                                ['type' => 'users', 'id' => '1'],
                                ['type' => 'users', 'id' => '2'],
                            ],
                        ],
                    ],
                ],
                'included' => [['type' => 'users', 'id' => '1'], ['type' => 'users', 'id' => '2']],
            ],
            $response->getBody(),
        );
    }

    public function test_to_many_create_invalid_type()
    {
        $this->api->resource(
            new MockResource(
                'users',
                endpoints: [Create::make()],
                fields: [
                    ToMany::make('friends')
                        ->type('users')
                        ->writable(),
                ],
            ),
        );

        $this->expectException(BadRequestException::class);

        $this->api->handle(
            $this->buildRequest('POST', '/users')->withParsedBody([
                'data' => [
                    'type' => 'users',
                    'relationships' => [
                        'friends' => [
                            'data' => [['type' => 'test', 'id' => '1']],
                        ],
                    ],
                ],
            ]),
        );
    }

    public function test_to_many_create_polymorphic()
    {
        $this->api->resource(new MockResource('animals', models: [(object) ['id' => '1']]));

        $this->api->resource(
            new MockResource(
                'users',
                models: [(object) ['id' => '1']],
                endpoints: [Create::make()],
                fields: [
                    ToMany::make('friends')
                        ->type(['users', 'animals'])
                        ->writable(),
                ],
            ),
        );

        $response = $this->api->handle(
            $this->buildRequest('POST', '/users')->withParsedBody([
                'data' => [
                    'type' => 'users',
                    'relationships' => [
                        'friends' => ['data' => [['type' => 'animals', 'id' => '1']]],
                    ],
                ],
            ]),
        );

        $this->assertEquals(201, $response->getStatusCode());
    }

    public static function malformedDataProvider(): array
    {
        $valid = ['type' => 'users', 'id' => '1'];

        return [
            'data is a string' => ['x', '/data'],
            'data is an integer' => [1, '/data'],
            'data is false' => [false, '/data'],
            'data is a single identifier' => [$valid, '/data'],
            'identifier is a string' => [['1'], '/data/0'],
            'identifier is an integer' => [[1], '/data/0'],
            'identifier is null' => [[null], '/data/0'],
            'second identifier is a string' => [[$valid, '1'], '/data/1'],
            'id is a list' => [[['type' => 'users', 'id' => ['1']]], '/data/0/id'],
            'id is an empty list' => [[['type' => 'users', 'id' => []]], '/data/0/id'],
            'id is an object' => [[['type' => 'users', 'id' => ['a' => 1]]], '/data/0/id'],
            'second id is a list' => [[$valid, ['type' => 'users', 'id' => ['1']]], '/data/1/id'],
            'type is a list' => [[['type' => ['users'], 'id' => '1']], '/data/0/type'],
            'type is a boolean' => [[['type' => true, 'id' => '1']], '/data/0/type'],
            'type is missing' => [[['id' => '1']], '/data/0'],
            'id is missing' => [[['type' => 'users']], '/data/0'],
        ];
    }

    #[DataProvider('malformedDataProvider')]
    public function test_to_many_create_malformed_data(mixed $data, string $pointer)
    {
        try {
            $this->createUserWithFriends($data);
        } catch (BadRequestException $e) {
            $this->assertEquals(
                "/data/relationships/friends$pointer",
                $e->getJsonApiErrors()[0]['source']['pointer'] ?? null,
            );

            return;
        }

        $this->fail('Expected a BadRequestException');
    }

    public static function acceptedDataProvider(): array
    {
        return [
            'null' => [null, []],
            'empty list' => [[], []],
            'string id' => [[['type' => 'users', 'id' => '1']], ['1']],
            'integer id' => [[['type' => 'users', 'id' => 1]], ['1']],
        ];
    }

    #[DataProvider('acceptedDataProvider')]
    public function test_to_many_create_accepted_data(mixed $data, array $ids)
    {
        $this->assertSame($ids, array_column($this->createUserWithFriends($data)->friends, 'id'));
    }

    private function createUserWithFriends(mixed $data): object
    {
        $this->api->resource(
            $resource = new MockResource(
                'users',
                models: [(object) ['id' => '1']],
                endpoints: [Create::make()],
                fields: [
                    ToMany::make('friends')
                        ->type('users')
                        ->writable(),
                ],
            ),
        );

        $this->api->handle(
            $this->buildRequest('POST', '/users')->withParsedBody([
                'data' => [
                    'type' => 'users',
                    'relationships' => ['friends' => ['data' => $data]],
                ],
            ]),
        );

        return $resource->models[1];
    }
}
