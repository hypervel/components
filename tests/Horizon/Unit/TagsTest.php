<?php

declare(strict_types=1);

namespace Hypervel\Tests\Horizon\Unit;

use Hypervel\Config\Repository as ConfigRepository;
use Hypervel\Container\Container;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Events\CallQueuedListener;
use Hypervel\Horizon\JobPayload;
use Hypervel\Horizon\Tags;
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

    public function testQueuedListenerMergesDistinctTagsInOrder(): void
    {
        $listener = new class {
            public function tags(): array
            {
                return ['id' => '1', '1', '01'];
            }
        };
        $event = new class {
            public function tags(): array
            {
                return ['01', 'id' => '2'];
            }
        };

        $this->assertSame(['1', '01'], Tags::for($listener));
        $this->assertSame(['1', '01', '2'], Tags::for(new CallQueuedListener($listener::class, 'handle', [$event])));

        $otherEvent = new class {
            public function tags(): string
            {
                return 'news,updates';
            }
        };
        $this->assertSame(['1', '01'], Tags::for(new CallQueuedListener($listener::class, 'handle', [$otherEvent])));
    }

    public function testAutomaticTagsCompareExactKeysWithoutComparingRelations(): void
    {
        $teams = new EloquentCollection;
        foreach (['01', '01', '1'] as $id) {
            $team = (new TagsTestTeamModel)->setRawAttributes(['id' => $id]);
            $owner = (new TagsTestUserModel)->setRelation('team', $team);
            $teams->push($team->setRelation('owner', $owner));
        }
        $teams->push((new TagsTestTeamModel)->setRawAttributes(['id' => '1', 'name' => 'Updated']));

        $job = new TagsTestKeyedCollectionsJob(new EloquentCollection, $teams);

        $this->assertSame($teams->all(), Tags::modelsFor([$job])->all());
        $this->assertSame([TagsTestTeamModel::class . ':01', TagsTestTeamModel::class . ':1'], Tags::for($job));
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
        $team->id = '7';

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
    }
}

class TagsTestUserModel extends Model
{
}

class TagsTestTeamModel extends Model
{
    protected string $keyType = 'string';

    public bool $incrementing = false;
}

class TagsTestKeyedCollectionsJob
{
    /**
     * @param EloquentCollection<array-key, TagsTestUserModel> $users
     * @param EloquentCollection<array-key, TagsTestTeamModel> $teams
     */
    public function __construct(
        public EloquentCollection $users,
        public EloquentCollection $teams,
    ) {
    }
}
