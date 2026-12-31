<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Hypervel\Support\Collection;
use Hypervel\Support\Redactor;
use Hypervel\Tests\TestCase;
use JsonSerializable;
use RuntimeException;
use SensitiveParameter;
use Swoole\Coroutine\CanceledException;
use Throwable;

use function is_array;
use function trim;

class RedactorPropertiesTest extends TestCase
{
    public function testInspectionDoesNotInvokeGettersOrExposeMaskedBackingValues(): void
    {
        $target = new class {
            public static string $shared = 'shared';

            public string $token = 'secret' {
                get => $this->token === '' ? '' : '[hidden]';
            }

            public string $computed {
                get => throw new RuntimeException('The getter must not run.');
            }

            public string $name {
                set => trim($value);
            }
        };

        $target->name = ' example ';

        $this->assertSame(['name' => 'example'], (new Redactor)->properties($target));
    }

    public function testNestedObjectStateRoundTripsAtTheMaximumNestingDepth(): void
    {
        $nested = $this->nestedValue(511);
        $target = new PropertyTarget((object) ['nested' => $nested]);

        $properties = (new Redactor)->properties($target);

        $this->assertSame($nested, $properties['value']['nested']);
    }

    public function testSnapshotsDescribeNonFiniteNumbersAndLeaveEncodingToStorage(): void
    {
        $properties = (new Redactor)->properties(new PropertyTarget([
            'number' => NAN,
            'text' => "invalid\xB1",
            'object' => (object) ['number' => INF],
        ]));

        $this->assertSame([
            'number' => 'NaN',
            'text' => "invalid\xB1",
            'object' => ['number' => 'INF'],
        ], $properties['value']);
    }

    public function testValuesBeyondTheJsonNestingLimitAreOmitted(): void
    {
        $properties = (new Redactor)->properties(new PropertyTarget($this->nestedValue(513)));

        $value = $properties['value'];
        while (is_array($value)) {
            $value = $value['value'];
        }

        $this->assertSame('OMITTED', $value);
    }

    public function testOpaqueObjectsAreSummarizedWithoutCallingSerializers(): void
    {
        $properties = (new Redactor)->properties(new PropertyTarget(new ThrowingJsonSerializable));

        $this->assertSame(ThrowingJsonSerializable::class, $properties['value']);
    }

    public function testParentPrivatePropertiesAreExtractedUnderTheirDeclaringClassWhenTheirNameIsTaken(): void
    {
        $properties = (new Redactor)->properties(new PrivatePropertyChildTarget);

        $this->assertSame([
            'label' => 'public label',
            'value' => 'child',
            'password' => Redactor::REDACTED,
            PrivatePropertyParentTarget::class . '::$label' => Redactor::REDACTED,
            PrivatePropertyParentTarget::class . '::$value' => 'parent',
            PrivatePropertyParentTarget::class . '::$password' => Redactor::REDACTED,
            'parentOnly' => 'parent only',
        ], $properties);
    }

    public function testSerializationCancellationEscapesInsteadOfPurgingTheValue(): void
    {
        $failure = new RuntimeException('Serialization cleanup failed.', previous: new CanceledException);
        $caught = null;

        try {
            (new Redactor)->properties(new PropertyTarget(new class($failure) extends Collection {
                public function __construct(private Throwable $failure)
                {
                }

                public function all(): array
                {
                    throw $this->failure;
                }
            }));
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertSame($failure, $caught);
    }

    private function nestedValue(int $depth): array
    {
        $value = 'leaf';

        for ($index = 0; $index < $depth; ++$index) {
            $value = ['value' => $value];
        }

        return $value;
    }
}

class PropertyTarget
{
    public function __construct(public mixed $value)
    {
    }
}

class PrivatePropertyParentTarget
{
    public function __construct(#[SensitiveParameter] private string $label = 'secret')
    {
    }

    private string $value = 'parent';

    private string $password = 'private';

    private string $parentOnly = 'parent only';
}

class PrivatePropertyChildTarget extends PrivatePropertyParentTarget
{
    public string $label = 'public label';

    private string $value = 'child';

    private string $password = 'private';
}

class ThrowingJsonSerializable implements JsonSerializable
{
    public function jsonSerialize(): mixed
    {
        throw new RuntimeException('Serialization failed.');
    }
}
