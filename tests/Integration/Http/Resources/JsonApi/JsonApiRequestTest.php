<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Http\Resources\JsonApi;

use Hypervel\Http\Resources\JsonApi\JsonApiRequest;
use Hypervel\Http\Resources\JsonApi\JsonApiResource;

use function http_build_query;

class JsonApiRequestTest extends TestCase
{
    public function testItCanResolveSparseFields(): void
    {
        $request = JsonApiRequest::create(uri: '/?' . http_build_query([
            'fields' => [
                'users' => 'name,email',
                'teams' => 'name',
            ],
        ]));

        $this->assertSame(['name', 'email'], $request->sparseFields('users'));
        $this->assertSame(['name'], $request->sparseFields('teams'));
        $this->assertSame([], $request->sparseFields('posts'));
    }

    public function testZeroIsAFieldAndRelationshipName(): void
    {
        $request = JsonApiRequest::create('/?fields[users]=0&include=0');
        $this->assertSame(['0'], $request->sparseFields('users'));
        $this->assertSame(['0'], $request->sparseIncluded());

        $request = JsonApiRequest::create('/?include=posts,posts.0');
        $this->assertSame([1 => '0'], $request->sparseIncluded('posts'));
    }

    public function testSelectionsFollowReplacedRequestInput(): void
    {
        $request = JsonApiRequest::create('/?fields[users]=name&include=posts');
        $this->assertSame(['name'], $request->sparseFields('users'));
        $this->assertSame(['posts'], $request->sparseIncluded());

        $copy = $request->duplicate(query: ['fields' => ['users' => 'email'], 'include' => 'teams']);
        $this->assertSame(['email'], $copy->sparseFields('users'));
        $this->assertSame(['teams'], $copy->sparseIncluded());

        $request->initialize(server: ['REQUEST_METHOD' => 'GET']);
        $this->assertFalse($request->hasSparseFieldset('users'));
        $this->assertSame([], $request->sparseIncluded());
    }

    public function testItCanResolveEmptySparseFields(): void
    {
        $request = JsonApiRequest::create(uri: '/');

        $this->assertSame([], $request->sparseFields('users'));
        $this->assertSame([], $request->sparseFields('teams'));
        $this->assertSame([], $request->sparseFields('posts'));
    }

    public function testItCanDetermineIfSparseFieldsetWasProvided(): void
    {
        $request = JsonApiRequest::create(uri: '/?' . http_build_query([
            'fields' => [
                'users' => '',
            ],
        ]));

        $this->assertTrue($request->hasSparseFieldset('users'));
        $this->assertFalse($request->hasSparseFieldset('posts'));
    }

    public function testItIgnoresNonStringSparseFields(): void
    {
        $request = JsonApiRequest::create(uri: '/?' . http_build_query([
            'fields' => [
                'users' => ['name', 'email'],
            ],
        ]));

        $this->assertSame([], $request->sparseFields('users'));
        $this->assertTrue($request->hasSparseFieldset('users'));
    }

    public function testItCanResolveSparseIncluded(): void
    {
        $request = JsonApiRequest::create(uri: '/?' . http_build_query([
            'include' => 'teams,posts.author,posts.comments,profile.user.profile',
        ]));

        $this->assertSame(['teams', 'posts', 'profile'], $request->sparseIncluded());
        $this->assertSame([], $request->sparseIncluded('teams'));
        $this->assertSame(['author', 'comments'], $request->sparseIncluded('posts'));
        $this->assertSame(['user.profile'], $request->sparseIncluded('profile'));
    }

    public function testItCanResolveSparseIncludedWithMaxRelationshipNesting(): void
    {
        JsonApiResource::maxRelationshipDepth(2);

        $request = JsonApiRequest::create(uri: '/?' . http_build_query([
            'include' => 'teams,posts.author,posts.comments,profile.user.profile',
        ]));

        $this->assertSame(['teams', 'posts', 'profile'], $request->sparseIncluded());
        $this->assertSame([], $request->sparseIncluded('teams'));
        $this->assertSame(['author', 'comments'], $request->sparseIncluded('posts'));
        $this->assertSame(['user'], $request->sparseIncluded('profile'));
    }

    public function testItDropsNestedSparseIncludedWithZeroMaxRelationshipNesting(): void
    {
        JsonApiResource::maxRelationshipDepth(0);

        $request = JsonApiRequest::create(uri: '/?' . http_build_query([
            'include' => 'teams,posts.author,profile.user.profile',
        ]));

        $this->assertSame(['teams', 'posts', 'profile'], $request->sparseIncluded());
        $this->assertSame([], $request->sparseIncluded('teams'));
        $this->assertSame([], $request->sparseIncluded('posts'));
        $this->assertSame([], $request->sparseIncluded('profile'));
    }

    public function testItCanResolveEmptySparseIncluded(): void
    {
        $request = JsonApiRequest::create(uri: '/');

        $this->assertSame([], $request->sparseIncluded());
    }

    public function testItIgnoresNonStringSparseIncluded(): void
    {
        $request = JsonApiRequest::create(uri: '/?' . http_build_query([
            'include' => ['teams', 'posts'],
        ]));

        $this->assertSame([], $request->sparseIncluded());
        $this->assertSame([], $request->sparseIncluded('teams'));
    }
}
