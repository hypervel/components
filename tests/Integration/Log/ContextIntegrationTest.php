<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Log\ContextIntegrationTest;

use ErrorException;
use Hypervel\Contracts\Database\ModelIdentifier;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Foundation\Testing\RefreshDatabase;
use Hypervel\Log\Context\Repository;
use Hypervel\Testbench\Attributes\WithMigration;
use Hypervel\Testbench\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function serialize;

class User extends Model
{
    protected ?string $table = 'users';

    protected array $fillable = ['name', 'email', 'password'];
}

#[WithMigration]
class ContextIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function testItCanHydrateNull(): void
    {
        Repository::getInstance()->hydrate(null);

        $this->assertSame([], Repository::getInstance()->all());
    }

    public function testItHandlesEloquent(): void
    {
        $user = User::create(['name' => 'Tim', 'email' => 'tim@example.com', 'password' => 'secret']);

        Repository::getInstance()->add('model', $user);
        Repository::getInstance()->add('number', 55);

        $dehydrated = Repository::getInstance()->dehydrate();

        $this->assertSame([
            'data' => [
                'model' => serialize(new ModelIdentifier(User::class, $user->getKey(), [], $user->getConnectionName())),
                'number' => 'i:55;',
            ],
            'hidden' => [],
        ], $dehydrated);

        Repository::getInstance()->flush();
        $this->assertNull(Repository::getInstance()->get('model'));
        $this->assertNull(Repository::getInstance()->get('number'));

        Repository::getInstance()->hydrate($dehydrated);
        $this->assertTrue($user->is(Repository::getInstance()->get('model')));
        $this->assertNotSame($user, Repository::getInstance()->get('model'));
        $this->assertSame(55, Repository::getInstance()->get('number'));
    }

    public function testItIgnoresDeletedModelsWhenHydrating(): void
    {
        $user = User::create(['name' => 'Tim', 'email' => 'tim@example.com', 'password' => 'secret']);

        Repository::getInstance()->add('model', $user);
        Repository::getInstance()->add('number', 55);

        $dehydrated = Repository::getInstance()->dehydrate();
        $user->delete();

        Repository::getInstance()->flush();
        $this->assertNull(Repository::getInstance()->get('model'));
        $this->assertNull(Repository::getInstance()->get('number'));

        Repository::getInstance()->hydrate($dehydrated);
        $this->assertNull(Repository::getInstance()->get('model'));
        $this->assertSame(55, Repository::getInstance()->get('number'));
    }

    public function testItIgnoresDeletedModelsWithinCollectionsWhenHydrating(): void
    {
        $user = User::create(['name' => 'Tim', 'email' => 'tim@example.com', 'password' => 'secret']);

        Repository::getInstance()->add('models', User::all());
        Repository::getInstance()->add('number', 55);

        $dehydrated = Repository::getInstance()->dehydrate();
        $user->delete();

        Repository::getInstance()->flush();
        $this->assertNull(Repository::getInstance()->get('models'));
        $this->assertNull(Repository::getInstance()->get('number'));

        Repository::getInstance()->hydrate($dehydrated);
        $this->assertInstanceOf(EloquentCollection::class, Repository::getInstance()->get('models'));
        $this->assertCount(0, Repository::getInstance()->get('models'));
        $this->assertSame(55, Repository::getInstance()->get('number'));
    }

    #[TestWith(['data', 'App\MyContextClass', 'O:18:"App\MyContextClass":1:{s:5:"token";s:14:"public-api-key";}'])]
    #[TestWith(['hidden', 'App\HiddenContextItem', 'O:21:"App\HiddenContextItem":1:{s:5:"token";s:14:"hidden-api-key";}'])]
    public function testItThrowsOnIncompleteClasses(string $bucket, string $class, string $serialized): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs('Value is incomplete class: ' . $class);

        Repository::getInstance()->hydrate([$bucket => ['item' => $serialized]]);
    }

    public function testItThrowsGenericUnserializeExceptions(): void
    {
        $dehydrated = [
            'data' => [
                'model' => 'bad data',
            ],
            'hidden' => [],
        ];

        $this->expectExceptionObject(new ErrorException('unserialize(): Error at offset 0 of 8 bytes'));

        Repository::getInstance()->hydrate($dehydrated);
    }

    public function testCancellationDuringModelRestorationBypassesTheUnserializeFallback(): void
    {
        $user = User::create(['name' => 'Tim', 'email' => 'tim@example.com', 'password' => 'secret']);
        $context = Repository::getInstance();
        $payload = $context->add('model', $user)->dehydrate();
        $failure = new LogicException('Cleanup failed.', 0, new CanceledException);

        User::retrieved(static fn (): never => throw $failure);
        $context->handleUnserializeExceptionsUsing(fn (): never => $this->fail('Cancellation reached the fallback.'));

        try {
            $context->hydrate($payload);
        } catch (LogicException $exception) {
            $this->assertSame($failure, $exception);

            return;
        }

        $this->fail('Expected cancellation to interrupt hydration.');
    }

    public function testItCanHandleUnserializeExceptionsManually(): void
    {
        $dehydrated = [
            'data' => [
                'model' => 'bad data',
            ],
            'hidden' => [
                'other' => 'more bad data',
            ],
        ];

        Repository::getInstance()->handleUnserializeExceptionsUsing(
            function (Throwable $exception, string $key, string $value, bool $hidden): string {
                if ($key === 'model') {
                    $this->assertSame('bad data', $value);
                    $this->assertFalse($hidden);

                    return 'replaced value 1';
                }

                $this->assertSame('more bad data', $value);
                $this->assertTrue($hidden);

                return 'replaced value 2';
            }
        );

        Repository::getInstance()->hydrate($dehydrated);

        $this->assertSame('replaced value 1', Repository::getInstance()->get('model'));
        $this->assertSame('replaced value 2', Repository::getInstance()->getHidden('other'));
    }
}
