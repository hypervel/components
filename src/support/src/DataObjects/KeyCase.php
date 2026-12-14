<?php

declare(strict_types=1);

namespace Hypervel\Support\DataObjects;

use Hypervel\Support\Str;

enum KeyCase implements KeyMapper
{
    case Camel;
    case Kebab;
    case Lower;
    case Snake;
    case Studly;
    case Upper;

    /**
     * Map a property name to its external key.
     */
    public function map(string $name): string
    {
        return match ($this) {
            self::Camel => Str::camel($name),
            self::Kebab => Str::kebab($name),
            self::Lower => Str::lower($name),
            self::Snake => Str::snake($name),
            self::Studly => Str::studly($name),
            self::Upper => Str::upper($name),
        };
    }
}
