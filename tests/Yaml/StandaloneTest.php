<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\BigInteger;
use Symfony\Component\Process\Process;

use function dirname;
use function ini_get;
use function json_decode;

class StandaloneTest extends TestCase
{
    public function testPackageRunsWithoutTheMonopackageAutoloaderOrFramework(): void
    {
        $package = dirname(__DIR__, 2) . '/src/yaml';
        $metadata = json_decode(file_get_contents($package . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['php' => '^8.4', 'ext-mbstring' => '*'], $metadata['require']);

        $probe = new Process([PHP_BINARY, '-n', '-r', 'echo extension_loaded("mbstring") ? "1" : "0";']);
        $probe->mustRun();
        $command = [PHP_BINARY, '-n'];

        if ($probe->getOutput() === '0') {
            $command[] = '-d';
            $command[] = 'extension_dir=' . ini_get('extension_dir');
            $command[] = '-d';
            $command[] = 'extension=mbstring';
        }

        $command[] = __DIR__ . '/Fixtures/Standalone/run.php';
        $command[] = $package;
        $process = new Process($command);
        $process->mustRun();

        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame([
            'name' => 'Copied',
            'original' => 'Build',
            'script' => "echo changed\n",
            'on' => ['push'],
            'integer' => [BigInteger::class, '18446744073709551615'],
            'encoded' => ['name' => "caf\u{00e9}"],
            'merged' => ['retry' => 2, 'name' => 'build'],
            'documents' => 2,
            'streamInteger' => '18446744073709551615',
            'marker' => '---',
            'frontmatterParsed' => ['title' => 'Guide'],
            'frontmatterBodyReplaced' => "---\ntitle: Guide\n---\n# Updated\n",
            'frontmatterMetadataReplaced' => "---\ntitle: Revised\n---\n# Body\n",
            'frontmatterRawReplaced' => "---\ntitle: Raw\n---\n# Body\n",
            'frontmatterDumped' => "---\ntitle: Fresh\n---\nHello\n",
            'frameworkLoaded' => false,
            'swooleLoaded' => false,
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
