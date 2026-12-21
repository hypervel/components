<?php

declare(strict_types=1);

namespace Hypervel\Tests\SdkGenerator\Rendering;

use Closure;
use Hypervel\Data\Data;
use Hypervel\Saloon\Enums\Method;
use Hypervel\Saloon\Http\Connector;
use Hypervel\Saloon\Http\Request;
use Hypervel\Saloon\Traits\Body\HasStringBody;
use Hypervel\Saloon\Traits\Responses\HasResponse;
use Hypervel\SdkGenerator\Exceptions\GenerationException;
use Hypervel\SdkGenerator\Generation\ArtifactKind;
use Hypervel\SdkGenerator\Generation\GeneratedType;
use Hypervel\SdkGenerator\OpenApi\SourceNode;
use Hypervel\SdkGenerator\OpenApi\SourcePointer;
use Hypervel\SdkGenerator\Rendering\PhpRenderer;
use Hypervel\Tests\SdkGenerator\TestCase;
use Nette\PhpGenerator\PhpNamespace;
use Override;
use PhpParser\Error;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PHPUnit\Framework\Attributes\DataProvider;

class PhpRendererTest extends TestCase
{
    public function testPrintsStrictPhpWithSortedImportsAndOrderedCustomizers(): void
    {
        $artifact = $this->artifact();
        $artifact->namespace()->addUse('Zebra\Value');
        $artifact->namespace()->addUse('Alpha\Value', 'AlphaValue');
        $method = $artifact->type()->addMethod('value')->setReturnType('Alpha\Value');
        $method->addComment('Return the configured value.')->setBody('return new AlphaValue;');
        $renderer = new PhpRenderer((new ParserFactory)->createForVersion(PhpVersion::fromString('8.4')));
        $customizers = [
            static fn (GeneratedType $type) => $type->type()->addConstant('VERSION', 1),
            static fn (GeneratedType $type) => $type->type()->getConstant('VERSION')->setValue(2),
        ];

        $code = $renderer->render($artifact, $customizers);

        $this->assertStringStartsWith("<?php\n\ndeclare(strict_types=1);\n\nnamespace Example\\Sdk;\n", $code);
        $this->assertStringContainsString("use Alpha\\Value as AlphaValue;\nuse Zebra\\Value;", $code);
        $this->assertStringContainsString('public const VERSION = 2;', $code);
        $this->assertStringContainsString('public function value(): AlphaValue', $code);
        $this->assertSame($code, $renderer->render($artifact));
    }

    #[DataProvider('identityChanges')]
    public function testRejectsChangesOutsideTheArtifact(Closure $customize): void
    {
        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('changed artifact identity or added a declaration');

        (new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion()))->render($this->artifact(), [$customize]);
    }

    /**
     * Cover public Nette mutations that would bypass the artifact registry.
     */
    public static function identityChanges(): iterable
    {
        yield 'rename class' => [static fn (GeneratedType $type) => $type->type()->setName('Other')];
        yield 'replace namespace' => [static fn (GeneratedType $type) => $type->type()->setNamespace(new PhpNamespace('Other'))];
        yield 'remove class' => [static fn (GeneratedType $type) => $type->namespace()->removeClass('Example')];
        yield 'add class' => [static fn (GeneratedType $type) => $type->namespace()->addClass('Other')];
        yield 'add function' => [static fn (GeneratedType $type) => $type->namespace()->addFunction('other')];
    }

    public function testPreservesWrappedParagraphsAndSeparatesTagsWithoutChangingTheArtifact(): void
    {
        $artifact = $this->artifact();
        $method = $artifact->type()->addMethod('value')->setReturnType('string')->setBody("return ''; ");
        $comment = "Return a value without changing\nits wire spelling.\n\nAnother paragraph.\n@return string\n@deprecated";
        $method->setComment($comment);
        $renderer = new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion());
        $code = $renderer->render($artifact);

        $this->assertStringContainsString(" * Return a value without changing\n     * its wire spelling.\n     *\n     * Another paragraph.\n     *\n     * @return string\n     * @deprecated", $code);
        $this->assertSame($comment, $method->getComment());
        $this->assertSame($code, $renderer->render($artifact));
        $method->setComment("@return string\n@deprecated");
        $this->assertStringContainsString(" * @return string\n     * @deprecated", $renderer->render($artifact));
    }

    public function testInvalidCustomizedMethodReportsArtifactAndParserError(): void
    {
        try {
            (new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion()))->render($this->artifact(), [
                static fn (GeneratedType $type) => $type->type()->addMethod('broken')->setBody('return (;'),
            ]);
        } catch (GenerationException $exception) {
            $this->assertStringContainsString('Example.php', $exception->getMessage());
            $this->assertInstanceOf(Error::class, $exception->getPrevious());

            return;
        }

        $this->fail('Invalid PHP was returned.');
    }

    #[DataProvider('memberCollisions')]
    public function testChecksInheritedAndTraitMembersAfterCustomization(Closure $customize, string $name): void
    {
        $artifact = $this->artifact();
        $artifact->type()->setExtends(Data::class);
        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage($name);
        $this->expectExceptionMessage('collides');
        (new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion()))->render($artifact, [$customize]);
    }

    /**
     * Cover generated properties, custom methods and response attachment state.
     */
    public static function memberCollisions(): iterable
    {
        yield 'parent property' => [static fn (GeneratedType $artifact) => $artifact->type()->addMethod('__construct')->addPromotedParameter('_additional')->setType('string')->setPublic(), '$_additional'];
        yield 'parent method' => [static fn (GeneratedType $artifact) => $artifact->type()->addMethod('from')->setStatic(), 'from'];
        yield 'trait property' => [static function (GeneratedType $artifact): void {
            $artifact->type()->addTrait(HasResponse::class);
            $artifact->type()->addProperty('response')->setType('string');
        }, '$response'];
    }

    public function testPropertyNamesMayMatchInheritedMethods(): void
    {
        $artifact = $this->artifact();
        $artifact->type()->setExtends(Data::class);
        $artifact->type()->addProperty('from')->setPublic()->setType('string');
        $code = (new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion()))->render($artifact);

        $this->assertStringContainsString('public string $from;', $code);
    }

    public function testAllowsDeclaredFrameworkOverridesAndBodyTraitPrecedence(): void
    {
        $artifact = $this->artifact(['resolveEndpoint', 'defaultBody'], ['method']);
        $artifact->type()->setExtends(Request::class)->addTrait(HasStringBody::class);
        $artifact->type()->addProperty('method', Method::POST)->setProtected()->setType(Method::class);
        $artifact->type()->addMethod('resolveEndpoint')->setReturnType('string')->setBody("return '/example';");
        $artifact->type()->addMethod('defaultBody')->setProtected()->setReturnType('?string')->setBody("return 'example';");

        $code = (new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion()))->render($artifact);

        $this->assertStringContainsString('function resolveEndpoint(): string', $code);
        $this->assertStringContainsString('function defaultBody(): ?string', $code);
        $this->assertStringContainsString('protected \Hypervel\Saloon\Enums\Method $method', $code);
    }

    public function testDeclaredOverridesCannotReplaceFinalParentMethods(): void
    {
        $artifact = $this->artifact(['headers']);
        $artifact->type()->setExtends(Connector::class);
        $artifact->type()->addMethod('headers')->setReturnType('array')->setBody('return [];');

        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('Method [headers]');

        (new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion()))->render($artifact);
    }

    public function testCustomizersCanMarkIntentionalParentOverrides(): void
    {
        $artifact = $this->artifact(['resolveEndpoint']);
        $artifact->type()->setExtends(Request::class);
        $artifact->type()->addMethod('resolveEndpoint')->setReturnType('string')->setBody("return '/example';");

        $code = (new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion()))->render($artifact, [
            static function (GeneratedType $artifact): void {
                $artifact->type()->addMethod('cachingEnabled')->addAttribute(Override::class)
                    ->setReturnType('bool')->setBody('return false;');
                $artifact->type()->addMethod('defaultOptions')->addAttribute(Override::class)
                    ->setProtected()->setReturnType('array')->setBody("return ['allow_redirects' => false];");
            },
        ]);

        $file = $this->tempDir . '/CustomizedRequest.php';
        $this->files->put($file, $code);
        require $file;
        $class = $artifact->className();
        $request = new $class;

        $this->assertFalse($request->cachingEnabled());
        $this->assertSame(['allow_redirects' => false], $request->options());
    }

    public function testOverrideAttributeCannotReplaceFinalParentMethods(): void
    {
        $artifact = $this->artifact();
        $artifact->type()->setExtends(Connector::class);
        $artifact->type()->addMethod('headers')->addAttribute(Override::class)->setReturnType('array')->setBody('return [];');

        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('Method [headers]');

        (new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion()))->render($artifact);
    }

    public function testPromotedParameterCannotRedeclareAnIntentionalFrameworkOverride(): void
    {
        $artifact = $this->artifact(propertyOverrides: ['method']);
        $artifact->type()->setExtends(Request::class);
        $artifact->type()->addProperty('method', Method::GET)->setProtected()->setType(Method::class);
        $artifact->type()->addMethod('__construct')->addPromotedParameter('method')->setPublic()->setType('string');

        $this->expectException(GenerationException::class);
        $this->expectExceptionMessage('Property [$method]');
        $this->expectExceptionMessage('collides');

        (new PhpRenderer((new ParserFactory)->createForNewestSupportedVersion()))->render($artifact);
    }

    /**
     * Create an editable artifact with fixed output identity.
     */
    private function artifact(array $methodOverrides = [], array $propertyOverrides = []): GeneratedType
    {
        $namespace = new PhpNamespace('Example\Sdk');

        return new GeneratedType(
            ArtifactKind::Data,
            'Example\Sdk\Example',
            'Example.php',
            $namespace,
            $namespace->addClass('Example'),
            SourceNode::from(['type' => 'object'], new SourcePointer('/sdk/sdk.php', 'default', '/sdk/api.json', '/components/schemas/Example')),
            methodOverrides: $methodOverrides,
            propertyOverrides: $propertyOverrides,
        );
    }
}
