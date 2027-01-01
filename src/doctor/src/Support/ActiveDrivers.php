<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Support;

use InvalidArgumentException;
use UnitEnum;

use function array_keys;
use function array_map;
use function array_push;
use function array_search;
use function array_slice;
use function array_unique;
use function array_values;
use function explode;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function trim;

final class ActiveDrivers
{
    /**
     * Get the concrete stores used by a cache store.
     *
     * @param list<string> $seen
     * @return list<string>
     */
    public static function cacheStores(string $store, array $seen = [], bool $locksOnly = false): array
    {
        if (($cycleStart = array_search($store, $seen, true)) !== false) {
            throw new InvalidArgumentException('Circular cache store definition detected: ' . implode(' -> ', [...array_slice($seen, $cycleStart), $store]) . '.');
        }

        $config = Configured::builtInCacheStore($store);
        if (($config['driver'] ?? null) !== 'stack') {
            return [$store];
        }

        $layers = $config['stores'] ?? null;
        if (! is_array($layers) || $layers === []) {
            throw new InvalidArgumentException("Cache stack [{$store}] requires at least one store layer.");
        }

        $active = [];
        foreach ($layers as $name => $configuration) {
            $nested = is_array($configuration) ? (string) $name : $configuration;
            $nested = $nested instanceof UnitEnum ? (string) enum_value($nested) : $nested;
            $nested ??= config()->string('cache.default');
            if (! is_string($nested) || $nested === '') {
                throw new InvalidArgumentException("Cache stack [{$store}] requires non-empty store names.");
            }

            // The manager builds every layer, but only the bottom one supplies locks.
            $stores = self::cacheStores($nested, [...$seen, $store], $locksOnly);
            if ($locksOnly) {
                $active = $stores;
            } else {
                array_push($active, ...$stores);
            }
        }

        return $locksOnly ? $active : array_values(array_unique($active));
    }

    /**
     * Get the concrete channels used by a logging channel.
     *
     * @param list<string> $seen
     * @return list<string>
     */
    public static function logChannels(string $channel, array $seen = []): array
    {
        $channel = trim($channel);

        if (in_array($channel, $seen, true)) {
            return [];
        }

        if (Configured::string("logging.channels.{$channel}.driver") !== 'stack') {
            return [$channel];
        }

        // @phpstan-ignore hypervel.untypedConfigRead (A stack accepts a comma-separated string or an array of channels.)
        $channels = config("logging.channels.{$channel}.channels");

        if (is_string($channels)) {
            $channels = explode(',', $channels);
        }

        if (! is_array($channels)) {
            return [];
        }

        $active = [];

        foreach ($channels as $nested) {
            $nested = $nested instanceof UnitEnum ? (string) enum_value($nested) : $nested;

            if (is_string($nested) && $nested !== '') {
                $active = [...$active, ...self::logChannels($nested, [...$seen, $channel])];
            }
        }

        return array_values(array_unique($active));
    }

    /**
     * Get the concrete mailers used by a mailer.
     *
     * @param list<string> $seen
     * @return list<string>
     */
    public static function mailers(string $mailer, array $seen = []): array
    {
        if (in_array($mailer, $seen, true)) {
            return [];
        }

        $configuration = Configured::array("mail.mailers.{$mailer}");
        $transport = $configuration['transport'] ?? null;

        if (! in_array($transport, ['failover', 'roundrobin'], true)) {
            return [$mailer];
        }

        $mailers = $configuration['mailers'] ?? null;

        if (! is_array($mailers)) {
            return [];
        }

        $active = [];

        foreach ($mailers as $nested) {
            if (is_string($nested) && $nested !== '') {
                $active = [...$active, ...self::mailers($nested, [...$seen, $mailer])];
            }
        }

        return array_values(array_unique($active));
    }

    /**
     * Get the concrete connections used by a queue connection.
     *
     * @param list<string> $seen
     * @return list<string>
     */
    public static function queueConnections(string $connection, array $seen = []): array
    {
        if (($cycleStart = array_search($connection, $seen, true)) !== false) {
            throw new InvalidArgumentException('Circular queue connection definition detected: ' . implode(' -> ', [...array_slice($seen, $cycleStart), $connection]) . '.');
        }

        if ($connection === 'null' || Configured::string("queue.connections.{$connection}.driver") !== 'failover') {
            return [$connection];
        }

        $active = [];

        foreach (config()->array("queue.connections.{$connection}.connections") as $nested) {
            $nested = $nested instanceof UnitEnum ? (string) enum_value($nested) : $nested;
            $nested = $nested === null || $nested === '' ? config()->string('queue.default') : $nested;
            if (! is_string($nested)) {
                throw new InvalidArgumentException("Use connection names in [queue.connections.{$connection}.connections].");
            }

            array_push($active, ...self::queueConnections($nested, [...$seen, $connection]));
        }

        return array_values(array_unique($active));
    }

    /**
     * Get the Redis connections selected by active drivers.
     *
     * @return list<string>
     */
    public static function redisConnections(): array
    {
        [$connections, $failures] = RedisConnections::resolve();

        if ($failures !== []) {
            throw new InvalidArgumentException(Details::failures($failures));
        }

        return array_map(strval(...), array_keys($connections));
    }
}
