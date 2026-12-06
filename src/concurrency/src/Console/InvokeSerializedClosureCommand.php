<?php

declare(strict_types=1);

namespace Hypervel\Concurrency\Console;

use Error;
use Exception;
use Hypervel\Concurrency\SerializedClosureResult;
use Hypervel\Console\Command;
use Hypervel\Support\Env;
use ReflectionClass;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function addcslashes;
use function base64_decode;
use function base64_encode;
use function bin2hex;
use function hash_hmac;
use function in_array;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_check_encoding;
use function putenv;
use function random_bytes;
use function serialize;
use function unserialize;

#[AsCommand(name: 'invoke-serialized-closure')]
class InvokeSerializedClosureCommand extends Command
{
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION;

    protected ?string $signature = 'invoke-serialized-closure {code? : The serialized closure}';

    protected string $description = 'Invoke the given serialized closure';

    protected bool $hidden = true;

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $key = $this->pullEnvelopeKey();

        try {
            // The parent process decodes this envelope, so console formatting must not alter it.
            $this->output->write($this->frameEnvelope($key, json_encode([
                'successful' => true,
                // Serialized results can contain bytes that JSON cannot carry as UTF-8.
                'result' => base64_encode(serialize(
                    $this->hypervel->call($this->resolveSerializedClosure())
                )),
            ], JSON_THROW_ON_ERROR)), false, OutputInterface::OUTPUT_RAW);
        } catch (Throwable $exception) {
            try {
                report($exception);
            } catch (Throwable) {
                // The response envelope remains the authoritative failure transport.
            }

            try {
                $parameters = $this->extractExceptionParameters($exception);

                // UTF-8 substitution would rewrite the class into a different,
                // nonexistent name, so degrade it like any unreconstructible type.
                if ($parameters !== null && ! mb_check_encoding($exception::class, 'UTF-8')) {
                    $parameters = null;
                }

                if ($parameters !== null) {
                    // Named arguments must survive JSON without changing types or nested state.
                    // This subtree is one container shallower than the envelope decoded at native depth 513.
                    $encodedParameters = json_encode($parameters, self::JSON_FLAGS);

                    if (json_decode($encodedParameters, true, 512, JSON_THROW_ON_ERROR) !== $parameters) {
                        $parameters = null;
                    }
                }

                $exceptionClass = $exception::class;

                if ($parameters === null) {
                    $exceptionClass = RuntimeException::class;
                    $parameters = ['message' => $exception->getMessage()];
                }

                $payload = json_encode([
                    'successful' => false,
                    'exception' => $exceptionClass,
                    'message' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                    'parameters' => $parameters,
                ], self::JSON_FLAGS);
            } catch (Throwable) {
                $exceptionClass = addcslashes($exception::class, "\0..\37\177..\377");
                $message = "Concurrent task failed with [{$exceptionClass}]; its exception details could not be encoded.";

                $payload = json_encode([
                    'successful' => false,
                    'exception' => RuntimeException::class,
                    'message' => $message,
                    'parameters' => ['message' => $message],
                ], JSON_THROW_ON_ERROR);
            }

            $this->output->write($this->frameEnvelope($key, $payload), false, OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }

    /**
     * Get the envelope key passed by the parent process and remove it from the environment.
     */
    protected function pullEnvelopeKey(): string
    {
        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (the parent passes a one-use result authentication key through the child process environment)
        $key = Env::get(SerializedClosureResult::KEY_ENVIRONMENT_VARIABLE);

        Env::deleteMany([SerializedClosureResult::KEY_ENVIRONMENT_VARIABLE]);
        // Clear the native environment even when Env's putenv adapter is disabled.
        putenv(SerializedClosureResult::KEY_ENVIRONMENT_VARIABLE);

        return is_string($key) && $key !== '' ? $key : bin2hex(random_bytes(32));
    }

    /**
     * Frame the given result payload with a marker and an HMAC signature.
     */
    protected function frameEnvelope(#[SensitiveParameter] string $key, string $payload): string
    {
        $encoded = base64_encode($payload);
        $signature = hash_hmac('sha256', $encoded, $key);

        return "\n" . SerializedClosureResult::ENVELOPE_MARKER . "{$encoded}@@{$signature}@@\n";
    }

    /**
     * Resolve the serialized closure from the command input or environment.
     */
    protected function resolveSerializedClosure(): callable
    {
        return match (true) {
            is_string($code = $this->argument('code')) && $code !== '' => unserialize($code),
            // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (the parent transports the serialized task through the child process environment)
            is_string($code = Env::get('HYPERVEL_INVOKABLE_CLOSURE')) => unserialize(base64_decode($code)),
            default => static fn () => null,
        };
    }

    /**
     * Extract reconstructible constructor parameters from the exception.
     *
     * Inaccessible optional state is replaced with declared defaults to preserve
     * the exception type, so messages derived from that state may differ from
     * the original exception sent through the best-effort reporter above.
     *
     * @return null|array<string, mixed>
     */
    protected function extractExceptionParameters(Throwable $exception): ?array
    {
        $reflection = new ReflectionClass($exception);
        $constructor = $reflection->getConstructor();

        if (
            $constructor === null
            || in_array($constructor->getDeclaringClass()->getName(), [Exception::class, Error::class], true)
        ) {
            return ['message' => $exception->getMessage()];
        }

        $parameters = [];

        foreach ($constructor->getParameters() as $parameter) {
            // A same-named array property is one value, not the original variadic argument pack.
            if ($parameter->isVariadic()) {
                continue;
            }

            $name = $parameter->getName();

            if ($reflection->hasProperty($name)) {
                $property = $reflection->getProperty($name);

                if ($property->isPublic() && $property->isInitialized($exception)) {
                    $parameters[$name] = $property->getValue($exception);

                    continue;
                }
            }

            if ($parameter->isDefaultValueAvailable()) {
                $parameters[$name] = $parameter->getDefaultValue();

                continue;
            }

            if ($parameter->isOptional()) {
                continue;
            }

            return null;
        }

        return $parameters;
    }
}
