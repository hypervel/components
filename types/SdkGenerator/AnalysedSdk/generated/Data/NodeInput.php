<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Fixtures\AnalysedSdk\Data;

use Hypervel\Data\Data;
use Hypervel\Data\Optional;
use InvalidArgumentException;
use stdClass;

class NodeInput extends Data
{
    /**
     * Create the data object.
     */
    public function __construct(
        public string $name,
        public NodeInput|Optional|null $next = new Optional,
    ) {
    }

    /**
     * Serialize provider fields independently of application transformations.
     */
    public function toWire(string $pointer = ''): stdClass
    {
        $data = [];

        $data['name'] = $this->name;

        if (! $this->next instanceof Optional) {
            $data['next'] = self::serializeValue1($this->next, $pointer . '/next');
        }

        return (object) $data;
    }

    /**
     * Serialize a nested input value.
     */
    private static function serializeValue1(mixed $value, string $pointer): ?stdClass
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof NodeInput) {
            return $value->toWire($pointer);
        }

        throw new InvalidArgumentException('Unexpected value type at [' . $pointer . '].');
    }
}
