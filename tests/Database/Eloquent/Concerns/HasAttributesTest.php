<?php

declare(strict_types=1);

namespace Hypervel\Tests\Database\Eloquent\Concerns;

use Hypervel\Contracts\Database\Eloquent\Castable;
use Hypervel\Contracts\Database\Eloquent\CastsAttributes;
use Hypervel\Database\Eloquent\Concerns\HasUuids;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Support\ClassInvoker;
use Hypervel\Testbench\TestCase;
use ReflectionProperty;
use Stringable;
use WeakReference;

use function strtolower;
use function strtoupper;

class HasAttributesTest extends TestCase
{
    public function testGetCastsIncludesCastsMethodForIncrementingModels(): void
    {
        $model = new HasAttributesIncrementingModel;

        $casts = $model->getCasts();

        $this->assertArrayHasKey('id', $casts);
        $this->assertArrayHasKey('data', $casts);
        $this->assertSame('array', $casts['data']);
    }

    public function testGetCastsIncludesCastsMethodForNonIncrementingModels(): void
    {
        $model = new HasAttributesUuidModel;

        $casts = $model->getCasts();

        $this->assertArrayHasKey('data', $casts);
        $this->assertSame('array', $casts['data']);
    }

    public function testGetCastsMergesPropertyAndMethodForNonIncrementingModels(): void
    {
        $model = new HasAttributesMixedCastsModel;

        $casts = $model->getCasts();

        // From $casts property
        $this->assertArrayHasKey('config', $casts);
        $this->assertSame('array', $casts['config']);

        // From casts() method
        $this->assertArrayHasKey('data', $casts);
        $this->assertSame('array', $casts['data']);
    }

    public function testResolveCasterClassReturnsSameInstanceOnSubsequentCalls(): void
    {
        $model = new CasterCacheModel;
        $invoker = new ClassInvoker($model);

        $first = $invoker->resolveCasterClass('data');
        $second = $invoker->resolveCasterClass('data');

        $this->assertSame($first, $second);
    }

    public function testResolveCasterClassCachesPerModelClass(): void
    {
        $modelA = new CasterCacheModel;
        $modelB = new CasterCacheModelB;

        $casterA = (new ClassInvoker($modelA))->resolveCasterClass('data');
        $casterB = (new ClassInvoker($modelB))->resolveCasterClass('data');

        // Same caster class, but different cache entries per model class,
        // so they are distinct instances.
        $this->assertInstanceOf(UppercaseCaster::class, $casterA);
        $this->assertInstanceOf(UppercaseCaster::class, $casterB);
        $this->assertNotSame($casterA, $casterB);
    }

    public function testResolveCasterClassCachesCasterWithArguments(): void
    {
        $model = new CasterCacheWithArgumentsModel;
        $invoker = new ClassInvoker($model);

        $first = $invoker->resolveCasterClass('amount');
        $second = $invoker->resolveCasterClass('amount');

        $this->assertInstanceOf(ParameterizedCaster::class, $first);
        $this->assertSame($first, $second);
        $this->assertSame(['2'], $first->arguments);

        $this->assertSame($first, (new ClassInvoker(new CasterCacheWithArgumentsModel))->resolveCasterClass('amount'));
        Model::flushCasterCache();

        $fresh = (new ClassInvoker(new CasterCacheWithArgumentsModel))->resolveCasterClass('amount');
        $this->assertNotSame($first, $fresh);
        $this->assertSame($fresh, $invoker->resolveCasterClass('amount'));
    }

    public function testRuntimeCastArgumentsDoNotAccumulateInTheWorker(): void
    {
        $types = new ReflectionProperty(Model::class, 'castTypeCache');
        $before = $types->getValue();

        foreach ([3, 4] as $scale) {
            $model = (new CasterCacheWithArgumentsModel)->mergeCasts([
                'amount' => [ParameterizedCaster::class, $scale],
                'price' => "decimal:{$scale}",
                'starts_at' => "datetime:Y-m-d H:i:s.{$scale}",
            ])->setRawAttributes(['amount' => '1.25']);

            $this->assertSame('1.25', $model->amount);
            $this->assertTrue($model->hasCast('price', 'decimal'));
            $this->assertTrue($model->hasCast('starts_at', 'custom_datetime'));
            $caster = WeakReference::create((new ClassInvoker($model))->resolveCasterClass('amount'));
            unset($model);
            $this->assertNull($caster->get());
        }

        $this->assertSame($before, $types->getValue());
    }

    public function testChangingAReferenceCannotMakeARuntimeCastLookDeclared(): void
    {
        $first = new class extends Model {
            public string $type = 'int';

            /**
             * Declare the same cast on every new model.
             */
            protected function casts(): array
            {
                return ['price' => &$this->type];
            }
        };

        $first->type = 'decimal:3';
        $second = (new $first)->mergeCasts(['price' => 'decimal:3']);

        $this->assertTrue($second->hasCast('price', 'decimal'));
        $this->assertArrayNotHasKey('decimal:3', (new ReflectionProperty(Model::class, 'castTypeCache'))->getValue());
    }

    public function testOnlyDeclaredCastsAreSharedWhenTheConstructorChangesACast(): void
    {
        $cast = new class implements Stringable {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;

                return ParameterizedCaster::class . ':5';
            }
        };
        $model = new class($cast) extends CasterCacheWithArgumentsModel {
            public function __construct(private Stringable $cast)
            {
                $this->casts['amount'] = ParameterizedCaster::class . ':3';
                parent::__construct();
            }

            protected function casts(): array
            {
                return ['price' => $this->cast];
            }
        };

        $invoker = new ClassInvoker($model);
        $this->assertSame(1, $cast->calls);
        $this->assertSame(['3'], $invoker->resolveCasterClass('amount')->arguments);
        $this->assertNotSame($invoker->resolveCasterClass('amount'), $invoker->resolveCasterClass('amount'));
        $this->assertSame($invoker->resolveCasterClass('price'), $invoker->resolveCasterClass('price'));
    }

    public function testRuntimeClassCastsReuseOnlyCanonicalNames(): void
    {
        $model = (new CasterCacheWithArgumentsModel)->mergeCasts(['data' => UppercaseCaster::class]);
        $invoker = new ClassInvoker($model);
        $this->assertSame($invoker->resolveCasterClass('data'), $invoker->resolveCasterClass('data'));

        $model->mergeCasts(['data' => strtolower(UppercaseCaster::class)]);
        $this->assertSame('HELLO', $model->setRawAttributes(['data' => 'hello'])->data);
        $this->assertNotSame($invoker->resolveCasterClass('data'), $invoker->resolveCasterClass('data'));
    }

    public function testResolveCasterClassCachesDifferentCastTypesSeparately(): void
    {
        $model = new CasterCacheMultipleCastsModel;
        $invoker = new ClassInvoker($model);

        $dataCaster = $invoker->resolveCasterClass('data');
        $amountCaster = $invoker->resolveCasterClass('amount');

        $this->assertInstanceOf(UppercaseCaster::class, $dataCaster);
        $this->assertInstanceOf(ParameterizedCaster::class, $amountCaster);
        $this->assertNotSame($dataCaster, $amountCaster);
    }

    public function testResolveCasterClassCachesCastableClass(): void
    {
        $model = new CasterCacheCastableModel;
        $invoker = new ClassInvoker($model);

        $first = $invoker->resolveCasterClass('data');
        $second = $invoker->resolveCasterClass('data');

        $this->assertInstanceOf(UppercaseCaster::class, $first);
        $this->assertSame($first, $second);
    }

    public function testResolveCasterClassCachesCastableReturningObject(): void
    {
        $model = new CasterCacheCastableObjectModel;
        $invoker = new ClassInvoker($model);

        $first = $invoker->resolveCasterClass('data');
        $second = $invoker->resolveCasterClass('data');

        $this->assertInstanceOf(UppercaseCaster::class, $first);
        $this->assertSame($first, $second);
    }
}

class HasAttributesIncrementingModel extends Model
{
    protected ?string $table = 'test_models';

    protected function casts(): array
    {
        return [
            'data' => 'array',
        ];
    }
}

class HasAttributesUuidModel extends Model
{
    use HasUuids;

    protected ?string $table = 'test_models';

    protected function casts(): array
    {
        return [
            'data' => 'array',
        ];
    }
}

class HasAttributesMixedCastsModel extends Model
{
    use HasUuids;

    protected ?string $table = 'test_models';

    protected array $casts = [
        'config' => 'array',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
        ];
    }
}

class UppercaseCaster implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return strtoupper((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value;
    }
}

class ParameterizedCaster implements CastsAttributes
{
    /** @var string[] */
    public array $arguments;

    public function __construct(string ...$arguments)
    {
        $this->arguments = $arguments;
    }

    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value;
    }
}

class CastableUppercase implements Castable
{
    public static function castUsing(array $arguments): string
    {
        return UppercaseCaster::class;
    }
}

class CastableUppercaseObject implements Castable
{
    public static function castUsing(array $arguments): CastsAttributes
    {
        return new UppercaseCaster;
    }
}

class CasterCacheModel extends Model
{
    protected ?string $table = 'test_models';

    protected array $casts = [
        'data' => UppercaseCaster::class,
    ];
}

class CasterCacheModelB extends Model
{
    protected ?string $table = 'test_models';

    protected array $casts = [
        'data' => UppercaseCaster::class,
    ];
}

class CasterCacheWithArgumentsModel extends Model
{
    protected ?string $table = 'test_models';

    protected array $casts = [
        'amount' => ParameterizedCaster::class . ':2',
    ];
}

class CasterCacheMultipleCastsModel extends Model
{
    protected ?string $table = 'test_models';

    protected array $casts = [
        'data' => UppercaseCaster::class,
        'amount' => ParameterizedCaster::class . ':2',
    ];
}

class CasterCacheCastableModel extends Model
{
    protected ?string $table = 'test_models';

    protected array $casts = [
        'data' => CastableUppercase::class,
    ];
}

class CasterCacheCastableObjectModel extends Model
{
    protected ?string $table = 'test_models';

    protected array $casts = [
        'data' => CastableUppercaseObject::class,
    ];
}
