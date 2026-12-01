<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Rendering;

use Hypervel\SdkGenerator\Exceptions\InvalidDefinitionException;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\Rendering\PackageValidator;
use Hypervel\Tests\SdkGenerator\TestCase;
use Nette\PhpGenerator\PhpNamespace;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;

class PackageValidatorTest extends TestCase
{
    #[DataProvider('imports')]
    public function testImportsRequireThePackageProvidingThem(string $import, string $package): void
    {
        $validator = new PackageValidator($this->files, (new ParserFactory)->createForNewestSupportedVersion());
        $namespace = new PhpNamespace('Test\Sdk');
        $namespace->addUse($import);
        $artifact = new GeneratedType(
            ArtifactKind::Support,
            'Test\Sdk\Example',
            'Example.php',
            $namespace,
            $namespace->addClass('Example'),
            SourceNode::from(true, new SourcePointer('/sdk.php', 'default', '/api.json', '')),
        );

        $validator->validate($artifact, $this->packageLayout(requirements: [$package => '*']), []);

        $this->expectException(InvalidDefinitionException::class);
        $this->expectExceptionMessage("dependency [{$package}] must be declared directly");

        $validator->validate($artifact, $this->packageLayout(), []);
    }

    /**
     * Provide imported classes and the Composer package that provides each.
     */
    public static function imports(): iterable
    {
        yield 'PSR-7 implementation' => ['GuzzleHttp\Psr7\Utils', 'guzzlehttp/psr7'];
        yield 'Guzzle promises' => ['GuzzleHttp\Promise\PromiseInterface', 'hypervel/guzzle-promises'];
        yield 'Guzzle' => ['GuzzleHttp\Cookie\SetCookie', 'hypervel/guzzle'];
        yield 'PSR-7 interfaces' => ['Psr\Http\Message\StreamInterface', 'psr/http-message'];
        yield 'Symfony HTTP foundation' => ['Symfony\Component\HttpFoundation\File\UploadedFile', 'symfony/http-foundation'];
    }
}
