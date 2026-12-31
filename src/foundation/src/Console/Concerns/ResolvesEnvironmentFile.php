<?php

declare(strict_types=1);

namespace Hypervel\Foundation\Console\Concerns;

use Hypervel\Support\Str;
use SensitiveParameter;

use function dirname;
use function explode;
use function is_string;
use function str_replace;
use function str_starts_with;
use function substr;
use function trim;

trait ResolvesEnvironmentFile
{
    private function targetEnvironmentFilePath(): string
    {
        $file = $this->hypervel->environmentFilePath();
        $environment = $this->environmentFileOption('env');

        // Named environments live beside the configured file, which can be in a subdirectory.
        return $environment === null
            ? $file
            : Str::finish(dirname($file), DIRECTORY_SEPARATOR) . '.env.' . $environment;
    }

    /** @return list<string> */
    private function readableEnvironmentLines(#[SensitiveParameter] string $contents): array
    {
        if (str_starts_with($contents, "\u{FEFF}")) {
            $contents = substr($contents, 3);
        }

        return explode("\n", str_replace(["\r\n", "\r"], "\n", $contents));
    }

    private function environmentFileOption(string $name): ?string
    {
        $value = $this->option($name);

        if ($value === null && ! $this->input->hasParameterOption("--{$name}", true)) {
            return null;
        }

        if (! is_string($value) || trim($value) === '') {
            $this->fail("The --{$name} option requires a value.");
        }

        return $value;
    }
}
