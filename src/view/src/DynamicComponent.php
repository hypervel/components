<?php

declare(strict_types=1);

namespace Hypervel\View;

use BackedEnum;
use Closure;
use InvalidArgumentException;

use function Hypervel\Support\enum_value;
use function implode;
use function is_string;
use function preg_match;

class DynamicComponent extends Component
{
    /**
     * The name of the component.
     */
    public string $component;

    /**
     * Create a new component instance.
     */
    public function __construct(BackedEnum|string $component)
    {
        $this->component = (string) enum_value($component);

        // Use \z because $ also matches before a final newline.
        if (! preg_match('/^[\w\-:.]+\z/', $this->component)) {
            throw new InvalidArgumentException("Invalid component name [{$this->component}].");
        }
    }

    /**
     * Get the view / contents that represent the component.
     */
    public function render(): Closure
    {
        return function (array $data): RawTemplate {
            $slots = $this->compileSlots($data['__hypervel_slots']);

            // @phpstan-ignore argument.type (component and slot names are validated before interpolation)
            return new RawTemplate(<<<BLADE
<x-{$this->component} {{ \$attributes }}>
{$slots}
{{ \$slot ?? "" }}
</x-{$this->component}>
BLADE);
        };
    }

    /**
     * Compile the slots for the component.
     *
     * @param array<string, null|ComponentSlot|string> $slots
     */
    protected function compileSlots(array $slots): string
    {
        $tags = [];

        foreach ($slots as $name => $slot) {
            if ($name === '__default') {
                continue;
            }

            if (! preg_match('/^[a-zA-Z_]\w*\z/', $name)) {
                throw new InvalidArgumentException("Invalid slot name [{$name}] for component [{$this->component}].");
            }

            $tags[] = $slot === null || is_string($slot)
                ? "@slot('{$name}', \${$name})"
                : '<x-slot name="' . $name . '" :attributes="$' . $name . '->attributes">{{ $' . $name . ' }}</x-slot>';
        }

        return implode(PHP_EOL, $tags);
    }
}
