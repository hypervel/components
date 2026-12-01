<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Generation;

use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\ArtifactRegistry;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\Tests\TestCase;
use Nette\PhpGenerator\Helpers;
use Nette\PhpGenerator\PhpNamespace;
use PHPUnit\Framework\Attributes\DataProvider;

class ArtifactRegistryTest extends TestCase
{
    public function testRetainsGenerationOrderWithoutSharingRegistryState(): void
    {
        $registry = new ArtifactRegistry;
        $first = $this->artifact('Example\Zulu', 'Zulu.php', '/Zulu');
        $second = $this->artifact('Example\Alpha', 'Alpha.php', '/Alpha');
        $registry->add($first);
        $registry->add($second);

        $this->assertSame([$first, $second], $registry->all());
        $this->assertSame([], (new ArtifactRegistry)->all());
    }

    #[DataProvider('collidingArtifacts')]
    public function testCollisionsReportBothSourceLocations(string $name, string $path): void
    {
        $registry = new ArtifactRegistry;
        $registry->add($this->artifact('Example\Value', 'Data/Value.php', '/First'));

        try {
            $registry->add($this->artifact($name, $path, '/Second'));
        } catch (GenerationException $exception) {
            $this->assertStringContainsString('/First', $exception->getMessage());
            $this->assertStringContainsString('/Second', $exception->getMessage());
            $this->assertCount(1, $registry->all());

            return;
        }

        $this->fail('Conflicting generated artifacts were registered.');
    }

    /**
     * Cover PHP's case-insensitive class names and independent output-path collisions.
     */
    public static function collidingArtifacts(): iterable
    {
        yield 'same class' => ['Example\Value', 'Other.php'];
        yield 'class case' => ['example\VALUE', 'Other.php'];
        yield 'same path' => ['Other\Value', 'Data/Value.php'];
    }

    /**
     * Create a class artifact without loading generated PHP into the test process.
     */
    private function artifact(string $name, string $path, string $pointer): GeneratedType
    {
        $namespace = new PhpNamespace(Helpers::extractNamespace($name));

        return new GeneratedType(
            ArtifactKind::Data,
            $name,
            $path,
            $namespace,
            $namespace->addClass(Helpers::extractShortName($name)),
            SourceNode::from(true, new SourcePointer('/sdk.php', 'default', '/api.json', $pointer)),
        );
    }
}
