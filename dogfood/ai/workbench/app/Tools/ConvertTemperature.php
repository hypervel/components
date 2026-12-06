<?php

declare(strict_types=1);

namespace Workbench\App\Tools;

use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Tools\Request;
use Hypervel\Contracts\JsonSchema\JsonSchema;

use function round;

class ConvertTemperature implements Tool
{
    /**
     * Get the description of the tool's purpose.
     */
    public function description(): string
    {
        return 'Convert a temperature between Celsius and Fahrenheit. Always use this instead of converting yourself.';
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): string
    {
        $temperature = $request->float('temperature');

        return match ($request->string('to')->toString()) {
            'fahrenheit' => round($temperature * 9 / 5 + 32, 1) . '°F',
            'celsius' => round(($temperature - 32) * 5 / 9, 1) . '°C',
        };
    }

    /**
     * Get the tool's schema definition.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'temperature' => $schema->number()->description('The temperature to convert')->required(),
            'to' => $schema->string()->enum(['celsius', 'fahrenheit'])->description('The unit to convert to')->required(),
        ];
    }
}
