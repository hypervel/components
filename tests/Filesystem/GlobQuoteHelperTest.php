<?php

declare(strict_types=1);

namespace Hypervel\Tests\Filesystem;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;

use function defined;
use function glob;
use function Hypervel\Filesystem\glob_quote;
use function Hypervel\Filesystem\glob_quote_prefix;
use function touch;

class GlobQuoteHelperTest extends TestCase
{
    public function testOnlyTheMatchingDirectoryPrefixIsQuoted(): void
    {
        $this->assertSame('/app \[a]/*', glob_quote_prefix('/app [a]/*', '/app [a]/'));
        $this->assertSame('/app [a]-old/*', glob_quote_prefix('/app [a]-old/*', '/app [a]'));
    }

    public function testQuotedNamesMatchLiterallyWithinAPattern(): void
    {
        $directory = ParallelTesting::tempDir('glob-quote');
        $files = new Filesystem;
        $files->ensureDirectoryExists($directory);

        try {
            foreach (['[a]', 'a', 'x*?', 'xyz', 'name\\', 'name', '{x,y}', 'x', 'y'] as $name) {
                touch($directory . '/' . $name . '.txt');
            }

            foreach (['[a]', 'x*?', 'name\\', '{x,y}'] as $name) {
                $path = $directory . '/' . $name;
                $this->assertSame([$path . '.txt'], glob(glob_quote($path) . '.*', defined('GLOB_BRACE') ? GLOB_BRACE : 0));
            }
        } finally {
            $files->deleteDirectory($directory);
        }
    }
}
