<?php

declare(strict_types=1);

namespace Hypervel\Tests\Image;

use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

#[RequiresPhpExtension('gd')]
class GifChildProcessTest extends TestCase
{
    #[TestWith(['converted'])]
    #[TestWith(['original-format'])]
    #[TestWith(['fake-upload'])]
    public function testChildProcessesFinishAfterEncodingAGif(string $case): void
    {
        $this->assertSame('30', $this->runFixture($case));
    }

    public function testEncodingAGifKeepsAnExistingChildSignalCallback(): void
    {
        $this->assertSame('handled', $this->runFixture('existing-callback'));
    }

    public function testGifsAreEncodedWhenProcessStatusCannotBeRead(): void
    {
        $this->assertSame('encoded', $this->runFixture('restricted-status'));
    }

    /**
     * Run the fixture in a new process, because GD's threads last for the life of the process.
     */
    protected function runFixture(string $case): string
    {
        $process = new Process([PHP_BINARY, __DIR__ . '/Fixtures/gif-child-processes.php', $case], timeout: 20);

        try {
            return $process->mustRun()->getOutput();
        } finally {
            $process->stop(0);
        }
    }
}
