<?php

declare(strict_types=1);

namespace Hypervel\Tests\JmesPath;

use Hypervel\JmesPath\Exceptions\EvaluationException;
use Hypervel\JmesPath\Exceptions\ExpressionBudgetExceededException;
use Hypervel\JmesPath\Exceptions\InvalidExpressionException;
use Hypervel\JmesPath\Exceptions\SyntaxErrorException;
use Hypervel\JmesPath\Expression;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function abs;
use function array_is_list;
use function array_key_exists;
use function array_map;
use function basename;
use function floor;
use function get_object_vars;
use function glob;
use function implode;
use function is_array;
use function is_float;
use function json_decode;
use function ksort;
use function sprintf;

/**
 * Runs the JMESPath compliance cases from mtdowling/jmespath.php in both representations.
 */
class ComplianceTest extends TestCase
{
    /**
     * Object-mode results for cases whose fixture treats an empty array as an empty object.
     *
     * jmespath.php adapted these to associative decoding, where `[]` is both; as JSON, `*` of an array is null.
     */
    protected const array OBJECT_MODE_RESULTS = [
        'syntax.json suite 15 case 0 (object)' => null,
        'syntax.json suite 15 case 2 (object)' => [null],
    ];

    #[DataProvider('complianceProvider')]
    public function testMatchesTheComplianceCases(
        mixed $given,
        string $expression,
        mixed $expected,
        ?string $error,
        bool $associative,
    ): void {
        if ($error === null) {
            $this->assertSame(
                self::normalize($expected),
                self::normalize(Expression::compile($expression, associative: $associative)->search($given)),
            );

            return;
        }

        $exception = null;

        try {
            Expression::compile($expression, associative: $associative)->search($given);
        } catch (InvalidExpressionException|EvaluationException $exception) {
        }

        $this->assertNotNull($exception, "The [{$error}] case was accepted.");
        $this->assertNotInstanceOf(ExpressionBudgetExceededException::class, $exception);

        if ($exception instanceof InvalidExpressionException) {
            $message = implode(' ', $exception->messages());
            match ($error) {
                'syntax' => $this->assertInstanceOf(SyntaxErrorException::class, $exception->getPrevious()),
                'invalid-value' => $this->assertStringContainsString('slice step may not be zero', $message),
                'invalid-arity' => $this->assertStringContainsString('] requires ', $message),
                'unknown-function' => $this->assertStringContainsString('] is not supported', $message),
                default => $this->fail("Unexpected compile error for [{$error}]: {$message}"),
            };

            return;
        }

        match ($error) {
            'undefined-variable' => $this->assertStringStartsWith('Undefined variable: $', $exception->getMessage()),
            'invalid-type' => $this->assertMatchesRegularExpression('/^(?:Argument|The expression in argument) \d+ of .* must /', $exception->getMessage()),
            default => $this->fail("Unexpected evaluation error for [{$error}]: {$exception->getMessage()}"),
        };
    }

    /**
     * Return every compliance case, decoded as associative arrays and as objects.
     *
     * @return iterable<string, array{mixed, string, mixed, null|string, bool}>
     */
    public static function complianceProvider(): iterable
    {
        foreach (glob(__DIR__ . '/Fixtures/compliance/*.json') ?: [] as $path) {
            $contents = (string) file_get_contents($path);

            foreach ([true, false] as $associative) {
                $suites = json_decode($contents, $associative, flags: JSON_THROW_ON_ERROR);
                $mode = $associative ? 'associative' : 'object';

                foreach ($suites as $suiteIndex => $suite) {
                    $suite = (array) $suite;

                    foreach ($suite['cases'] as $caseIndex => $case) {
                        $case = (array) $case;
                        $name = sprintf('%s suite %d case %d (%s)', basename($path), $suiteIndex, $caseIndex, $mode);

                        yield $name => [
                            $suite['given'],
                            $case['expression'],
                            array_key_exists($name, self::OBJECT_MODE_RESULTS)
                                ? self::OBJECT_MODE_RESULTS[$name]
                                : $case['result'] ?? null,
                            $case['error'] ?? null,
                            $associative,
                        ];
                    }
                }
            }
        }
    }

    /**
     * Normalize a JSON value so objects compare without key order and whole numbers without their PHP type.
     */
    protected static function normalize(mixed $value): mixed
    {
        // A whole float in integer range becomes that integer; integers stay exact.
        if (is_float($value) && floor($value) === $value && abs($value) < 2 ** 63) {
            return (int) $value;
        }

        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        } elseif (! is_array($value) || array_is_list($value)) {
            return is_array($value) ? array_map(self::normalize(...), $value) : $value;
        }

        ksort($value, SORT_STRING);

        return ['object' => array_map(self::normalize(...), $value)];
    }
}
