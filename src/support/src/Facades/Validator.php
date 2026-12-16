<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

/**
 * @method static void excludeUnvalidatedArrayKeys()
 * @method static void extend(string $rule, \Closure|string $extension, string|null $message = null)
 * @method static void extendDependent(string $rule, \Closure|string $extension, string|null $message = null)
 * @method static void extendImplicit(string $rule, \Closure|string $extension, string|null $message = null)
 * @method static void fakeDnsLookups(bool $value = true)
 * @method static \Hypervel\Contracts\Container\Container|null getContainer()
 * @method static \Hypervel\Validation\PresenceVerifierInterface|null getPresenceVerifier()
 * @method static \Hypervel\Contracts\Translation\Translator getTranslator()
 * @method static void includeUnvalidatedArrayKeys()
 * @method static \Hypervel\Validation\Validator make(array<array-key, mixed> $data, array<array-key, mixed> $rules, array<array-key, array<string, array<string, string>|string>|string> $messages = [], array<array-key, string> $attributes = [])
 * @method static void replacer(string $rule, \Closure|string $replacer)
 * @method static void resolvePresenceConditionsUsing((\Closure(\Hypervel\Validation\PresenceQuery): ?\Hypervel\Validation\DatabaseConditions) $resolver)
 * @method static void resolver(\Closure $resolver)
 * @method static \Hypervel\Validation\Factory setContainer(\Hypervel\Contracts\Container\Container $container)
 * @method static void setPresenceVerifier(\Hypervel\Validation\PresenceVerifierInterface $presenceVerifier)
 * @method static array<array-key, mixed> validate(array<array-key, mixed> $data, array<array-key, mixed> $rules, array<array-key, array<string, array<string, string>|string>|string> $messages = [], array<array-key, string> $attributes = [])
 *
 * @see \Hypervel\Validation\Factory
 */
class Validator extends Facade
{
    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'validator';
    }
}
