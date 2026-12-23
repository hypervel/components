<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Unit;

use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Horizon\JobPayload;
use Hypervel\Horizon\Tags;
use Hypervel\Tests\Database\Fixtures\Enums\StringStatus;
use Hypervel\Tests\Horizon\UnitTestCase;
use LogicException;

use function json_decode;

class TagsTest extends UnitTestCase
{
    public function testAutomaticTagsOnlyIncludeObservableModelsOnThisJob(): void
    {
        $user = (new TagsTestUserModel)->setRawAttributes(['id' => 1]);
        $other = (new TagsTestUserModel)->setRawAttributes(['id' => 2]);
        $job = new class {
            public static ?Model $previous = null;

            public EloquentCollection $groups;

            public Model $hidden {
                get => throw new LogicException('The getter must not run.');
                set => $value;
            }
        };

        $job->hidden = $other;
        $job->groups = (new EloquentCollection([$user]))->groupBy('id');

        try {
            $job::$previous = $other;

            $this->assertSame([TagsTestUserModel::class . ':1'], Tags::for($job));
        } finally {
            $job::$previous = null;
        }
    }

    public function testKeyedEloquentCollectionsPreserveAllModelsAsListTags(): void
    {
        $container = new Container;
        $container->instance('config', new ConfigRepository);
        Container::setInstance($container);

        $firstUser = new TagsTestUserModel;
        $firstUser->id = 1;
        $secondUser = new TagsTestUserModel;
        $secondUser->id = 2;
        $team = new TagsTestTeamModel;
        $team->id = 7;

        $job = new TagsTestKeyedCollectionsJob(
            new EloquentCollection(['alice' => $firstUser, 'bob' => $secondUser]),
            new EloquentCollection(['alice' => $team]),
        );

        $expected = [
            TagsTestUserModel::class . ':1',
            TagsTestUserModel::class . ':2',
            TagsTestTeamModel::class . ':7',
        ];

        $this->assertSame($expected, Tags::for($job));

        $payload = (new JobPayload('{"id":"1"}'))->prepare($job);

        $this->assertSame($expected, $payload->tags());
        $this->assertSame($expected, json_decode($payload->value, true)['tags']);

        $team->mergeCasts(['id' => StringStatus::class]);
        $team->id = StringStatus::Pending;
        $this->assertContains(TagsTestTeamModel::class . ':pending', Tags::for($job));
    }
}

class TagsTestUserModel extends Model
{
}

class TagsTestTeamModel extends Model
{
}

class TagsTestKeyedCollectionsJob
{
    /**
     * @param EloquentCollection<string, TagsTestUserModel> $users
     * @param EloquentCollection<string, TagsTestTeamModel> $teams
     */
    public function __construct(
        public EloquentCollection $users,
        public EloquentCollection $teams,
    ) {
    }
}
