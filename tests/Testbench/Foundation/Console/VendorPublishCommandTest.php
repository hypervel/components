<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testbench\Foundation\Console;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Support\ServiceProvider;
use Hypervel\Testbench\TestbenchServiceProvider;
use Hypervel\Testbench\TestCase;
use Override;
use PHPUnit\Framework\Attributes\Test;

use function dirname;
use function Hypervel\Filesystem\join_paths;
use function Hypervel\Testbench\package_path;
use function Hypervel\Testbench\transform_realpath_to_relative;
use function sprintf;
use function uniqid;

class VendorPublishCommandTest extends TestCase
{
    private Filesystem $filesystem;

    private string $workingDirectory;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->workingDirectory = package_path('.cache', 'vendor-publish-' . uniqid());
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory($this->workingDirectory);

        parent::tearDown();
    }

    /**
     * Get package providers.
     *
     * @return array<int, class-string>
     */
    #[Override]
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            TestbenchServiceProvider::class,
        ];
    }

    #[Test]
    public function itDisplaysPublishedPathsRelativeToThePackageRoot(): void
    {
        $source = join_paths($this->workingDirectory, 'source.php');
        $destination = join_paths($this->workingDirectory, 'published.php');

        $this->filesystem->ensureDirectoryExists(dirname($source));
        $this->filesystem->put($source, '<?php return ["published" => true];');

        $this->app->make(ProviderRegistrations::class)->publish(TestVendorPublishServiceProvider::class, [
            $source => $destination,
        ]);

        $this->artisan('vendor:publish', ['--provider' => TestVendorPublishServiceProvider::class])
            ->assertOutputContains(sprintf(
                'Copying file [%s] to [%s]',
                transform_realpath_to_relative($source),
                transform_realpath_to_relative($destination),
            ))
            ->assertSuccessful();

        $this->assertFileExists($destination);
        $this->assertSame(
            '<?php return ["published" => true];',
            $this->filesystem->get($destination),
        );
    }
}

class TestVendorPublishServiceProvider extends ServiceProvider
{
}
