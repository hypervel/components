<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Database\EloquentModelDecimalCastingTest;

use Brick\Math\Exception\NumberFormatException;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Schema\Blueprint;
use Hypervel\Support\Exceptions\MathException;
use Hypervel\Support\Facades\Schema;
use Hypervel\Tests\Integration\Database\DatabaseTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

use function str_repeat;

class EloquentModelDecimalCastingTest extends DatabaseTestCase
{
    protected function afterRefreshingDatabase(): void
    {
        Schema::create('test_model1', function (Blueprint $table) {
            $table->increments('id');
            $table->decimal('decimal_field_2', 8, 2)->nullable();
            $table->decimal('decimal_field_4', 8, 4)->nullable();
        });
    }

    public function testItHandlesExponent(): void
    {
        $model = new class extends Model {
            public bool $timestamps = false;

            protected array $casts = [
                'amount' => 'decimal:20',
            ];
        };

        $model->amount = 0.123456789e3;
        $this->assertSame('123.45678900000000000000', $model->amount);

        $model->amount = '0.123456789e3';
        $this->assertSame('123.45678900000000000000', $model->amount);
    }

    public function testItLimitsExponent(): void
    {
        $model = new class extends Model {
            public bool $timestamps = false;

            protected array $casts = [
                'amount' => 'decimal:2',
            ];
        };

        $model->amount = '1e-1000';
        $this->assertSame('0.00', $model->amount);

        foreach (['1e-100000000', '1E+100000000'] as $value) {
            $model->amount = $value;

            try {
                $model->amount;
                $this->fail();
            } catch (MathException $e) {
                $this->assertSame('Unable to cast value to a decimal.', $e->getMessage());
            }
        }
    }

    #[DataProvider('decimalParsingProvider')]
    public function testDecimalParsingPreservesPrecisionAndBoundsExponentExpansion(float|int|string $value, ?string $expected): void
    {
        $model = new class extends Model {
            protected array $casts = ['amount' => 'decimal:2'];
        };
        $model->amount = $value;

        if ($expected === null) {
            $this->expectException(MathException::class);
            $this->expectExceptionMessageIs('Unable to cast value to a decimal.');
            $model->toArray();

            return;
        }

        $this->assertSame($expected, $model->amount);
        $this->assertSame($expected, $model->toArray()['amount']);
    }

    /**
     * Provide decimal inputs for precision and exponent-limit checks.
     */
    public static function decimalParsingProvider(): array
    {
        return [
            'positive exponent rejected' => ['1e1001', null],
            'negative exponent rejected' => ['1E-1001', null],
            'positive boundary accepted' => ['1e1000', '1' . str_repeat('0', 1000) . '.00'],
            'negative boundary accepted' => ['1e-1000', '0.00'],
            'explicit long decimal preserved' => [str_repeat('9', 1002) . '.125', str_repeat('9', 1002) . '.13'],
            'fraction preserved' => ['1/4', '0.25'],
            'integer precision preserved' => [9007199254740993, '9007199254740993.00'],
            'float rounded only to declared scale' => [1234567890123.455, '1234567890123.46'],
            'float arithmetic rounded to declared scale' => [0.1 + 0.2, '0.30'],
            'NAN rejected without warnings' => [NAN, null],
        ];
    }

    public function testItHandlesIntegersWithUnderscores(): void
    {
        $model = new class extends Model {
            public bool $timestamps = false;

            protected array $casts = [
                'amount' => 'decimal:2',
            ];
        };

        $model->amount = 1_234.5;
        $this->assertSame('1234.50', $model->amount);
    }

    public function testItWrapsThrownExceptions(): void
    {
        $model = new class extends Model {
            public bool $timestamps = false;

            protected array $casts = [
                'amount' => 'decimal:20',
            ];
        };
        $model->amount = 'foo';

        try {
            $model->amount;
            $this->fail();
        } catch (MathException $e) {
            $this->assertSame('Unable to cast value to a decimal.', $e->getMessage());
            $this->assertInstanceOf(NumberFormatException::class, $e->getPrevious());
            $this->assertSame('Value "foo" does not represent a valid number.', $e->getPrevious()->getMessage());
        }
    }

    public function testItHandlesMissingIntegers(): void
    {
        $model = new class extends Model {
            public bool $timestamps = false;

            protected array $casts = [
                'amount' => 'decimal:2',
            ];
        };

        $model->amount = .8;
        $this->assertSame('0.80', $model->amount);

        $model->amount = '.8';
        $this->assertSame('0.80', $model->amount);
    }

    public function testItHandlesLargeNumbers(): void
    {
        $model = new class extends Model {
            public bool $timestamps = false;

            protected array $casts = [
                'amount' => 'decimal:20',
            ];
        };

        $model->amount = '0.89898989898989898989';
        $this->assertSame('0.89898989898989898989', $model->amount);

        $model->amount = '89898989898989898989';
        $this->assertSame('89898989898989898989.00000000000000000000', $model->amount);
    }

    public function testItRounds(): void
    {
        $model = new class extends Model {
            public bool $timestamps = false;

            protected array $casts = [
                'amount' => 'decimal:2',
            ];
        };

        $model->amount = '0.8989898989';
        $this->assertSame('0.90', $model->amount);
    }

    public function testItAcceptsZeroScale(): void
    {
        $model = new class extends Model {
            public bool $timestamps = false;

            protected array $casts = [
                'amount' => 'decimal:0',
            ];
        };

        $model->amount = '12.5';

        $this->assertSame('13', $model->amount);
    }

    #[DataProvider('invalidDecimalCastProvider')]
    public function testItRejectsInvalidScaleDeclarations(string $cast): void
    {
        $model = new class extends Model {
            public bool $timestamps = false;
        };
        $model->mergeCasts(['amount' => $cast]);
        $model->setRawAttributes(['amount' => '12.5']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('The decimal cast for attribute [amount] requires a non-negative integer scale.');

        $model->amount;
    }

    public static function invalidDecimalCastProvider(): array
    {
        return [
            'missing scale' => ['decimal'],
            'empty scale' => ['decimal:'],
            'non-numeric scale' => ['decimal:foo'],
            'fractional scale' => ['decimal:2.5'],
            'negative scale' => ['decimal:-2'],
            'multiple arguments' => ['decimal:2,3'],
            'out-of-range scale' => ['decimal:' . PHP_INT_MAX . '0'],
        ];
    }

    public function testItTrimsLongValues(): void
    {
        $model = new class extends Model {
            public bool $timestamps = false;

            protected array $casts = [
                'amount' => 'decimal:20',
            ];
        };

        $model->amount = '0.89898989898989898989898989898989898989898989';
        $this->assertSame('0.89898989898989898990', $model->amount);
    }

    public function testItDoesntRoundNumbers(): void
    {
        $model = new class extends Model {
            public bool $timestamps = false;

            protected array $casts = [
                'amount' => 'decimal:1',
            ];
        };

        $model->amount = '0.99';
        $this->assertSame('1.0', $model->amount);
    }

    public function testDecimalsAreCastable(): void
    {
        $user = TestModel1::create([
            'decimal_field_2' => '12',
            'decimal_field_4' => '1234',
        ]);

        $this->assertSame('12.00', $user->toArray()['decimal_field_2']);
        $this->assertSame('1234.0000', $user->toArray()['decimal_field_4']);

        $user->decimal_field_2 = 12;
        $user->decimal_field_4 = '1234';

        $this->assertSame('12.00', $user->toArray()['decimal_field_2']);
        $this->assertSame('1234.0000', $user->toArray()['decimal_field_4']);

        $this->assertFalse($user->isDirty());

        $user->decimal_field_4 = '1234.1234';
        $this->assertTrue($user->isDirty());
    }

    public function testRoundingDirection(): void
    {
        $model = new class extends Model {
            protected array $casts = [
                'amount' => 'decimal:2',
            ];
        };

        $model->amount = '0.999';
        $this->assertSame('1.00', $model->amount);

        $model->amount = '-0.999';
        $this->assertSame('-1.00', $model->amount);

        $model->amount = '0.554';
        $this->assertSame('0.55', $model->amount);

        $model->amount = '-0.554';
        $this->assertSame('-0.55', $model->amount);

        $model->amount = '0.555';
        $this->assertSame('0.56', $model->amount);

        $model->amount = '-0.555';
        $this->assertSame('-0.56', $model->amount);

        $model->amount = '0.005';
        $this->assertSame('0.01', $model->amount);

        $model->amount = '-0.005';
        $this->assertSame('-0.01', $model->amount);

        $model->amount = '0.8989898989';
        $this->assertSame('0.90', $model->amount);

        $model->amount = '-0.8989898989';
        $this->assertSame('-0.90', $model->amount);
    }
}

class TestModel1 extends Model
{
    public ?string $table = 'test_model1';

    public bool $timestamps = false;

    protected array $guarded = [];

    public array $casts = [
        'decimal_field_2' => 'decimal:2',
        'decimal_field_4' => 'decimal:4',
    ];
}
