<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\ModelConstructionTest;

use Hypervel\Database\Eloquent\Attributes\Appends;
use Hypervel\Database\Eloquent\Attributes\Connection;
use Hypervel\Database\Eloquent\Attributes\Fillable;
use Hypervel\Database\Eloquent\Attributes\Hidden;
use Hypervel\Database\Eloquent\Attributes\Initialize;
use Hypervel\Database\Eloquent\Attributes\Refreshes;
use Hypervel\Database\Eloquent\Attributes\Table;
use Hypervel\Database\Eloquent\Attributes\Touches;
use Hypervel\Database\Eloquent\Attributes\Visible;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\SoftDeletes;
use Hypervel\Events\Dispatcher;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;

class ModelConstructionTest extends TestCase
{
    /**
     * @param class-string<Model> $model
     */
    #[TestWith([Post::class])]
    #[TestWith([CastPost::class])]
    #[TestWith([AttributedPost::class])]
    #[TestWith([SoftDeletingUuidPost::class])]
    public function testAnInstanceGivenTheRecordedStateMatchesOneThatRanTheConstructorsSteps(string $model): void
    {
        $attributes = ['title' => 'first'];

        // The first instance boots the class, and the record is taken from a later one built without
        // attributes. So the three instances here all run the constructor's steps.
        new $model;
        $filled = new $model($attributes);
        $empty = new $model;

        $this->assertNotEmpty($this->initialState($model));
        $this->assertSame((array) $empty, (array) new $model);
        $this->assertSame((array) $filled, (array) new $model($attributes));
    }

    public function testAClassThatCustomizesAConstructionStepRunsItForEveryInstance(): void
    {
        $models = [
            'bootIfNotBooted' => new class extends Post {
                public static int $calls = 0;

                protected function bootIfNotBooted(): void
                {
                    ++self::$calls;

                    parent::bootIfNotBooted();
                }
            },
            'initializeTraits' => new class extends Post {
                public static int $calls = 0;

                protected function initializeTraits(): void
                {
                    ++self::$calls;

                    parent::initializeTraits();
                }
            },
            'initializeModelAttributes' => new class extends Post {
                public static int $calls = 0;

                public function initializeModelAttributes(): void
                {
                    ++self::$calls;

                    parent::initializeModelAttributes();
                }
            },
            'resolveClassAttribute' => new class extends Post {
                public static int $calls = 0;

                protected static function resolveClassAttribute(string $attributeClass, ?string $property = null, ?string $class = null): mixed
                {
                    ++self::$calls;

                    return parent::resolveClassAttribute($attributeClass, $property, $class);
                }
            },
            'classAttributeOverridesProperty' => new class extends Post {
                public static int $calls = 0;

                protected function classAttributeOverridesProperty(string $attributeClass, string $property): bool
                {
                    ++self::$calls;

                    return parent::classAttributeOverridesProperty($attributeClass, $property);
                }
            },
            'mergeDefaultAttributes' => new class extends Post {
                public static int $calls = 0;

                protected function mergeDefaultAttributes(): void
                {
                    ++self::$calls;

                    parent::mergeDefaultAttributes();
                }
            },
            'defaults' => new class extends Post {
                public static int $calls = 0;

                protected function defaults(): array
                {
                    ++self::$calls;

                    return parent::defaults();
                }
            },
            'syncOriginal' => new class extends Post {
                public static int $calls = 0;

                public function syncOriginal(): static
                {
                    ++self::$calls;

                    return parent::syncOriginal();
                }
            },
            'getAttributes' => new class extends Post {
                public static int $calls = 0;

                public function getAttributes(): array
                {
                    ++self::$calls;

                    return parent::getAttributes();
                }
            },
            'mergeAttributesFromCachedCasts' => new class extends Post {
                public static int $calls = 0;

                protected function mergeAttributesFromCachedCasts(): void
                {
                    ++self::$calls;

                    parent::mergeAttributesFromCachedCasts();
                }
            },
            'mergeAttributesFromClassCasts' => new class extends Post {
                public static int $calls = 0;

                protected function mergeAttributesFromClassCasts(): void
                {
                    ++self::$calls;

                    parent::mergeAttributesFromClassCasts();
                }
            },
            'mergeAttributesFromAttributeCasts' => new class extends Post {
                public static int $calls = 0;

                protected function mergeAttributesFromAttributeCasts(): void
                {
                    ++self::$calls;

                    parent::mergeAttributesFromAttributeCasts();
                }
            },
            'fill' => new class extends Post {
                public static int $calls = 0;

                public function fill(array $attributes): static
                {
                    ++self::$calls;

                    return parent::fill($attributes);
                }
            },
            'totallyGuarded' => new class extends Post {
                public static int $calls = 0;

                public function totallyGuarded(): bool
                {
                    ++self::$calls;

                    return parent::totallyGuarded();
                }
            },
            'getFillable' => new class extends Post {
                public static int $calls = 0;

                public function getFillable(): array
                {
                    ++self::$calls;

                    return parent::getFillable();
                }
            },
            'getGuarded' => new class extends Post {
                public static int $calls = 0;

                public function getGuarded(): array
                {
                    ++self::$calls;

                    return parent::getGuarded();
                }
            },
            'isUnguarded' => new class extends Post {
                public static int $calls = 0;

                public static function isUnguarded(): bool
                {
                    ++self::$calls;

                    return parent::isUnguarded();
                }
            },
            'fillableFromArray' => new class extends Post {
                public static int $calls = 0;

                protected function fillableFromArray(array $attributes): array
                {
                    ++self::$calls;

                    return parent::fillableFromArray($attributes);
                }
            },
            'mergeFillable' => new class extends Post {
                public static int $calls = 0;

                public function mergeFillable(array $fillable): static
                {
                    ++self::$calls;

                    return parent::mergeFillable($fillable);
                }
            },
            'guardConfiguration' => new class extends Post {
                public static int $calls = 0;

                protected static function guardConfiguration(): array
                {
                    ++self::$calls;

                    return parent::guardConfiguration();
                }
            },
            'mergeHidden' => new class extends Post {
                public static int $calls = 0;

                public function mergeHidden(array $hidden): static
                {
                    ++self::$calls;

                    return parent::mergeHidden($hidden);
                }
            },
            'mergeVisible' => new class extends Post {
                public static int $calls = 0;

                public function mergeVisible(array $visible): static
                {
                    ++self::$calls;

                    return parent::mergeVisible($visible);
                }
            },
            'ensureCastsAreStringValues' => new class extends Post {
                public static int $calls = 0;

                protected function ensureCastsAreStringValues(array $casts): array
                {
                    ++self::$calls;

                    return parent::ensureCastsAreStringValues($casts);
                }
            },
            'mergeAppends' => new class extends Post {
                public static int $calls = 0;

                public function mergeAppends(array $appends): static
                {
                    ++self::$calls;

                    return parent::mergeAppends($appends);
                }
            },
            'flushCastCaches' => new class extends Post {
                public static int $calls = 0;

                protected function flushCastCaches(): void
                {
                    ++self::$calls;

                    parent::flushCastCaches();
                }
            },
            'a framework initializer' => new class extends Post {
                public static int $calls = 0;

                public function initializeHidesAttributes(): void
                {
                    ++self::$calls;

                    parent::initializeHidesAttributes();
                }
            },
            'an initializer of its own' => new class extends Post {
                public static int $calls = 0;

                #[Initialize]
                protected function countInstance(): void
                {
                    ++self::$calls;
                }
            },
            'getDeletedAtColumn' => new class extends Post {
                use SoftDeletes;

                public static int $calls = 0;

                public function getDeletedAtColumn(): string
                {
                    ++self::$calls;

                    return 'removed_at';
                }
            },
        ];

        foreach ($models as $step => $model) {
            // The instance above booted the class. This one is the one a record would be taken from.
            new ($model::class);
            $model::$calls = 0;

            new ($model::class);

            $this->assertGreaterThan(0, $model::$calls, $step);
        }
    }

    public function testAClassWithItsOwnConstructorRunsTheStepsForEveryInstance(): void
    {
        NumberedPost::$created = 0;

        new NumberedPost;
        new NumberedPost;
        $third = new NumberedPost;

        $this->assertSame(['position' => 3], $third->getOriginal());
    }

    public function testTheInstanceThatBootsAClassIsNotTheOneRecorded(): void
    {
        Model::setEventDispatcher($events = new Dispatcher);
        $events->listen('eloquent.booted: ' . Post::class, fn (Post $post) => $post->setAttribute('booted', true));

        $booting = new Post;
        new Post;

        $this->assertSame(['booted' => true], $booting->getAttributes());
        $this->assertSame([], (new Post)->getAttributes());
    }

    public function testClearingTheBootedModelsDropsWhatWasRecorded(): void
    {
        BootCountingPost::$boots = 0;

        new BootCountingPost;
        new BootCountingPost;

        $this->assertNotEmpty($this->initialState(BootCountingPost::class));

        Model::clearBootedModels();
        new BootCountingPost;

        $this->assertSame(2, BootCountingPost::$boots);
    }

    /**
     * Get what was recorded for the class's construction.
     *
     * @param class-string<Model> $model
     * @return null|array<string, mixed>|false
     */
    protected function initialState(string $model): array|false|null
    {
        return (new ReflectionProperty(Model::class, 'initialStates'))->getValue()[$model] ?? null;
    }
}

enum ConnectionName: string
{
    case Archive = 'archive';
}

class Post extends Model
{
    protected array $guarded = [];
}

class CastPost extends Post
{
    protected array $attributes = ['status' => 'draft'];

    protected array $casts = ['options' => 'array'];

    protected array $hidden = ['secret'];

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return ['published_at' => 'datetime', 'price' => ['decimal', 2]];
    }
}

#[Table('articles', key: 'uuid', keyType: 'string', incrementing: false, timestamps: false, dateFormat: 'U')]
#[Connection(ConnectionName::Archive)]
#[Fillable('title')]
#[Hidden('secret')]
#[Visible('title', 'secret')]
#[Appends('label')]
#[Touches('author')]
#[Refreshes('total')]
class AttributedPost extends Model
{
}

class SoftDeletingUuidPost extends Post
{
    use SoftDeletes;
    use HasUuids;
}

class NumberedPost extends Model
{
    public static int $created = 0;

    /**
     * Create a new model instance that knows its position before the model's own setup runs.
     */
    public function __construct(array $attributes = [])
    {
        $this->attributes = ['position' => ++static::$created];

        parent::__construct($attributes);
    }
}

class BootCountingPost extends Model
{
    public static int $boots = 0;

    /**
     * Count each time the class is booted.
     */
    protected static function booted(): void
    {
        ++static::$boots;
    }
}
