<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Generation\Artifacts;

use DateTimeImmutable;
use DateTimeZone;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Support\Json;
use JsonException;
use Nette\PhpGenerator\PhpNamespace;
use RuntimeException;
use stdClass;
use ValueError;

use function array_unique;
use function array_values;
use function in_array;
use function sort;

class WireGenerator
{
    /**
     * Emit the response narrowers used by this SDK and their shared exception.
     *
     * @param 'boolean'|'date'|'dateTime'|'decode'|'integer'|'list'|'number'|'object'|'scalar'|'string'|'tag' ...$methods
     * @return list<GeneratedType>
     */
    public function generate(string $namespace, SourceNode $source, string ...$methods): array
    {
        if ($methods === []) {
            return [$this->exception($namespace, $source)];
        }

        $exceptionClass = $namespace . '\Exceptions\HydrationException';
        $wireNamespace = new PhpNamespace($namespace . '\Support');
        $wireNamespace->addUse($exceptionClass);
        $wire = $wireNamespace->addClass('Wire');
        $methods = array_values(array_unique($methods));
        sort($methods, SORT_STRING);

        foreach ($methods as $name) {
            $method = $wire->addMethod($name)->setPublic()->setStatic();
            $method->addParameter($name === 'decode' ? 'json' : 'value')->setType($name === 'decode' ? 'string' : 'mixed');
            $method->addParameter('pointer')->setType('string');

            if ($name === 'decode') {
                $wireNamespace->addUse(Json::class);
                $wireNamespace->addUse(JsonException::class);
                $method->addComment('Decode JSON without changing object and list kinds.')->setReturnType('mixed');
                $method->addParameter('bigIntegersAsStrings', false)->setType('bool');
                $method->setBody(<<<'PHP'
                    try {
                        return Json::decode($json, assoc: false, flags: $bigIntegersAsStrings ? JSON_BIGINT_AS_STRING : 0);
                    } catch (JsonException $exception) {
                        throw new HydrationException('Invalid JSON at [' . $pointer . '].', previous: $exception);
                    }
                    PHP);

                continue;
            }

            if ($name === 'date' || $name === 'dateTime') {
                $wireNamespace->addUse(CarbonImmutable::class);
                $wireNamespace->addUse(DateTimeImmutable::class);
                $wireNamespace->addUse(DateTimeZone::class);
                $wireNamespace->addUse(ValueError::class);
                $description = $name === 'date' ? 'date' : 'date-time';
                $method->addComment("Read a wire {$description} without application date factories.")->setReturnType(CarbonImmutable::class);
                $format = $name === 'date' ? "'!Y-m-d'"
                    : "str_contains(\$value, '.') ? '!Y-m-d\\TH:i:s.uP' : '!Y-m-d\\TH:i:sP'";
                $value = $name === 'date' ? '$value' : "str_replace(['t', 'z'], ['T', 'Z'], \$value)";
                $precision = $name === 'date' ? '' : <<<'PHP'
                    // RFC 3339 permits finer fractions than PHP's microsecond precision.
                    /** @var string $value */
                    $value = preg_replace('/(\.[0-9]{6})[0-9]+/', '$1', $value);
                    PHP . "\n\n";
                $method->setBody(<<<PHP
                    if (! is_string(\$value)) {
                        throw new HydrationException('Expected {$description} string at [' . \$pointer . '].');
                    }

                    {$precision}try {
                        \$date = DateTimeImmutable::createFromFormat({$format}, {$value}, new DateTimeZone('UTC'));
                    } catch (ValueError \$exception) {
                        throw new HydrationException('Invalid {$description} at [' . \$pointer . '].', previous: \$exception);
                    }

                    \$errors = DateTimeImmutable::getLastErrors();

                    if (\$date === false || (\$errors !== false && (\$errors['warning_count'] !== 0 || \$errors['error_count'] !== 0))) {
                        throw new HydrationException('Invalid {$description} at [' . \$pointer . '].');
                    }

                    return CarbonImmutable::instance(\$date);
                    PHP);

                continue;
            }

            [$returnType, $description, $condition, $result] = match ($name) {
                'object' => [stdClass::class, 'object', '$value instanceof stdClass', '$value'],
                'list' => ['array', 'list', 'is_array($value) && array_is_list($value)', '$value'],
                'string' => ['string', 'string', 'is_string($value)', '$value'],
                'boolean' => ['bool', 'boolean', 'is_bool($value)', '$value'],
                'number' => ['float', 'finite number', 'is_int($value) || (is_float($value) && is_finite($value))', '(float) $value'],
                'integer' => ['int', 'integer', 'is_int($value) || (is_float($value) && is_finite($value) && abs($value) <= 9_007_199_254_740_991 && floor($value) === $value)', '(int) $value'],
                'tag' => ['string', 'discriminator tag', 'is_string($value) || is_int($value) || is_bool($value) || (is_float($value) && is_finite($value))', 'is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR)'],
                'scalar' => ['bool|float|int|string|null', 'finite scalar', '$value === null || is_string($value) || is_int($value) || is_bool($value) || (is_float($value) && is_finite($value))', '$value'],
            };
            $method->addComment("Require a wire {$description} at the given pointer.")->setReturnType($returnType);

            if ($name === 'object') {
                $wireNamespace->addUse(stdClass::class);
            } elseif ($name === 'list') {
                $method->addComment('@return list<mixed>');
            }

            $negative = in_array($name, ['object', 'string', 'boolean'], true) ? '! ' . $condition : '! (' . $condition . ')';
            $method->setBody("if ({$negative}) {\n    throw new HydrationException('Expected {$description} at [' . \$pointer . '].');\n}\n\nreturn {$result};");
        }

        return [
            $this->exception($namespace, $source),
            new GeneratedType(ArtifactKind::Support, $namespace . '\Support\Wire', 'Support/Wire.php', $wireNamespace, $wire, $source),
        ];
    }

    /**
     * Emit the hydration error even when conversion needs no shared narrowers.
     */
    public function exception(string $namespace, SourceNode $source): GeneratedType
    {
        $scope = new PhpNamespace($namespace . '\Exceptions');
        $scope->addUse(RuntimeException::class);
        $type = $scope->addClass('HydrationException')->setExtends(RuntimeException::class);

        return new GeneratedType(ArtifactKind::Exception, $namespace . '\Exceptions\HydrationException', 'Exceptions/HydrationException.php', $scope, $type, $source);
    }
}
