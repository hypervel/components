<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Foundation\Concerns;

use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Support\Arr;
use Hypervel\Support\Collection;
use Hypervel\Support\Str;
use Hypervel\Testbench\Foundation\Env;
use InvalidArgumentException;

use function ctype_digit;
use function is_null;
use function is_string;
use function var_export;

trait HandlesDatabaseConnections
{
    /**
     * Allow database connection settings to be overridden by driver-specific env vars.
     *
     * @throws InvalidArgumentException
     */
    final protected function usesDatabaseConnectionsEnvironmentVariables(Repository $config, string $driver, string $keyword): void
    {
        $keyword = Str::upper($keyword);

        /** @var array<string, array{env: array<int, string>|string, rules?: null|(Closure(mixed): bool)}> $options */
        $options = [
            'url' => ['env' => 'URL'],
            'host' => ['env' => 'HOST'],
            'port' => ['env' => 'PORT'],
            'database' => ['env' => ['DB', 'DATABASE']],
            'username' => ['env' => ['USER', 'USERNAME']],
            'password' => ['env' => 'PASSWORD', 'rules' => static fn ($value): bool => is_null($value) || is_string($value)],
            'collation' => ['env' => 'COLLATION', 'rules' => static fn ($value): bool => is_null($value) || is_string($value)],
        ];

        $config->set(
            (new Collection($options))
                ->when($driver === 'pgsql', static fn (Collection $options): Collection => $options->put('schema', ['env' => 'SCHEMA']))
                ->mapWithKeys(static function (array $options, string $key) use ($driver, $keyword, $config): array {
                    $name = "database.connections.{$driver}.{$key}";

                    if ($key === 'port') {
                        /** @var string $environmentSuffix */
                        $environmentSuffix = $options['env'];
                        $environmentVariable = "{$keyword}_{$environmentSuffix}";
                        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (builds database configuration from the environment, as a config file does)
                        $port = Env::get($environmentVariable);

                        if ($port === null || $port === '') {
                            // @phpstan-ignore hypervel.untypedConfigRead (The original database port can be a number, a string, or null.)
                            return [$name => $config->get($name)];
                        }

                        // Environment adapters return strings. Accept only exact decimal digits so a
                        // malformed override cannot silently fall back to DB_PORT and select another server.
                        if (! is_string($port)
                            || ! ctype_digit($port)
                            || (int) $port < 1
                            || (int) $port > 65535
                        ) {
                            throw new InvalidArgumentException(
                                "Environment variable [{$environmentVariable}] must be a decimal port between 1 and 65535; "
                                . var_export($port, true)
                                . ' given.'
                            );
                        }

                        return [$name => (int) $port];
                    }

                    /** @var mixed $configuration */
                    $configuration = (new Collection(Arr::wrap($options['env'])))
                        // @phpstan-ignore hypervel.noEnvCallsOutsideOfConfig (builds database configuration from the environment, as a config file does)
                        ->transform(static fn (string $value): mixed => Env::get("{$keyword}_{$value}"))
                        ->first(
                            $options['rules'] ?? static fn ($value): bool => ! empty($value) && is_string($value)
                        ) ?? $config->get($name); // @phpstan-ignore hypervel.untypedConfigRead (An absent environment override preserves the original field type.)

                    return [$name => $configuration];
                })->all(),
        );
    }
}
