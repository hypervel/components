<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Attributes;

use Attribute;
use Closure;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Database\ConnectionInterface;
use Hypervel\Support\Facades\DB;
use Hypervel\Testbench\Contracts\Attributes\Actionable;
use InvalidArgumentException;

use function array_key_exists;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function sprintf;
use function trim;
use function version_compare;

/**
 * Skips the test if the required database driver is not configured.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class RequiresDatabase implements Actionable
{
    /**
     * @var array<string, null|array{string, string}>
     */
    private readonly array $requirements;

    /**
     * Determine if currently the default connection.
     */
    public readonly ?bool $default;

    /**
     * Construct a new attribute.
     *
     * @param array<array-key, string>|string $driver Driver names or driver => version requirement pairs
     * @param null|string $versionRequirement Optional version requirement (e.g., ">=8.0")
     * @param null|string $connection Optional connection name to check
     * @param null|bool $default Whether to check the default connection
     */
    public function __construct(
        public readonly array|string $driver,
        public readonly ?string $versionRequirement = null,
        public readonly ?string $connection = null,
        ?bool $default = null
    ) {
        if ($connection === null && is_string($driver)) {
            $default = true;
        }

        $this->default = $default;

        if (is_array($driver) && $default === true) {
            throw new InvalidArgumentException('Unable to validate default connection when given an array of database drivers');
        }

        if (is_array($driver) && $versionRequirement !== null) {
            throw new InvalidArgumentException('Specify version requirements per driver when using an array.');
        }

        if ($driver === []) {
            throw new InvalidArgumentException('Specify at least one database driver.');
        }

        $requirements = [];

        foreach ((array) $driver as $key => $value) {
            $name = is_int($key) ? $value : $key;
            $constraint = is_int($key) ? $versionRequirement : $value;

            if (! is_string($name) || trim($name) === '' || array_key_exists($name, $requirements)) {
                throw new InvalidArgumentException('Database driver names must be non-empty and unique.');
            }

            if (is_int($key) && $constraint === null) {
                $requirements[$name] = null;

                continue;
            }

            if (! is_string($constraint) || ! preg_match('/\A\s*(<=|>=|<>|!=|==|[<>=])?\s*(\d+(?:\.\d+)*(?:-?(?:dev|alpha|beta|rc)(?:\.?\d+)?)?)\s*\z/i', $constraint, $matches)) {
                throw new InvalidArgumentException("Invalid version requirement for database driver [{$name}].");
            }

            $requirements[$name] = [$matches[1] ?: '>=', $matches[2]];
        }

        $this->requirements = $requirements;
    }

    /**
     * Handle the attribute.
     *
     * @param null|Closure(ConnectionInterface):void $prepareDatabase called when the driver matches, before checking its version
     */
    public function handle(ApplicationContract $app, Closure $action, ?Closure $prepareDatabase = null): mixed
    {
        $connection = DB::connection($this->connection);

        $driver = $connection->getDriverName();

        if (! array_key_exists($driver, $this->requirements)) {
            $drivers = [];
            foreach ($this->requirements as $name => $version) {
                $drivers[] = $version === null ? $name : $name . ':' . implode('', $version);
            }

            $required = is_string($this->driver) && $this->default ? $this->driver : '[' . implode('/', $drivers) . ']';
            $action('markTestSkipped', [sprintf('Requires %s to be configured for "%s" database connection', $required, $connection->getName())]);

            return null;
        }

        // Creating the worker database purges the connection, so resolve it again before checking its version.
        if ($prepareDatabase !== null) {
            $prepareDatabase($connection);
            $connection = DB::connection($this->connection);
        }

        $version = $this->requirements[$driver];
        if ($version !== null) {
            [$operator, $required] = $version;
            if (! version_compare($connection->getServerVersion(), $required, $operator)) {
                $action('markTestSkipped', [sprintf('Requires %s:%s%s to be configured for "%s" database connection', $driver, $operator, $required, $connection->getName())]);
            }
        }

        return null;
    }
}
