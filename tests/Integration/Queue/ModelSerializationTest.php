<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Queue\ModelSerializationTest;

use Hypervel\Contracts\Database\ModelIdentifier;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\Eloquent\Attributes\Boot;
use Hypervel\Database\Eloquent\Attributes\Initialize;
use Hypervel\Database\Eloquent\Builder;
use Hypervel\Database\Eloquent\Collection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\BelongsTo;
use Hypervel\Database\Eloquent\Relations\BelongsToMany;
use Hypervel\Database\Eloquent\Relations\HasMany;
use Hypervel\Database\Eloquent\Relations\HasOne;
use Hypervel\Database\Eloquent\Relations\Pivot;
use Hypervel\Database\Eloquent\Relations\Relation;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Queue\Attributes\WithoutRelations;
use Hypervel\Queue\SerializesModels;
use Hypervel\Support\Facades\Schema;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use LogicException;

use function is_array;
use function serialize;
use function sprintf;
use function strlen;
use function unserialize;

// Serialized payloads include the connection name. Keep it fixed while the class reuses its tables.
#[WithConfig('database.default', 'testing')]
class ModelSerializationTest extends TestCase
{
    use RefreshDatabase;

    protected array $connectionsToTransact = [null, 'custom'];

    /**
     * Define the additional database connection.
     */
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set('database.connections.custom', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    /**
     * Allow the serialized models to reload their relations.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Model::preventLazyLoading(false);
    }

    /**
     * Create the serialization tables once, before the transaction on each connection.
     */
    protected function defineDatabaseMigrationsAfterDatabaseRefreshed(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('email');
            $table->string('ulid')->nullable();
        });

        Schema::connection('custom')->create('users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('email');
        });

        Schema::create('orders', function (Blueprint $table): void {
            $table->increments('id');
        });

        Schema::create('lines', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('order_id');
            $table->unsignedInteger('product_id');
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->increments('id');
        });

        Schema::create('roles', function (Blueprint $table): void {
            $table->increments('id');
        });

        Schema::create('role_user', function (Blueprint $table): void {
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('role_id');
        });
    }

    public function testItSerializeUserOnDefaultConnection(): void
    {
        $defaultConnection = config('database.default');

        $user = ModelSerializationTestUser::create([
            'email' => 'mohamed@laravel.com',
        ]);

        ModelSerializationTestUser::create([
            'email' => 'taylor@laravel.com',
        ]);

        $serialized = serialize(new ModelSerializationTestClass($user));

        $unSerialized = unserialize($serialized);

        $this->assertSame($defaultConnection, $unSerialized->user->getConnectionName());
        $this->assertSame('mohamed@laravel.com', $unSerialized->user->email);

        $serialized = serialize(new CollectionSerializationTestClass(ModelSerializationTestUser::on($defaultConnection)->get()));

        $unSerialized = unserialize($serialized);

        $this->assertSame($defaultConnection, $unSerialized->users[0]->getConnectionName());
        $this->assertSame('mohamed@laravel.com', $unSerialized->users[0]->email);
        $this->assertSame($defaultConnection, $unSerialized->users[1]->getConnectionName());
        $this->assertSame('taylor@laravel.com', $unSerialized->users[1]->email);
    }

    public function testItSerializeUserOnDifferentConnection(): void
    {
        $user = ModelSerializationTestUser::on('custom')->create([
            'email' => 'mohamed@laravel.com',
        ]);

        ModelSerializationTestUser::on('custom')->create([
            'email' => 'taylor@laravel.com',
        ]);

        $serialized = serialize(new ModelSerializationTestClass($user));

        $unSerialized = unserialize($serialized);

        $this->assertSame('custom', $unSerialized->user->getConnectionName());
        $this->assertSame('mohamed@laravel.com', $unSerialized->user->email);

        $serialized = serialize(new CollectionSerializationTestClass(ModelSerializationTestUser::on('custom')->get()));

        $unSerialized = unserialize($serialized);

        $this->assertSame('custom', $unSerialized->users[0]->getConnectionName());
        $this->assertSame('mohamed@laravel.com', $unSerialized->users[0]->email);
        $this->assertSame('custom', $unSerialized->users[1]->getConnectionName());
        $this->assertSame('taylor@laravel.com', $unSerialized->users[1]->email);
    }

    public function testItFailsIfModelsOnMultiConnections(): void
    {
        $this->expectExceptionObject(new LogicException('Queueing collections with multiple model connections is not supported.'));

        $user = ModelSerializationTestUser::on('custom')->create([
            'email' => 'mohamed@laravel.com',
        ]);

        $user2 = ModelSerializationTestUser::create([
            'email' => 'taylor@laravel.com',
        ]);

        $serialized = serialize(new CollectionSerializationTestClass(
            new Collection([$user, $user2])
        ));

        unserialize($serialized);
    }

    public function testItReloadsRelationships(): void
    {
        $order = tap(Order::create(), function (Order $order): void {
            $order->wasRecentlyCreated = false;
        });

        $product1 = Product::create();
        $product2 = Product::create();

        Line::create(['order_id' => $order->id, 'product_id' => $product1->id]);
        Line::create(['order_id' => $order->id, 'product_id' => $product2->id]);

        $order->load('line', 'lines', 'products');

        $serialized = serialize(new ModelRelationSerializationTestClass($order));
        $unSerialized = unserialize($serialized);

        $this->assertEquals($unSerialized->order->getRelations(), $order->getRelations());
    }

    public function testItReloadsRelationshipsOnlyOnce(): void
    {
        $order = tap(ModelSerializationTestCustomOrder::create(), function (ModelSerializationTestCustomOrder $order): void {
            $order->wasRecentlyCreated = false;
        });

        $product1 = Product::create();
        $product2 = Product::create();

        Line::create(['order_id' => $order->id, 'product_id' => $product1->id]);
        Line::create(['order_id' => $order->id, 'product_id' => $product2->id]);

        $order->load('line', 'lines', 'products');

        $this->expectsDatabaseQueryCount(4);

        $serialized = serialize(new ModelRelationSerializationTestClass($order));
        $unSerialized = unserialize($serialized);

        $this->assertEquals($unSerialized->order->getRelations(), $order->getRelations());
    }

    public function testItReloadsNestedRelationships(): void
    {
        $order = tap(Order::create(), function (Order $order): void {
            $order->wasRecentlyCreated = false;
        });

        $product1 = Product::create();
        $product2 = Product::create();

        Line::create(['order_id' => $order->id, 'product_id' => $product1->id]);
        Line::create(['order_id' => $order->id, 'product_id' => $product2->id]);

        $order->load('line.product', 'lines', 'lines.product', 'products');

        $nestedSerialized = serialize(new ModelRelationSerializationTestClass($order));
        $nestedUnSerialized = unserialize($nestedSerialized);

        $this->assertEquals($nestedUnSerialized->order->getRelations(), $order->getRelations());
    }

    public function testItReloadsRelationshipsForCollections(): void
    {
        $order1 = tap(Order::create(), function (Order $order): void {
            $order->wasRecentlyCreated = false;
        });

        $order2 = tap(Order::create(), function (Order $order): void {
            $order->wasRecentlyCreated = false;
        });

        $product1 = Product::create();
        $product2 = Product::create();

        Line::create(['order_id' => $order1->id, 'product_id' => $product1->id]);
        Line::create(['order_id' => $order2->id, 'product_id' => $product2->id]);

        $orders = Order::with('line', 'lines', 'products')->get();

        $serialized = serialize(new CollectionRelationSerializationTestClass($orders));
        $unSerialized = unserialize($serialized);

        $this->assertCount(2, $unSerialized->orders);
        $this->assertTrue($unSerialized->orders[0]->relationLoaded('line'));
        $this->assertTrue($unSerialized->orders[0]->relationLoaded('lines'));
        $this->assertTrue($unSerialized->orders[0]->relationLoaded('products'));
        $this->assertTrue($unSerialized->orders[1]->relationLoaded('line'));
        $this->assertTrue($unSerialized->orders[1]->relationLoaded('lines'));
        $this->assertTrue($unSerialized->orders[1]->relationLoaded('products'));
    }

    public function testItReloadsNestedRelationshipsForCollections(): void
    {
        $order1 = tap(Order::create(), function (Order $order): void {
            $order->wasRecentlyCreated = false;
        });

        $order2 = tap(Order::create(), function (Order $order): void {
            $order->wasRecentlyCreated = false;
        });

        $product1 = Product::create();
        $product2 = Product::create();

        Line::create(['order_id' => $order1->id, 'product_id' => $product1->id]);
        Line::create(['order_id' => $order2->id, 'product_id' => $product2->id]);

        $orders = Order::with('line.product', 'lines.product')->get();

        $serialized = serialize(new CollectionRelationSerializationTestClass($orders));
        $unSerialized = unserialize($serialized);

        $this->assertCount(2, $unSerialized->orders);
        $this->assertTrue($unSerialized->orders[0]->relationLoaded('line'));
        $this->assertTrue($unSerialized->orders[0]->line->relationLoaded('product'));
        $this->assertTrue($unSerialized->orders[0]->relationLoaded('lines'));
        $this->assertTrue($unSerialized->orders[0]->lines->first()->relationLoaded('product'));
        $this->assertTrue($unSerialized->orders[1]->relationLoaded('line'));
        $this->assertTrue($unSerialized->orders[1]->line->relationLoaded('product'));
        $this->assertTrue($unSerialized->orders[1]->relationLoaded('lines'));
        $this->assertTrue($unSerialized->orders[1]->lines->first()->relationLoaded('product'));
    }

    public function testItCanRunModelBootsAndTraitInitializations(): void
    {
        $model = new ModelBootTestWithTraitInitialization;

        $this->assertTrue($model->fooBar);
        $this->assertTrue($model->initializedViaAttributeInClass);
        $this->assertTrue($model->initializedViaAttributeInTrait);
        $this->assertTrue($model::hasGlobalScope('foo_bar'));
        $this->assertTrue($model::hasGlobalScope('booted_attr_in_class'));
        $this->assertTrue($model::hasGlobalScope('booted_attr_in_trait'));

        $model::clearBootedModels();

        $this->assertFalse($model::hasGlobalScope('foo_bar'));
        $this->assertFalse($model::hasGlobalScope('booted_attr_in_class'));
        $this->assertFalse($model::hasGlobalScope('booted_attr_in_trait'));

        $unSerializedModel = unserialize(serialize($model));

        $this->assertFalse($unSerializedModel->fooBar);
        $this->assertFalse($unSerializedModel->initializedViaAttributeInClass);
        $this->assertFalse($unSerializedModel->initializedViaAttributeInTrait);
        $this->assertTrue($model::hasGlobalScope('foo_bar'));
        $this->assertTrue($model::hasGlobalScope('booted_attr_in_class'));
        $this->assertTrue($model::hasGlobalScope('booted_attr_in_trait'));
    }

    /**
     * Regression test for https://github.com/laravel/framework/issues/23068.
     */
    public function testItCanUnserializeNestedRelationshipsWithoutPivot(): void
    {
        $user = tap(User::create([
            'email' => 'taylor@laravel.com',
        ]), function (User $user): void {
            $user->wasRecentlyCreated = false;
        });

        $role1 = Role::create();
        $role2 = Role::create();

        RoleUser::create(['user_id' => $user->id, 'role_id' => $role1->id]);
        RoleUser::create(['user_id' => $user->id, 'role_id' => $role2->id]);

        $user->roles->each(function (Role $role): void {
            $role->pivot->load('user', 'role');
        });

        $serialized = serialize(new ModelSerializationTestClass($user));
        unserialize($serialized);
    }

    public function testItSerializesAnEmptyCollection(): void
    {
        $serialized = serialize(new CollectionSerializationTestClass(
            new Collection([])
        ));

        unserialize($serialized);
    }

    public function testItSerializesACollectionInCorrectOrder(): void
    {
        ModelSerializationTestUser::create(['email' => 'mohamed@laravel.com']);
        ModelSerializationTestUser::create(['email' => 'taylor@laravel.com']);

        $serialized = serialize(new CollectionSerializationTestClass(
            ModelSerializationTestUser::orderByDesc('email')->get()
        ));

        $unserialized = unserialize($serialized);

        $this->assertSame('taylor@laravel.com', $unserialized->users->first()->email);
        $this->assertSame('mohamed@laravel.com', $unserialized->users->last()->email);
    }

    public function testItSerializesACollectionUsingQueueableIdentifiers(): void
    {
        $firstUser = ModelSerializationTestQueueableUser::create([
            'email' => 'mohamed@laravel.com',
            'ulid' => '01KAV6RF9H3W4X7C2QPMJ8N5TY',
        ]);
        $secondUser = ModelSerializationTestQueueableUser::create([
            'email' => 'taylor@laravel.com',
            'ulid' => '01KAV6S3E6F8R9V2Z7YCN4MPTW',
        ]);

        $serialized = serialize(new CollectionSerializationTestClass(
            new Collection([$secondUser, $firstUser])
        ));

        $unserialized = unserialize($serialized);

        $this->assertSame(
            [$secondUser->getKey(), $firstUser->getKey()],
            $unserialized->users->modelKeys()
        );
    }

    public function testItRestoresModelsWithEnumKeys(): void
    {
        $user = EnumKeyUser::create(['id' => UserId::Alice, 'email' => 'alice@example.com']);

        $job = unserialize(serialize(new ModelSerializationTestClass($user)));
        $this->assertSame(UserId::Alice, $job->user->getKey());

        $job = unserialize(serialize(new CollectionSerializationTestClass(new Collection(['alice' => $user]))));
        $this->assertSame(['alice' => UserId::Alice], $job->users->modelKeys());
    }

    public function testItCanUnserializeACollectionInCorrectOrderAndHandleDeletedModels(): void
    {
        ModelSerializationTestUser::create(['email' => '2@laravel.com']);
        ModelSerializationTestUser::create(['email' => '3@laravel.com']);
        ModelSerializationTestUser::create(['email' => '1@laravel.com']);

        $serialized = serialize(new CollectionSerializationTestClass(
            ModelSerializationTestUser::orderByDesc('email')->get()
        ));

        ModelSerializationTestUser::where(['email' => '2@laravel.com'])->delete();

        $unserialized = unserialize($serialized);

        $this->assertCount(2, $unserialized->users);

        $this->assertSame('3@laravel.com', $unserialized->users->first()->email);
        $this->assertSame('1@laravel.com', $unserialized->users->last()->email);
    }

    public function testItCanUnserializeCustomCollection(): void
    {
        ModelSerializationTestCustomUser::create(['email' => 'mohamed@laravel.com']);
        ModelSerializationTestCustomUser::create(['email' => 'taylor@laravel.com']);

        $serialized = serialize(new CollectionSerializationTestClass(
            ModelSerializationTestCustomUser::all()
        ));

        $unserialized = unserialize($serialized);

        $this->assertInstanceOf(ModelSerializationTestCustomUserCollection::class, $unserialized->users);
    }

    public function testItRestoresAnExplicitCollectionWithItsOriginalKeysAndDuplicates(): void
    {
        $user = ModelSerializationTestUser::create(['email' => 'taylor@laravel.com']);
        $deleted = ModelSerializationTestUser::create(['email' => 'mohamed@laravel.com']);
        $collection = new ModelSerializationTestCustomUserCollection([2 => $user, 4 => $deleted, 6 => $user]);
        $serialized = serialize(new ModelSerializationTypedCustomCollectionTestClass($collection));

        $deleted->delete();

        $restored = unserialize($serialized)->collection;

        $this->assertInstanceOf(ModelSerializationTestCustomUserCollection::class, $restored);
        $this->assertSame([2 => $user->getKey(), 6 => $user->getKey()], $restored->modelKeys());
    }

    public function testItSerializesTypedProperties(): void
    {
        $defaultConnection = config('database.default');

        $user = ModelSerializationTestUser::create([
            'email' => 'mohamed@laravel.com',
        ]);

        ModelSerializationTestUser::create([
            'email' => 'taylor@laravel.com',
        ]);

        $serialized = serialize(new TypedPropertyTestClass($user, 5, ['James', 'Taylor', 'Mohamed']));

        $unSerialized = unserialize($serialized);

        $this->assertSame($defaultConnection, $unSerialized->user->getConnectionName());
        $this->assertSame('mohamed@laravel.com', $unSerialized->user->email);
        $this->assertSame(5, $unSerialized->getId());
        $this->assertSame(['James', 'Taylor', 'Mohamed'], $unSerialized->getNames());

        $serialized = serialize(new TypedPropertyCollectionTestClass(ModelSerializationTestUser::on($defaultConnection)->get()));

        $unSerialized = unserialize($serialized);

        $this->assertSame($defaultConnection, $unSerialized->users[0]->getConnectionName());
        $this->assertSame('mohamed@laravel.com', $unSerialized->users[0]->email);
        $this->assertSame($defaultConnection, $unSerialized->users[1]->getConnectionName());
        $this->assertSame('taylor@laravel.com', $unSerialized->users[1]->email);
    }

    public function testModelSerializationStructure(): void
    {
        $user = ModelSerializationTestUser::create([
            'email' => 'taylor@laravel.com',
        ]);

        $serialized = serialize(new ModelSerializationParentAccessibleTestClass($user, $user, $user));

        $this->assertSame($this->expectedParentAccessibleSerialization(), $serialized);
    }

    public function testParentPrivatePropertiesAreSerializedAndRestored(): void
    {
        $user = ModelSerializationTestUser::create([
            'email' => 'taylor@laravel.com',
        ]);

        $serialized = serialize(new ModelSerializationPrivateChildTestClass($user, 'parent', 'child'));

        $user->update(['email' => 'taylor@hypervel.org']);

        /** @var ModelSerializationPrivateChildTestClass $unserialized */
        $unserialized = unserialize($serialized);

        // The parent's private model is restored from its identifier, so it reads the current row.
        $this->assertSame('taylor@hypervel.org', $unserialized->parentUser()->email);
        $this->assertSame('parent', $unserialized->parentMarker());
        $this->assertSame('child', $unserialized->childMarker());
    }

    public function testItRespectsWithoutRelationsAttribute(): void
    {
        $user = User::create([
            'email' => 'taylor@laravel.com',
        ])->load(['roles']);

        $serialized = serialize(new ModelSerializationWithoutRelations($user));

        $this->assertSame($this->expectedWithoutRelationsSerialization(), $serialized);
    }

    public function testItRespectsWithoutRelationsAttributeAppliedToClass(): void
    {
        $user = User::create([
            'email' => 'taylor@laravel.com',
        ])->load(['roles']);

        $serialized = serialize(new ModelSerializationAttributeTargetsClassTestClass($user, new DataValueObject('hello')));

        $this->assertSame($this->expectedAttributeTargetsClassSerialization(), $serialized);

        /** @var ModelSerializationAttributeTargetsClassTestClass $unserialized */
        $unserialized = unserialize($serialized);

        $this->assertFalse($unserialized->user->relationLoaded('roles'));
        $this->assertSame('hello', $unserialized->value->value);
    }

    public function testItRespectsWithoutRelationsAttributeAppliedToParentClass(): void
    {
        $user = User::create([
            'email' => 'taylor@laravel.com',
        ])->load(['roles']);

        $serialized = serialize(new ModelSerializationAttributeTargetsParentClassTestClass($user, new DataValueObject('hello')));

        /** @var ModelSerializationAttributeTargetsParentClassTestClass $unserialized */
        $unserialized = unserialize($serialized);

        $this->assertFalse($unserialized->user->relationLoaded('roles'));
        $this->assertSame('hello', $unserialized->value->value);
    }

    public function testSerializationTypesEmptyCustomEloquentCollection(): void
    {
        $class = new ModelSerializationTypedCustomCollectionTestClass(
            new ModelSerializationTestCustomUserCollection([])
        );

        $serialized = serialize($class);

        $restored = unserialize($serialized);

        $this->assertInstanceOf(ModelSerializationTestCustomUserCollection::class, $restored->collection);
        $this->assertCount(0, $restored->collection);
    }

    public function testItUsesMorphMapForSerialization(): void
    {
        Relation::morphMap([
            'user' => User::class,
        ]);
        ModelIdentifier::useMorphMap();

        $user = User::create([
            'email' => 'taylor@laravel.com',
        ]);

        $serialized = serialize(new ModelSerializationAttributeTargetsClassTestClass(
            $user,
            new DataValueObject('hello')
        ));

        $this->assertSame($this->expectedAttributeTargetsClassSerialization('user'), $serialized);

        /** @var ModelSerializationAttributeTargetsClassTestClass $unserialized */
        $unserialized = unserialize($serialized);

        $this->assertTrue($unserialized->user->is($user));
    }

    public function testItUsesMorphMapForSerializationOfCollection(): void
    {
        Relation::morphMap([
            'user' => User::class,
        ]);

        ModelIdentifier::useMorphMap();

        $user = User::create([
            'email' => 'taylor@laravel.com',
        ]);

        $serialized = serialize(new CollectionSerializationTestClass(
            new Collection([$user]),
        ));

        $this->assertSame(
            sprintf(
                'O:%d:"%s":1:{s:5:"users";O:%d:"%s":5:{s:5:"class";s:4:"user";s:2:"id";a:1:{i:0;i:1;}s:9:"relations";a:0:{}s:10:"connection";s:7:"testing";s:15:"collectionClass";N;}}',
                strlen(CollectionSerializationTestClass::class),
                CollectionSerializationTestClass::class,
                strlen(ModelIdentifier::class),
                ModelIdentifier::class,
            ),
            $serialized
        );

        /** @var CollectionSerializationTestClass $unserialized */
        $unserialized = unserialize($serialized);

        $this->assertInstanceOf(Collection::class, $unserialized->users);
        $this->assertTrue($unserialized->users->sole()->is($user));
    }

    public function testItRestoresMorphMappedCollectionsInOrder(): void
    {
        Relation::morphMap([
            'user' => User::class,
        ]);
        ModelIdentifier::useMorphMap();

        $first = User::create([
            'email' => 'taylor@laravel.com',
        ]);
        $second = User::create([
            'email' => 'mohamed@laravel.com',
        ]);

        $serialized = serialize(new CollectionSerializationTestClass(
            User::query()->orderBy('id')->get()
        ));

        /** @var CollectionSerializationTestClass $unserialized */
        $unserialized = unserialize($serialized);

        $this->assertCount(2, $unserialized->users);
        $this->assertTrue($unserialized->users[0]->is($first));
        $this->assertTrue($unserialized->users[1]->is($second));
        $this->assertSame('taylor@laravel.com', $unserialized->users[0]->email);
        $this->assertSame('mohamed@laravel.com', $unserialized->users[1]->email);
    }

    /**
     * Get the expected serialization of accessible parent properties.
     */
    private function expectedParentAccessibleSerialization(): string
    {
        $class = ModelSerializationParentAccessibleTestClass::class;
        $modelIdentifier = ModelIdentifier::class;
        $userClass = ModelSerializationTestUser::class;
        $user = sprintf(
            'O:%d:"%s":5:{s:5:"class";s:%d:"%s";s:2:"id";i:1;s:9:"relations";a:0:{}s:10:"connection";s:7:"testing";s:15:"collectionClass";N;}',
            strlen($modelIdentifier),
            $modelIdentifier,
            strlen($userClass),
            $userClass,
        );
        // Hypervel: unlike Laravel, the parent's private user3 is serialized too, under PHP's key for it.
        $parentPrivateKey = "\0" . ModelSerializationAccessibleTestClass::class . "\0user3";

        return sprintf(
            'O:%d:"%s":3:{s:4:"user";%s'
                . 's:8:"%s";%s'
                . 's:%d:"%s";%s}',
            strlen($class),
            $class,
            $user,
            "\0*\0user2",
            $user,
            strlen($parentPrivateKey),
            $parentPrivateKey,
            $user,
        );
    }

    /**
     * Get the expected serialization without relationships.
     */
    private function expectedWithoutRelationsSerialization(): string
    {
        $class = ModelSerializationWithoutRelations::class;
        $modelIdentifier = ModelIdentifier::class;
        $userClass = User::class;

        return sprintf(
            'O:%d:"%s":1:{s:4:"user";O:%d:"%s":5:{s:5:"class";s:%d:"%s";s:2:"id";i:1;s:9:"relations";a:0:{}s:10:"connection";s:7:"testing";s:15:"collectionClass";N;}}',
            strlen($class),
            $class,
            strlen($modelIdentifier),
            $modelIdentifier,
            strlen($userClass),
            $userClass,
        );
    }

    /**
     * Get the expected serialization for class-level relation exclusion.
     */
    private function expectedAttributeTargetsClassSerialization(string $userClass = User::class): string
    {
        $class = ModelSerializationAttributeTargetsClassTestClass::class;
        $modelIdentifier = ModelIdentifier::class;
        $valueClass = DataValueObject::class;

        return sprintf(
            'O:%d:"%s":2:{s:4:"user";O:%d:"%s":5:{s:5:"class";s:%d:"%s";s:2:"id";i:1;s:9:"relations";a:0:{}s:10:"connection";s:7:"testing";s:15:"collectionClass";N;}s:5:"value";O:%d:"%s":1:{s:5:"value";s:5:"hello";}}',
            strlen($class),
            $class,
            strlen($modelIdentifier),
            $modelIdentifier,
            strlen($userClass),
            $userClass,
            strlen($valueClass),
            $valueClass,
        );
    }
}

trait TraitBootsAndInitializersTest
{
    public bool $initializedViaAttributeInTrait = false;

    public bool $fooBar = false;

    /**
     * Toggle the trait initialization state.
     */
    public function initializeTraitBootsAndInitializersTest(): void
    {
        $this->fooBar = ! $this->fooBar;
    }

    /**
     * Register the trait's global scope.
     */
    public static function bootTraitBootsAndInitializersTest(): void
    {
        static::addGlobalScope('foo_bar', function (): void {
        });
    }

    /**
     * Register the attributed trait's global scope.
     */
    #[Boot]
    public static function nonConventionalBootFunctionInTrait(): void
    {
        static::addGlobalScope('booted_attr_in_trait', function (): void {
        });
    }

    /**
     * Toggle the attributed trait initialization state.
     */
    #[Initialize]
    public function nonConventionalInitFunctionInTrait(): void
    {
        $this->initializedViaAttributeInTrait = ! $this->initializedViaAttributeInTrait;
    }
}

class ModelBootTestWithTraitInitialization extends Model
{
    use TraitBootsAndInitializersTest;

    public static bool $bootedViaAttributeInClass = false;

    public bool $initializedViaAttributeInClass = false;

    /**
     * Register the attributed model's global scope.
     */
    #[Boot]
    public static function nonConventionalBootFunctionInClass(): void
    {
        static::addGlobalScope('booted_attr_in_class', function (): void {
        });
    }

    /**
     * Toggle the attributed model initialization state.
     */
    #[Initialize]
    public function nonConventionalInitFunctionInClass(): void
    {
        $this->initializedViaAttributeInClass = ! $this->initializedViaAttributeInClass;
    }
}

enum UserId: int
{
    case Alice = 42;
}

class ModelSerializationTestUser extends Model
{
    protected ?string $table = 'users';

    protected array $guarded = [];

    public bool $timestamps = false;
}

class EnumKeyUser extends ModelSerializationTestUser
{
    public bool $incrementing = false;

    protected array $casts = ['id' => UserId::class];
}

class ModelSerializationTestQueueableUser extends ModelSerializationTestUser
{
    /**
     * Get the queueable identity for the entity.
     */
    public function getQueueableId(): mixed
    {
        return $this->ulid;
    }

    /**
     * Get a new query to restore one or more models by their queueable IDs.
     */
    public function newQueryForRestoration(array|int|string $ids): Builder
    {
        return is_array($ids)
            ? $this->newQueryWithoutScopes()->whereIn('ulid', $ids)
            : $this->newQueryWithoutScopes()->where('ulid', $ids);
    }
}

class ModelSerializationTestCustomUserCollection extends Collection
{
    /**
     * Create the collection from an array of models.
     */
    public function __construct(array $items)
    {
        parent::__construct($items);
    }
}

class ModelSerializationTypedCustomCollectionTestClass
{
    use SerializesModels;

    /**
     * Create a fixture containing a custom collection.
     */
    public function __construct(public ModelSerializationTestCustomUserCollection $collection)
    {
    }
}

class ModelSerializationTestCustomUser extends Model
{
    protected ?string $table = 'users';

    protected array $guarded = [];

    public bool $timestamps = false;

    /**
     * Create the model's custom collection.
     */
    public function newCollection(array $models = []): ModelSerializationTestCustomUserCollection
    {
        return new ModelSerializationTestCustomUserCollection($models);
    }
}

class ModelSerializationTestCustomOrder extends Model
{
    protected ?string $table = 'orders';

    protected array $guarded = [];

    public bool $timestamps = false;

    protected array $with = ['line', 'lines', 'products'];

    /**
     * Get the order's first line.
     */
    public function line(): HasOne
    {
        return $this->hasOne(Line::class, 'order_id');
    }

    /**
     * Get the order's lines.
     */
    public function lines(): HasMany
    {
        return $this->hasMany(Line::class, 'order_id');
    }

    /**
     * Get the order's products.
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'lines', 'order_id');
    }
}

class Order extends Model
{
    protected array $guarded = [];

    public bool $timestamps = false;

    /**
     * Get the order's first line.
     */
    public function line(): HasOne
    {
        return $this->hasOne(Line::class);
    }

    /**
     * Get the order's lines.
     */
    public function lines(): HasMany
    {
        return $this->hasMany(Line::class);
    }

    /**
     * Get the order's products.
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'lines');
    }
}

class Line extends Model
{
    protected array $guarded = [];

    public bool $timestamps = false;

    /**
     * Get the line's product.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}

class Product extends Model
{
    protected array $guarded = [];

    public bool $timestamps = false;
}

class User extends Model
{
    protected array $guarded = [];

    public bool $timestamps = false;

    /**
     * Get the user's roles.
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class)
            ->using(RoleUser::class);
    }
}

class Role extends Model
{
    protected array $guarded = [];

    public bool $timestamps = false;

    /**
     * Get the role's users.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(RoleUser::class);
    }
}

class RoleUser extends Pivot
{
    protected array $guarded = [];

    public bool $timestamps = false;

    /**
     * Get the pivot's user.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the pivot's role.
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}

class ModelSerializationTestClass
{
    use SerializesModels;

    /**
     * Create a fixture containing a user.
     */
    public function __construct(public ModelSerializationTestUser|User $user)
    {
    }
}

class TypedPropertyTestClass
{
    use SerializesModels;

    public ModelSerializationTestUser $uninitializedUser;

    /**
     * Create a fixture with typed properties of different visibilities.
     */
    public function __construct(
        public ModelSerializationTestUser $user,
        protected int $id,
        private array $names,
    ) {
    }

    /**
     * Get the protected identifier.
     */
    public function getId(): int
    {
        return $this->id;
    }

    /**
     * Get the private names.
     */
    public function getNames(): array
    {
        return $this->names;
    }
}

class TypedPropertyCollectionTestClass
{
    use SerializesModels;

    /**
     * Create a fixture containing a typed model collection.
     */
    public function __construct(public Collection $users)
    {
    }
}

class ModelSerializationAccessibleTestClass
{
    use SerializesModels;

    /**
     * Create a fixture with public, protected and private model properties.
     */
    public function __construct(
        public ModelSerializationTestUser $user,
        protected ModelSerializationTestUser $user2,
        private ModelSerializationTestUser $user3,
    ) {
    }
}

class ModelSerializationParentAccessibleTestClass extends ModelSerializationAccessibleTestClass
{
}

class ModelSerializationPrivateParentTestClass
{
    /**
     * Create a fixture with private model and marker properties.
     */
    public function __construct(
        private ModelSerializationTestUser $user,
        private string $marker,
    ) {
    }

    /**
     * Get the parent's private user.
     */
    public function parentUser(): ModelSerializationTestUser
    {
        return $this->user;
    }

    /**
     * Get the parent's private marker.
     */
    public function parentMarker(): string
    {
        return $this->marker;
    }
}

class ModelSerializationPrivateChildTestClass extends ModelSerializationPrivateParentTestClass
{
    use SerializesModels;

    /**
     * Create a fixture whose private marker shares the parent's property name.
     */
    public function __construct(ModelSerializationTestUser $user, string $parentMarker, private string $marker)
    {
        parent::__construct($user, $parentMarker);
    }

    /**
     * Get the child's private marker.
     */
    public function childMarker(): string
    {
        return $this->marker;
    }
}

class ModelSerializationWithoutRelations
{
    use SerializesModels;

    #[WithoutRelations]
    public User $user;

    /**
     * Create a fixture whose model excludes relationships.
     */
    public function __construct(User $user)
    {
        $this->user = $user;
    }
}

#[WithoutRelations]
class ModelSerializationAttributeTargetsClassTestClass
{
    use SerializesModels;

    /**
     * Create a fixture with class-level relation exclusion.
     */
    public function __construct(public User $user, public DataValueObject $value)
    {
    }
}

class ModelSerializationAttributeTargetsParentClassTestClass extends ModelSerializationAttributeTargetsClassTestClass
{
}

class ModelRelationSerializationTestClass
{
    use SerializesModels;

    /**
     * Create a fixture containing an order.
     */
    public function __construct(public Order|ModelSerializationTestCustomOrder $order)
    {
    }
}

class CollectionSerializationTestClass
{
    use SerializesModels;

    /**
     * Create a fixture containing users.
     */
    public function __construct(public Collection $users)
    {
    }
}

class CollectionRelationSerializationTestClass
{
    use SerializesModels;

    /**
     * Create a fixture containing orders.
     */
    public function __construct(public Collection $orders)
    {
    }
}

class DataValueObject
{
    /**
     * Create a value object for serialization.
     */
    public function __construct(public string|int $value = 1)
    {
    }
}
