<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation;

use Hypervel\Filesystem\Filesystem;
use Hypervel\Foundation\Vite;
use Hypervel\Foundation\ViteException;
use Hypervel\Support\Facades\Vite as ViteFacade;
use Hypervel\Support\Js;
use Hypervel\Support\Str;
use Hypervel\Testbench\TestCase;
use Hypervel\Testing\ParallelTesting;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JsonException;
use PHPUnit\Framework\Attributes\TestWith;

use function array_shift;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function json_decode;
use function json_encode;
use function mkdir;
use function sprintf;
use function str_ends_with;
use function stream_wrapper_unregister;

class FoundationViteTest extends TestCase
{
    use VerifiesDoubles;

    protected string $tempDir;

    protected Filesystem $filesystem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->filesystem = new Filesystem;
        $this->tempDir = ParallelTesting::tempDir('FoundationViteTest');
        $this->filesystem->deleteDirectory($this->tempDir);
        mkdir($this->tempDir, 0777, true);

        app()->usePublicPath($this->tempDir);
        app('config')->set('app.url', 'https://example.com');
    }

    protected function tearDown(): void
    {
        $this->filesystem->deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testViteWithJsOnly(): void
    {
        $this->makeViteManifest();

        $result = app(Vite::class)('resources/js/app.js');

        $this->assertStringEndsWith('<script type="module" src="https://example.com/build/assets/app.versioned.js"></script>', $result->toHtml());
    }

    public function testViteWithCssAndJs(): void
    {
        $this->makeViteManifest();

        $result = app(Vite::class)(['resources/css/app.css', 'resources/js/app.js']);

        $this->assertStringEndsWith(
            '<link rel="stylesheet" href="https://example.com/build/assets/app.versioned.css" />'
            . '<script type="module" src="https://example.com/build/assets/app.versioned.js"></script>',
            $result->toHtml()
        );
    }

    public function testViteWithCssImport(): void
    {
        $this->makeViteManifest();

        $result = app(Vite::class)('resources/js/app-with-css-import.js');

        $this->assertStringEndsWith(
            '<link rel="stylesheet" href="https://example.com/build/assets/imported-css.versioned.css" />'
            . '<script type="module" src="https://example.com/build/assets/app-with-css-import.versioned.js"></script>',
            $result->toHtml()
        );
    }

    public function testViteWithSharedCssImport(): void
    {
        $this->makeViteManifest();

        $result = app(Vite::class)(['resources/js/app-with-shared-css.js']);

        $this->assertStringEndsWith(
            '<link rel="stylesheet" href="https://example.com/build/assets/shared-css.versioned.css" />'
            . '<script type="module" src="https://example.com/build/assets/app-with-shared-css.versioned.js"></script>',
            $result->toHtml()
        );
    }

    public function testViteWithNestedCssImport(): void
    {
        $buildDir = Str::random();
        $this->makeViteManifest([
            'resources/js/app.js' => [
                'src' => 'resources/js/app.js',
                'file' => 'assets/app.versioned.js',
                'imports' => [
                    '_layout.js',
                ],
            ],
            '_layout.js' => [
                'file' => 'assets/layout.versioned.js',
                'css' => [
                    'assets/layout.versioned.css',
                ],
                'imports' => [
                    '_header.js',
                ],
            ],
            '_header.js' => [
                'file' => 'assets/header.versioned.js',
                'css' => [
                    'assets/header.versioned.css',
                ],
            ],
        ], $buildDir);

        $result = app(Vite::class)(['resources/js/app.js'], $buildDir);

        $this->assertStringEndsWith(
            '<link rel="stylesheet" href="https://example.com/' . $buildDir . '/assets/layout.versioned.css" />'
            . '<link rel="stylesheet" href="https://example.com/' . $buildDir . '/assets/header.versioned.css" />'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/app.versioned.js"></script>',
            $result->toHtml()
        );
    }

    public function testItCanRetrieveTheDevServerUrl(): void
    {
        $this->makeViteHotFile();

        $this->assertSame('http://localhost:3000', app(Vite::class)->devServerUrl());
    }

    public function testTheDevServerUrlIsNullWhenNotRunningHot(): void
    {
        $this->assertNull(app(Vite::class)->devServerUrl());
    }

    public function testTheDevServerUrlRespectsACustomHotFile(): void
    {
        $path = $this->tempDir . '/custom-hot';
        $this->makeViteHotFile($path);

        $this->assertSame(
            'http://localhost:3000',
            app(Vite::class)->useHotFile($path)->devServerUrl()
        );
    }

    public function testViteWithCyclicNestedImports(): void
    {
        $buildDir = Str::random();
        $this->makeViteManifest([
            'resources/js/app.js' => [
                'src' => 'resources/js/app.js',
                'file' => 'assets/app.versioned.js',
                'imports' => [
                    '_layout.js',
                ],
            ],
            '_layout.js' => [
                'file' => 'assets/layout.versioned.js',
                'imports' => [
                    '_header.js',
                ],
            ],
            '_header.js' => [
                'file' => 'assets/header.versioned.js',
                'css' => [
                    'assets/header.versioned.css',
                ],
                'imports' => [
                    '_layout.js',
                ],
            ],
        ], $buildDir);

        $result = app(Vite::class)(['resources/js/app.js'], $buildDir);

        $this->assertSame(
            '<link rel="preload" as="style" href="https://example.com/' . $buildDir . '/assets/header.versioned.css" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/app.versioned.js" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/layout.versioned.js" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/header.versioned.js" />'
            . '<link rel="stylesheet" href="https://example.com/' . $buildDir . '/assets/header.versioned.css" />'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/app.versioned.js"></script>',
            $result->toHtml()
        );
    }

    public function testViteHotModuleReplacementWithJsOnly(): void
    {
        $this->makeViteHotFile();

        $result = app(Vite::class)('resources/js/app.js');

        $this->assertSame(
            '<script type="module" src="http://localhost:3000/@vite/client"></script>'
            . '<script type="module" src="http://localhost:3000/resources/js/app.js"></script>',
            $result->toHtml()
        );
    }

    public function testViteHotModuleReplacementWithJsAndCss(): void
    {
        $this->makeViteHotFile();

        $result = app(Vite::class)(['resources/css/app.css', 'resources/js/app.js']);

        $this->assertSame(
            '<script type="module" src="http://localhost:3000/@vite/client"></script>'
            . '<link rel="stylesheet" href="http://localhost:3000/resources/css/app.css" />'
            . '<script type="module" src="http://localhost:3000/resources/js/app.js"></script>',
            $result->toHtml()
        );
    }

    public function testItCanGenerateCspNonceWithHotFile(): void
    {
        Str::createRandomStringsUsing(fn ($length) => "random-string-with-length:{$length}");
        $this->makeViteHotFile();

        $nonce = ViteFacade::useCspNonce();
        $result = app(Vite::class)(['resources/css/app.css', 'resources/js/app.js']);

        $this->assertSame('random-string-with-length:40', $nonce);
        $this->assertSame('random-string-with-length:40', ViteFacade::cspNonce());
        $this->assertSame(
            '<script type="module" src="http://localhost:3000/@vite/client" nonce="random-string-with-length:40"></script>'
            . '<link rel="stylesheet" href="http://localhost:3000/resources/css/app.css" nonce="random-string-with-length:40" />'
            . '<script type="module" src="http://localhost:3000/resources/js/app.js" nonce="random-string-with-length:40"></script>',
            $result->toHtml()
        );

        Str::createRandomStringsNormally();
    }

    public function testItCanGenerateCspNonceWithManifest(): void
    {
        Str::createRandomStringsUsing(fn ($length) => "random-string-with-length:{$length}");
        $this->makeViteManifest();

        $nonce = ViteFacade::useCspNonce();
        $result = app(Vite::class)(['resources/css/app.css', 'resources/js/app.js']);

        $this->assertSame('random-string-with-length:40', $nonce);
        $this->assertSame('random-string-with-length:40', ViteFacade::cspNonce());
        $this->assertStringEndsWith(
            '<link rel="stylesheet" href="https://example.com/build/assets/app.versioned.css" nonce="random-string-with-length:40" />'
            . '<script type="module" src="https://example.com/build/assets/app.versioned.js" nonce="random-string-with-length:40"></script>',
            $result->toHtml()
        );

        Str::createRandomStringsNormally();
    }

    public function testItCanSpecifyCspNonceWithHotFile(): void
    {
        $this->makeViteHotFile();

        $nonce = ViteFacade::useCspNonce('expected-nonce');
        $result = app(Vite::class)(['resources/css/app.css', 'resources/js/app.js']);

        $this->assertSame('expected-nonce', $nonce);
        $this->assertSame('expected-nonce', ViteFacade::cspNonce());
        $this->assertSame(
            '<script type="module" src="http://localhost:3000/@vite/client" nonce="expected-nonce"></script>'
            . '<link rel="stylesheet" href="http://localhost:3000/resources/css/app.css" nonce="expected-nonce" />'
            . '<script type="module" src="http://localhost:3000/resources/js/app.js" nonce="expected-nonce"></script>',
            $result->toHtml()
        );
    }

    public function testItCanSpecifyCspNonceWithManifest(): void
    {
        $this->makeViteManifest();

        $nonce = ViteFacade::useCspNonce('expected-nonce');
        $result = app(Vite::class)(['resources/css/app.css', 'resources/js/app.js']);

        $this->assertSame('expected-nonce', $nonce);
        $this->assertSame('expected-nonce', ViteFacade::cspNonce());
        $this->assertStringEndsWith(
            '<link rel="stylesheet" href="https://example.com/build/assets/app.versioned.css" nonce="expected-nonce" />'
            . '<script type="module" src="https://example.com/build/assets/app.versioned.js" nonce="expected-nonce"></script>',
            $result->toHtml()
        );
    }

    public function testReactRefreshWithNoNonce(): void
    {
        $this->makeViteHotFile();

        $result = (string) app(Vite::class)->reactRefresh();

        $this->assertStringNotContainsString('nonce', $result);
    }

    public function testReactRefreshNonce(): void
    {
        $this->makeViteHotFile();

        $nonce = ViteFacade::useCspNonce('expected-nonce');
        $result = (string) app(Vite::class)->reactRefresh();

        $this->assertStringContainsString(sprintf('nonce="%s"', $nonce), $result);
    }

    public function testItCanInjectIntegrityWhenPresentInManifest(): void
    {
        $buildDir = Str::random();
        $this->makeViteManifest([
            'resources/js/app.js' => [
                'src' => 'resources/js/app.js',
                'file' => 'assets/app.versioned.js',
                'integrity' => 'expected-app.js-integrity',
            ],
            'resources/css/app.css' => [
                'src' => 'resources/css/app.css',
                'file' => 'assets/app.versioned.css',
                'integrity' => 'expected-app.css-integrity',
            ],
        ], $buildDir);

        $result = app(Vite::class)(['resources/css/app.css', 'resources/js/app.js'], $buildDir);

        $this->assertStringEndsWith(
            '<link rel="stylesheet" href="https://example.com/' . $buildDir . '/assets/app.versioned.css" integrity="expected-app.css-integrity" />'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/app.versioned.js" integrity="expected-app.js-integrity"></script>',
            $result->toHtml()
        );
    }

    public function testItCanInjectIntegrityWhenPresentInManifestForCss(): void
    {
        $buildDir = Str::random();
        $this->makeViteManifest([
            'resources/js/app.js' => [
                'src' => 'resources/js/app.js',
                'file' => 'assets/app.versioned.js',
                'css' => [
                    'assets/direct-css-dependency.aabbcc.css',
                ],
                'integrity' => 'expected-app.js-integrity',
            ],
            '_import.versioned.js' => [
                'file' => 'assets/import.versioned.js',
                'css' => [
                    'assets/imported-css.versioned.css',
                ],
                'integrity' => 'expected-import.js-integrity',
            ],
            'imported-css.css' => [
                'file' => 'assets/direct-css-dependency.aabbcc.css',
                'integrity' => 'expected-imported-css.css-integrity',
            ],
        ], $buildDir);

        $result = app(Vite::class)('resources/js/app.js', $buildDir);

        $this->assertStringEndsWith(
            '<link rel="stylesheet" href="https://example.com/' . $buildDir . '/assets/direct-css-dependency.aabbcc.css" integrity="expected-imported-css.css-integrity" />'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/app.versioned.js" integrity="expected-app.js-integrity"></script>',
            $result->toHtml()
        );
    }

    public function testItCanInjectIntegrityWhenPresentInManifestForImportedCss(): void
    {
        $buildDir = Str::random();
        $this->makeViteManifest([
            'resources/js/app.js' => [
                'src' => 'resources/js/app.js',
                'file' => 'assets/app.versioned.js',
                'imports' => [
                    '_import.versioned.js',
                ],
                'integrity' => 'expected-app.js-integrity',
            ],
            '_import.versioned.js' => [
                'file' => 'assets/import.versioned.js',
                'css' => [
                    'assets/imported-css.versioned.css',
                ],
                'integrity' => 'expected-import.js-integrity',
            ],
            'imported-css.css' => [
                'file' => 'assets/imported-css.versioned.css',
                'integrity' => 'expected-imported-css.css-integrity',
            ],
        ], $buildDir);

        $result = app(Vite::class)('resources/js/app.js', $buildDir);

        $this->assertStringEndsWith(
            '<link rel="stylesheet" href="https://example.com/' . $buildDir . '/assets/imported-css.versioned.css" integrity="expected-imported-css.css-integrity" />'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/app.versioned.js" integrity="expected-app.js-integrity"></script>',
            $result->toHtml()
        );
    }

    public function testItCanSpecifyIntegrityKey(): void
    {
        $buildDir = Str::random();
        $this->makeViteManifest([
            'resources/js/app.js' => [
                'src' => 'resources/js/app.js',
                'file' => 'assets/app.versioned.js',
                'different-integrity-key' => 'expected-app.js-integrity',
            ],
            'resources/css/app.css' => [
                'src' => 'resources/css/app.css',
                'file' => 'assets/app.versioned.css',
                'different-integrity-key' => 'expected-app.css-integrity',
            ],
        ], $buildDir);
        ViteFacade::useIntegrityKey('different-integrity-key');

        $result = app(Vite::class)(['resources/css/app.css', 'resources/js/app.js'], $buildDir);

        $this->assertStringEndsWith(
            '<link rel="stylesheet" href="https://example.com/' . $buildDir . '/assets/app.versioned.css" integrity="expected-app.css-integrity" />'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/app.versioned.js" integrity="expected-app.js-integrity"></script>',
            $result->toHtml()
        );
    }

    public function testItCanSpecifyArbitraryAttributesForScriptTagsWhenBuilt(): void
    {
        $this->makeViteManifest();
        ViteFacade::useScriptTagAttributes([
            'general' => 'attribute',
        ]);
        ViteFacade::useScriptTagAttributes(function ($src, $url, $chunk, $manifest) {
            $this->assertSame('resources/js/app.js', $src);
            $this->assertSame('https://example.com/build/assets/app.versioned.js', $url);
            $this->assertSame([
                'src' => 'resources/js/app.js',
                'file' => 'assets/app.versioned.js',
            ], $chunk);
            $this->assertSame([
                'resources/js/app.js' => [
                    'src' => 'resources/js/app.js',
                    'file' => 'assets/app.versioned.js',
                ],
                'resources/js/app-with-css-import.js' => [
                    'src' => 'resources/js/app-with-css-import.js',
                    'file' => 'assets/app-with-css-import.versioned.js',
                    'css' => [
                        'assets/imported-css.versioned.css',
                    ],
                ],
                'resources/css/imported-css.css' => [
                    'file' => 'assets/imported-css.versioned.css',
                ],
                'resources/js/app-with-shared-css.js' => [
                    'src' => 'resources/js/app-with-shared-css.js',
                    'file' => 'assets/app-with-shared-css.versioned.js',
                    'imports' => [
                        '_someFile.js',
                    ],
                ],
                'resources/css/app.css' => [
                    'src' => 'resources/css/app.css',
                    'file' => 'assets/app.versioned.css',
                ],
                '_someFile.js' => [
                    'file' => 'assets/someFile.versioned.js',
                    'css' => [
                        'assets/shared-css.versioned.css',
                    ],
                ],
                'resources/css/shared-css' => [
                    'src' => 'resources/css/shared-css',
                    'file' => 'assets/shared-css.versioned.css',
                ],
            ], $manifest);

            return [
                'crossorigin',
                'data-persistent-across-pages' => 'YES',
                'remove-me' => false,
                'keep-me' => true,
                'null' => null,
                'empty-string' => '',
                'zero' => 0,
            ];
        });

        $result = app(Vite::class)(['resources/css/app.css', 'resources/js/app.js']);

        $this->assertStringEndsWith(
            '<link rel="stylesheet" href="https://example.com/build/assets/app.versioned.css" />'
            . '<script type="module" src="https://example.com/build/assets/app.versioned.js" general="attribute" crossorigin data-persistent-across-pages="YES" keep-me empty-string="" zero="0"></script>',
            $result->toHtml()
        );
    }

    public function testItCanSpecifyArbitraryAttributesForStylesheetTagsWhenBuild(): void
    {
        $this->makeViteManifest();
        ViteFacade::useStyleTagAttributes([
            'general' => 'attribute',
        ]);
        ViteFacade::useStyleTagAttributes(function ($src, $url, $chunk, $manifest) {
            $this->assertSame('resources/css/app.css', $src);
            $this->assertSame('https://example.com/build/assets/app.versioned.css', $url);
            $this->assertSame([
                'src' => 'resources/css/app.css',
                'file' => 'assets/app.versioned.css',
            ], $chunk);
            $this->assertSame([
                'resources/js/app.js' => [
                    'src' => 'resources/js/app.js',
                    'file' => 'assets/app.versioned.js',
                ],
                'resources/js/app-with-css-import.js' => [
                    'src' => 'resources/js/app-with-css-import.js',
                    'file' => 'assets/app-with-css-import.versioned.js',
                    'css' => [
                        'assets/imported-css.versioned.css',
                    ],
                ],
                'resources/css/imported-css.css' => [
                    'file' => 'assets/imported-css.versioned.css',
                ],
                'resources/js/app-with-shared-css.js' => [
                    'src' => 'resources/js/app-with-shared-css.js',
                    'file' => 'assets/app-with-shared-css.versioned.js',
                    'imports' => [
                        '_someFile.js',
                    ],
                ],
                'resources/css/app.css' => [
                    'src' => 'resources/css/app.css',
                    'file' => 'assets/app.versioned.css',
                ],
                '_someFile.js' => [
                    'file' => 'assets/someFile.versioned.js',
                    'css' => [
                        'assets/shared-css.versioned.css',
                    ],
                ],
                'resources/css/shared-css' => [
                    'src' => 'resources/css/shared-css',
                    'file' => 'assets/shared-css.versioned.css',
                ],
            ], $manifest);

            return [
                'crossorigin',
                'data-persistent-across-pages' => 'YES',
                'remove-me' => false,
                'keep-me' => true,
            ];
        });

        $result = app(Vite::class)(['resources/css/app.css', 'resources/js/app.js']);

        $this->assertStringEndsWith(
            '<link rel="stylesheet" href="https://example.com/build/assets/app.versioned.css" general="attribute" crossorigin data-persistent-across-pages="YES" keep-me />'
            . '<script type="module" src="https://example.com/build/assets/app.versioned.js"></script>',
            $result->toHtml()
        );
    }

    public function testItCanSpecifyArbitraryAttributesForScriptTagsWhenHotModuleReloading(): void
    {
        $this->makeViteHotFile();
        ViteFacade::useScriptTagAttributes([
            'general' => 'attribute',
        ]);
        $expectedArguments = [
            ['src' => '@vite/client', 'url' => 'http://localhost:3000/@vite/client'],
            ['src' => 'resources/js/app.js', 'url' => 'http://localhost:3000/resources/js/app.js'],
        ];
        ViteFacade::useScriptTagAttributes(function ($src, $url, $chunk, $manifest) use (&$expectedArguments) {
            $args = array_shift($expectedArguments);

            $this->assertSame($args['src'], $src);
            $this->assertSame($args['url'], $url);
            $this->assertNull($chunk);
            $this->assertNull($manifest);

            return [
                'crossorigin',
                'data-persistent-across-pages' => 'YES',
                'remove-me' => false,
                'keep-me' => true,
            ];
        });

        $result = app(Vite::class)(['resources/css/app.css', 'resources/js/app.js']);

        $this->assertSame(
            '<script type="module" src="http://localhost:3000/@vite/client" general="attribute" crossorigin data-persistent-across-pages="YES" keep-me></script>'
            . '<link rel="stylesheet" href="http://localhost:3000/resources/css/app.css" />'
            . '<script type="module" src="http://localhost:3000/resources/js/app.js" general="attribute" crossorigin data-persistent-across-pages="YES" keep-me></script>',
            $result->toHtml()
        );
    }

    public function testItCanSpecifyArbitraryAttributesForStylesheetTagsWhenHotModuleReloading(): void
    {
        $this->makeViteHotFile();
        ViteFacade::useStyleTagAttributes([
            'general' => 'attribute',
        ]);
        ViteFacade::useStyleTagAttributes(function ($src, $url, $chunk, $manifest) {
            $this->assertSame('resources/css/app.css', $src);
            $this->assertSame('http://localhost:3000/resources/css/app.css', $url);
            $this->assertNull($chunk);
            $this->assertNull($manifest);

            return [
                'crossorigin',
                'data-persistent-across-pages' => 'YES',
                'remove-me' => false,
                'keep-me' => true,
            ];
        });

        $result = app(Vite::class)(['resources/css/app.css', 'resources/js/app.js']);

        $this->assertSame(
            '<script type="module" src="http://localhost:3000/@vite/client"></script>'
            . '<link rel="stylesheet" href="http://localhost:3000/resources/css/app.css" general="attribute" crossorigin data-persistent-across-pages="YES" keep-me />'
            . '<script type="module" src="http://localhost:3000/resources/js/app.js"></script>',
            $result->toHtml()
        );
    }

    public function testItCanOverrideAllAttributes(): void
    {
        $this->makeViteManifest();
        ViteFacade::useStyleTagAttributes([
            'rel' => 'expected-rel',
            'href' => 'expected-href',
        ]);
        ViteFacade::useScriptTagAttributes([
            'type' => 'expected-type',
            'src' => 'expected-src',
        ]);

        $result = app(Vite::class)(['resources/css/app.css', 'resources/js/app.js']);

        $this->assertStringEndsWith(
            '<link rel="expected-rel" href="expected-href" />'
            . '<script type="expected-type" src="expected-src"></script>',
            $result->toHtml()
        );
    }

    public function testItCanGenerateIndividualAssetUrlInBuildMode(): void
    {
        $this->makeViteManifest();

        $url = ViteFacade::asset('resources/js/app.js');

        $this->assertSame('https://example.com/build/assets/app.versioned.js', $url);
    }

    public function testItCanGenerateIndividualAssetUrlInHotMode(): void
    {
        $this->makeViteHotFile();

        $url = ViteFacade::asset('resources/js/app.js');

        $this->assertSame('http://localhost:3000/resources/js/app.js', $url);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testItThrowsWhenHotFileDisappearsBeforeItCanBeRead(bool $existsBeforeRead): void
    {
        $this->withUnreadableViteStream(function (string $path) use ($existsBeforeRead): void {
            $vite = Double::for(new Vite)->passthru();
            $vite->useHotFile($path . '/hot');
            $vite->expects('isRunningHot')->times(2)->returns(true, $existsBeforeRead);

            $this->expectException(ViteException::class);
            $this->expectExceptionMessageIsOrContains('Unable to read the Vite hot file');

            $vite->asset('resources/js/app.js');
        });
    }

    public function testItThrowsWhenUnableToFindAssetManifestInBuildMode(): void
    {
        $this->expectExceptionObject(new ViteException('Vite manifest not found at: ' . public_path('build/manifest.json')));

        ViteFacade::asset('resources/js/app.js');
    }

    public function testItThrowsWhenUnableToReadAssetManifestInBuildMode(): void
    {
        $this->withUnreadableViteStream(function (string $path): void {
            $vite = new class($path) extends Vite {
                public function __construct(protected string $path)
                {
                }

                public function isRunningHot(): bool
                {
                    return false;
                }

                protected function publicPath(string $path): string
                {
                    return $this->path . '/' . $path;
                }
            };

            $this->expectException(ViteException::class);
            $this->expectExceptionMessageIsOrContains('Unable to read the Vite manifest');

            $vite->asset('resources/js/app.js');
        });
    }

    public function testItRejectsMalformedManifestWithoutCachingIt(): void
    {
        $path = public_path('build');
        mkdir($path, 0777, true);
        file_put_contents($path . '/manifest.json', '{');

        try {
            ViteFacade::asset('resources/js/app.js');

            self::fail('Expected the malformed manifest to be rejected.');
        } catch (ViteException $exception) {
            $this->assertInstanceOf(JsonException::class, $exception->getPrevious());
        }

        $this->makeViteManifest();

        $this->assertSame(
            'https://example.com/build/assets/app.versioned.js',
            ViteFacade::asset('resources/js/app.js'),
        );
    }

    public function testItRejectsNonArrayManifest(): void
    {
        $path = public_path('build');
        mkdir($path, 0777, true);
        file_put_contents($path . '/manifest.json', 'null');

        $this->expectException(ViteException::class);
        $this->expectExceptionMessageIsOrContains('The Vite manifest at [' . $path . '/manifest.json] is invalid.');

        ViteFacade::asset('resources/js/app.js');
    }

    // REMOVED: ViteManifestNotFoundException is deprecated; use ViteException.

    public function testItThrowsWhenUnableToFindAssetChunkInBuildMode(): void
    {
        $this->makeViteManifest();

        $this->expectExceptionObject(new ViteException('Unable to locate file in Vite manifest: resources/js/missing.js'));

        ViteFacade::asset('resources/js/missing.js');
    }

    public function testItDoesNotReturnHashInDevMode(): void
    {
        $this->makeViteHotFile();

        $this->assertNull(ViteFacade::manifestHash());
    }

    public function testItGetsHashInBuildMode(): void
    {
        $this->makeViteManifest(['a.js' => ['src' => 'a.js']]);

        $this->assertSame('4f73e7c072a5410b92846df2052c7839', ViteFacade::manifestHash());
    }

    public function testItGetsDifferentHashesForDifferentManifestsInBuildMode(): void
    {
        $this->makeViteManifest(['a.js' => ['src' => 'a.js']]);
        $this->makeViteManifest(['b.js' => ['src' => 'b.js']], 'admin');

        $this->assertSame('4f73e7c072a5410b92846df2052c7839', ViteFacade::manifestHash());
        $this->assertSame('fe4db42397a18ffd2e0638cca3a85567', ViteFacade::manifestHash('admin'));
    }

    public function testItReturnsNullWhenManifestHashCannotBeRead(): void
    {
        $this->withUnreadableViteStream(function (string $path): void {
            $vite = new class($path) extends Vite {
                public function __construct(protected string $path)
                {
                }

                public function isRunningHot(): bool
                {
                    return false;
                }

                protected function publicPath(string $path): string
                {
                    return $this->path . '/' . $path;
                }
            };

            $this->assertNull($vite->manifestHash());
        });
    }

    public function testViteCanSetEntryPointsWithFluentBuilder(): void
    {
        $this->makeViteManifest();

        $vite = app(Vite::class);

        $this->assertSame('', $vite->toHtml());

        $vite->withEntryPoints(['resources/js/app.js']);

        $this->assertStringEndsWith(
            '<script type="module" src="https://example.com/build/assets/app.versioned.js"></script>',
            $vite->toHtml()
        );
    }

    public function testViteCanOverrideBuildDirectory(): void
    {
        $this->makeViteManifest(null, 'custom-build');

        $vite = app(Vite::class);

        $vite->withEntryPoints(['resources/js/app.js'])->useBuildDirectory('custom-build');

        $this->assertStringEndsWith(
            '<script type="module" src="https://example.com/custom-build/assets/app.versioned.js"></script>',
            $vite->toHtml()
        );
    }

    public function testViteCanOverrideHotFilePath(): void
    {
        $coldPath = $this->tempDir . '/cold';
        $this->makeViteHotFile($coldPath);

        $vite = app(Vite::class);

        $vite->withEntryPoints(['resources/js/app.js'])->useHotFile($coldPath);

        $this->assertSame(
            '<script type="module" src="http://localhost:3000/@vite/client"></script>'
            . '<script type="module" src="http://localhost:3000/resources/js/app.js"></script>',
            $vite->toHtml()
        );
    }

    public function testViteCanAssetPath(): void
    {
        $this->makeViteManifest([
            'resources/images/profile.png' => [
                'src' => 'resources/images/profile.png',
                'file' => 'assets/profile.versioned.png',
            ],
        ], $buildDir = Str::random());
        $vite = app(Vite::class)->useBuildDirectory($buildDir);
        $this->app->make('config')->set('app.url', 'https://cdn.app.com');

        // default behaviour...
        $this->assertSame("https://cdn.app.com/{$buildDir}/assets/profile.versioned.png", $vite->asset('resources/images/profile.png'));

        // custom behaviour
        $vite->createAssetPathsUsing(function ($path) {
            return 'https://tenant-cdn.app.com/' . $path;
        });
        $this->assertSame("https://tenant-cdn.app.com/{$buildDir}/assets/profile.versioned.png", $vite->asset('resources/images/profile.png'));

        // restore default behaviour...
        $vite->createAssetPathsUsing(null);
        $this->assertSame("https://cdn.app.com/{$buildDir}/assets/profile.versioned.png", $vite->asset('resources/images/profile.png'));
    }

    public function testViteIsMacroable(): void
    {
        $this->makeViteManifest([
            'resources/images/profile.png' => [
                'src' => 'resources/images/profile.png',
                'file' => 'assets/profile.versioned.png',
            ],
        ], $buildDir = Str::random());
        Vite::macro('image', function ($asset, $buildDir = null) {
            return $this->asset("resources/images/{$asset}", $buildDir);
        });

        $path = ViteFacade::image('profile.png', $buildDir);

        $this->assertSame("https://example.com/{$buildDir}/assets/profile.versioned.png", $path);
    }

    public function testItGeneratesPreloadDirectivesForJsAndCssImports(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/Fixtures/vite-manifest.json'));
        $buildDir = Str::random();
        $this->makeViteManifest($manifest, $buildDir);

        $result = app(Vite::class)(['resources/js/Pages/Auth/Login.vue'], $buildDir);

        $this->assertSame(
            '<link rel="preload" as="style" href="https://example.com/' . $buildDir . '/assets/app.9842b564.css" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/Login.8c52c4a3.js" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/app.a26d8e4d.js" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/AuthenticationCard.47ef70cc.js" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/_plugin-vue_export-helper.cdc0426e.js" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/AuthenticationCardLogo.9999a373.js" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/Checkbox.33ba23f3.js" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/TextInput.e2f0248c.js" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/InputLabel.d245ec4e.js" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/PrimaryButton.931d2859.js" />'
            . '<link rel="stylesheet" href="https://example.com/' . $buildDir . '/assets/app.9842b564.css" />'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/Login.8c52c4a3.js"></script>',
            $result->toHtml()
        );
        $this->assertSame([
            'https://example.com/' . $buildDir . '/assets/app.9842b564.css' => [
                'rel="preload"',
                'as="style"',
            ],
            'https://example.com/' . $buildDir . '/assets/Login.8c52c4a3.js' => [
                'rel="modulepreload"',
                'as="script"',
            ],
            'https://example.com/' . $buildDir . '/assets/app.a26d8e4d.js' => [
                'rel="modulepreload"',
                'as="script"',
            ],
            'https://example.com/' . $buildDir . '/assets/AuthenticationCard.47ef70cc.js' => [
                'rel="modulepreload"',
                'as="script"',
            ],
            'https://example.com/' . $buildDir . '/assets/_plugin-vue_export-helper.cdc0426e.js' => [
                'rel="modulepreload"',
                'as="script"',
            ],
            'https://example.com/' . $buildDir . '/assets/AuthenticationCardLogo.9999a373.js' => [
                'rel="modulepreload"',
                'as="script"',
            ],
            'https://example.com/' . $buildDir . '/assets/Checkbox.33ba23f3.js' => [
                'rel="modulepreload"',
                'as="script"',
            ],
            'https://example.com/' . $buildDir . '/assets/TextInput.e2f0248c.js' => [
                'rel="modulepreload"',
                'as="script"',
            ],
            'https://example.com/' . $buildDir . '/assets/InputLabel.d245ec4e.js' => [
                'rel="modulepreload"',
                'as="script"',
            ],
            'https://example.com/' . $buildDir . '/assets/PrimaryButton.931d2859.js' => [
                'rel="modulepreload"',
                'as="script"',
            ],
        ], ViteFacade::preloadedAssets());
    }

    public function testItCanSpecifyAttributesForPreloadedAssets(): void
    {
        $buildDir = Str::random();
        $this->makeViteManifest([
            'resources/js/app.js' => [
                'src' => 'resources/js/app.js',
                'file' => 'assets/app.versioned.js',
                'imports' => [
                    'import.js',
                ],
                'css' => [
                    'assets/app.versioned.css',
                ],
            ],
            'import.js' => [
                'file' => 'assets/import.versioned.js',
            ],
            'resources/css/app.css' => [
                'src' => 'resources/css/app.css',
                'file' => 'assets/app.versioned.css',
            ],
        ], $buildDir);
        ViteFacade::usePreloadTagAttributes([
            'general' => 'attribute',
        ]);
        ViteFacade::usePreloadTagAttributes(function ($src, $url, $chunk, $manifest) use ($buildDir) {
            $this->assertSame([
                'resources/js/app.js' => [
                    'src' => 'resources/js/app.js',
                    'file' => 'assets/app.versioned.js',
                    'imports' => [
                        'import.js',
                    ],
                    'css' => [
                        'assets/app.versioned.css',
                    ],
                ],
                'import.js' => [
                    'file' => 'assets/import.versioned.js',
                ],
                'resources/css/app.css' => [
                    'src' => 'resources/css/app.css',
                    'file' => 'assets/app.versioned.css',
                ],
            ], $manifest);

            (match ($src) {
                'resources/js/app.js' => function () use ($url, $chunk, $buildDir) {
                    $this->assertSame("https://example.com/{$buildDir}/assets/app.versioned.js", $url);
                    $this->assertSame([
                        'src' => 'resources/js/app.js',
                        'file' => 'assets/app.versioned.js',
                        'imports' => [
                            'import.js',
                        ],
                        'css' => [
                            'assets/app.versioned.css',
                        ],
                    ], $chunk);
                },
                'import.js' => function () use ($url, $chunk, $buildDir) {
                    $this->assertSame("https://example.com/{$buildDir}/assets/import.versioned.js", $url);
                    $this->assertSame([
                        'file' => 'assets/import.versioned.js',
                    ], $chunk);
                },
                'resources/css/app.css' => function () use ($url, $chunk, $buildDir) {
                    $this->assertSame("https://example.com/{$buildDir}/assets/app.versioned.css", $url);
                    $this->assertSame([
                        'src' => 'resources/css/app.css',
                        'file' => 'assets/app.versioned.css',
                    ], $chunk);
                },
            })();

            return [
                'crossorigin',
                'data-persistent-across-pages' => 'YES',
                'remove-me' => false,
                'keep-me' => true,
                'null' => null,
                'empty-string' => '',
                'zero' => 0,
            ];
        });

        $result = app(Vite::class)(['resources/js/app.js'], $buildDir);

        $this->assertSame(
            '<link rel="preload" as="style" href="https://example.com/' . $buildDir . '/assets/app.versioned.css" general="attribute" crossorigin data-persistent-across-pages="YES" keep-me empty-string="" zero="0" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/app.versioned.js" general="attribute" crossorigin data-persistent-across-pages="YES" keep-me empty-string="" zero="0" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/import.versioned.js" general="attribute" crossorigin data-persistent-across-pages="YES" keep-me empty-string="" zero="0" />'
            . '<link rel="stylesheet" href="https://example.com/' . $buildDir . '/assets/app.versioned.css" />'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/app.versioned.js"></script>',
            $result->toHtml()
        );

        $this->assertSame([
            "https://example.com/{$buildDir}/assets/app.versioned.css" => [
                'rel="preload"',
                'as="style"',
                'general="attribute"',
                'crossorigin',
                'data-persistent-across-pages="YES"',
                'keep-me',
                'empty-string=""',
                'zero="0"',
            ],
            "https://example.com/{$buildDir}/assets/app.versioned.js" => [
                'rel="modulepreload"',
                'as="script"',
                'general="attribute"',
                'crossorigin',
                'data-persistent-across-pages="YES"',
                'keep-me',
                'empty-string=""',
                'zero="0"',
            ],
            "https://example.com/{$buildDir}/assets/import.versioned.js" => [
                'rel="modulepreload"',
                'as="script"',
                'general="attribute"',
                'crossorigin',
                'data-persistent-across-pages="YES"',
                'keep-me',
                'empty-string=""',
                'zero="0"',
            ],
        ], ViteFacade::preloadedAssets());
    }

    public function testItCanSuppressPreloadTagGeneration(): void
    {
        $buildDir = Str::random();
        $this->makeViteManifest([
            'resources/js/app.js' => [
                'src' => 'resources/js/app.js',
                'file' => 'assets/app.versioned.js',
                'imports' => [
                    'import.js',
                    'import-nopreload.js',
                ],
                'css' => [
                    'assets/app.versioned.css',
                    'assets/app-nopreload.versioned.css',
                ],
            ],
            'resources/js/app-nopreload.js' => [
                'src' => 'resources/js/app-nopreload.js',
                'file' => 'assets/app-nopreload.versioned.js',
            ],
            'import.js' => [
                'file' => 'assets/import.versioned.js',
            ],
            'import-nopreload.js' => [
                'file' => 'assets/import-nopreload.versioned.js',
            ],
            'resources/css/app.css' => [
                'src' => 'resources/css/app.css',
                'file' => 'assets/app.versioned.css',
            ],
            'resources/css/app-nopreload.css' => [
                'src' => 'resources/css/app-nopreload.css',
                'file' => 'assets/app-nopreload.versioned.css',
            ],
        ], $buildDir);
        ViteFacade::usePreloadTagAttributes(function ($src, $url, $chunk, $manifest) use ($buildDir) {
            $this->assertSame([
                'resources/js/app.js' => [
                    'src' => 'resources/js/app.js',
                    'file' => 'assets/app.versioned.js',
                    'imports' => [
                        'import.js',
                        'import-nopreload.js',
                    ],
                    'css' => [
                        'assets/app.versioned.css',
                        'assets/app-nopreload.versioned.css',
                    ],
                ],
                'resources/js/app-nopreload.js' => [
                    'src' => 'resources/js/app-nopreload.js',
                    'file' => 'assets/app-nopreload.versioned.js',
                ],
                'import.js' => [
                    'file' => 'assets/import.versioned.js',
                ],
                'import-nopreload.js' => [
                    'file' => 'assets/import-nopreload.versioned.js',
                ],
                'resources/css/app.css' => [
                    'src' => 'resources/css/app.css',
                    'file' => 'assets/app.versioned.css',
                ],
                'resources/css/app-nopreload.css' => [
                    'src' => 'resources/css/app-nopreload.css',
                    'file' => 'assets/app-nopreload.versioned.css',
                ],
            ], $manifest);

            (match ($src) {
                'resources/js/app.js' => function () use ($url, $chunk, $buildDir) {
                    $this->assertSame("https://example.com/{$buildDir}/assets/app.versioned.js", $url);
                    $this->assertSame([
                        'src' => 'resources/js/app.js',
                        'file' => 'assets/app.versioned.js',
                        'imports' => [
                            'import.js',
                            'import-nopreload.js',
                        ],
                        'css' => [
                            'assets/app.versioned.css',
                            'assets/app-nopreload.versioned.css',
                        ],
                    ], $chunk);
                },
                'resources/js/app-nopreload.js' => function () use ($url, $chunk, $buildDir) {
                    $this->assertSame("https://example.com/{$buildDir}/assets/app-nopreload.versioned.js", $url);
                    $this->assertSame([
                        'src' => 'resources/js/app-nopreload.js',
                        'file' => 'assets/app-nopreload.versioned.js',
                    ], $chunk);
                },
                'import.js' => function () use ($url, $chunk, $buildDir) {
                    $this->assertSame("https://example.com/{$buildDir}/assets/import.versioned.js", $url);
                    $this->assertSame([
                        'file' => 'assets/import.versioned.js',
                    ], $chunk);
                },
                'import-nopreload.js' => function () use ($url, $chunk, $buildDir) {
                    $this->assertSame("https://example.com/{$buildDir}/assets/import-nopreload.versioned.js", $url);
                    $this->assertSame([
                        'file' => 'assets/import-nopreload.versioned.js',
                    ], $chunk);
                },
                'resources/css/app.css' => function () use ($url, $chunk, $buildDir) {
                    $this->assertSame("https://example.com/{$buildDir}/assets/app.versioned.css", $url);
                    $this->assertSame([
                        'src' => 'resources/css/app.css',
                        'file' => 'assets/app.versioned.css',
                    ], $chunk);
                },
                'resources/css/app-nopreload.css' => function () use ($url, $chunk, $buildDir) {
                    $this->assertSame("https://example.com/{$buildDir}/assets/app-nopreload.versioned.css", $url);
                    $this->assertSame([
                        'src' => 'resources/css/app-nopreload.css',
                        'file' => 'assets/app-nopreload.versioned.css',
                    ], $chunk);
                },
            })();

            return Str::contains($src, '-nopreload') ? false : [];
        });

        $result = app(Vite::class)(['resources/js/app.js', 'resources/js/app-nopreload.js'], $buildDir);

        $this->assertSame(
            '<link rel="preload" as="style" href="https://example.com/' . $buildDir . '/assets/app.versioned.css" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/app.versioned.js" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/import.versioned.js" />'
            . '<link rel="stylesheet" href="https://example.com/' . $buildDir . '/assets/app.versioned.css" />'
            . '<link rel="stylesheet" href="https://example.com/' . $buildDir . '/assets/app-nopreload.versioned.css" />'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/app.versioned.js"></script>'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/app-nopreload.versioned.js"></script>',
            $result->toHtml()
        );

        $this->assertSame([
            "https://example.com/{$buildDir}/assets/app.versioned.css" => [
                'rel="preload"',
                'as="style"',
            ],
            "https://example.com/{$buildDir}/assets/app.versioned.js" => [
                'rel="modulepreload"',
                'as="script"',
            ],
            "https://example.com/{$buildDir}/assets/import.versioned.js" => [
                'rel="modulepreload"',
                'as="script"',
            ],
        ], ViteFacade::preloadedAssets());
    }

    public function testPreloadAssetsGetAssetNonce(): void
    {
        $buildDir = Str::random();
        $this->makeViteManifest([
            'resources/js/app.js' => [
                'src' => 'resources/js/app.js',
                'file' => 'assets/app.versioned.js',
                'css' => [
                    'assets/app.versioned.css',
                ],
            ],
            'resources/css/app.css' => [
                'src' => 'resources/css/app.css',
                'file' => 'assets/app.versioned.css',
            ],
        ], $buildDir);
        ViteFacade::useCspNonce('expected-nonce');

        $result = app(Vite::class)(['resources/js/app.js'], $buildDir);

        $this->assertSame(
            '<link rel="preload" as="style" href="https://example.com/' . $buildDir . '/assets/app.versioned.css" nonce="expected-nonce" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/app.versioned.js" nonce="expected-nonce" />'
            . '<link rel="stylesheet" href="https://example.com/' . $buildDir . '/assets/app.versioned.css" nonce="expected-nonce" />'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/app.versioned.js" nonce="expected-nonce"></script>',
            $result->toHtml()
        );

        $this->assertSame([
            "https://example.com/{$buildDir}/assets/app.versioned.css" => [
                'rel="preload"',
                'as="style"',
                'nonce="expected-nonce"',
            ],
            "https://example.com/{$buildDir}/assets/app.versioned.js" => [
                'rel="modulepreload"',
                'as="script"',
                'nonce="expected-nonce"',
            ],
        ], ViteFacade::preloadedAssets());
    }

    public function testCrossoriginAttributeIsInheritedByPreloadTags(): void
    {
        $buildDir = Str::random();
        $this->makeViteManifest([
            'resources/js/app.js' => [
                'src' => 'resources/js/app.js',
                'file' => 'assets/app.versioned.js',
                'css' => [
                    'assets/app.versioned.css',
                ],
            ],
            'resources/css/app.css' => [
                'src' => 'resources/css/app.css',
                'file' => 'assets/app.versioned.css',
            ],
        ], $buildDir);
        ViteFacade::useScriptTagAttributes([
            'crossorigin' => 'script-crossorigin',
        ]);
        ViteFacade::useStyleTagAttributes([
            'crossorigin' => 'style-crossorigin',
        ]);

        $result = app(Vite::class)(['resources/js/app.js'], $buildDir);

        $this->assertSame(
            '<link rel="preload" as="style" href="https://example.com/' . $buildDir . '/assets/app.versioned.css" crossorigin="style-crossorigin" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/app.versioned.js" crossorigin="script-crossorigin" />'
            . '<link rel="stylesheet" href="https://example.com/' . $buildDir . '/assets/app.versioned.css" crossorigin="style-crossorigin" />'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/app.versioned.js" crossorigin="script-crossorigin"></script>',
            $result->toHtml()
        );

        $this->assertSame([
            "https://example.com/{$buildDir}/assets/app.versioned.css" => [
                'rel="preload"',
                'as="style"',
                'crossorigin="style-crossorigin"',
            ],
            "https://example.com/{$buildDir}/assets/app.versioned.js" => [
                'rel="modulepreload"',
                'as="script"',
                'crossorigin="script-crossorigin"',
            ],
        ], ViteFacade::preloadedAssets());
    }

    public function testItCanConfigureTheManifestFilename(): void
    {
        $buildDir = Str::random();
        if (! file_exists(public_path($buildDir))) {
            mkdir(public_path($buildDir), recursive: true);
        }
        $contents = json_encode([
            'resources/js/app.js' => [
                'src' => 'resources/js/app-from-custom-manifest.js',
                'file' => 'assets/app-from-custom-manifest.versioned.js',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        file_put_contents(public_path("{$buildDir}/custom-manifest.json"), $contents);

        ViteFacade::useManifestFilename('custom-manifest.json');

        $result = app(Vite::class)(['resources/js/app.js'], $buildDir);

        $this->assertSame(
            '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/app-from-custom-manifest.versioned.js" />'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/app-from-custom-manifest.versioned.js"></script>',
            $result->toHtml()
        );
    }

    public function testItOnlyOutputsUniquePreloadTags(): void
    {
        $buildDir = Str::random();
        $this->makeViteManifest([
            'resources/js/app.css' => [
                'file' => 'assets/app-versioned.css',
                'src' => 'resources/js/app.css',
            ],
            'resources/js/Pages/Welcome.vue' => [
                'file' => 'assets/Welcome-versioned.js',
                'src' => 'resources/js/Pages/Welcome.vue',
                'imports' => [
                    'resources/js/app.js',
                ],
            ],
            'resources/js/app.js' => [
                'file' => 'assets/app-versioned.js',
                'src' => 'resources/js/app.js',
                'css' => [
                    'assets/app-versioned.css',
                ],
            ],
        ], $buildDir);

        $result = app(Vite::class)(['resources/js/app.js', 'resources/js/Pages/Welcome.vue'], $buildDir);

        $this->assertSame(
            '<link rel="preload" as="style" href="https://example.com/' . $buildDir . '/assets/app-versioned.css" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/app-versioned.js" />'
            . '<link rel="modulepreload" as="script" href="https://example.com/' . $buildDir . '/assets/Welcome-versioned.js" />'
            . '<link rel="stylesheet" href="https://example.com/' . $buildDir . '/assets/app-versioned.css" />'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/app-versioned.js"></script>'
            . '<script type="module" src="https://example.com/' . $buildDir . '/assets/Welcome-versioned.js"></script>',
            $result->toHtml()
        );

        $this->assertSame([
            "https://example.com/{$buildDir}/assets/app-versioned.css" => [
                'rel="preload"',
                'as="style"',
            ],
            "https://example.com/{$buildDir}/assets/app-versioned.js" => [
                'rel="modulepreload"',
                'as="script"',
            ],
            "https://example.com/{$buildDir}/assets/Welcome-versioned.js" => [
                'rel="modulepreload"',
                'as="script"',
            ],
        ], ViteFacade::preloadedAssets());
    }

    public function testItRetrievesAssetContent(): void
    {
        $this->makeViteManifest();

        $this->makeAsset('/app.versioned.js', 'some content');

        $content = ViteFacade::content('resources/js/app.js');

        $this->assertSame('some content', $content);
    }

    public function testItThrowsWhenUnableToFindFileToRetrieveContent(): void
    {
        $this->makeViteManifest();

        $this->expectExceptionObject(new ViteException('Unable to locate file from Vite manifest: ' . public_path('build/assets/app.versioned.js')));

        ViteFacade::content('resources/js/app.js');
    }

    public function testItThrowsWhenManifestAssetDisappearsBeforeItCanBeRead(): void
    {
        $this->makeViteManifest();

        $this->withUnreadableViteStream(function (string $path): void {
            $vite = new class($this->tempDir, $path) extends Vite {
                public function __construct(
                    protected string $root,
                    protected string $unreadablePath,
                ) {
                }

                public function isRunningHot(): bool
                {
                    return false;
                }

                protected function publicPath(string $path): string
                {
                    return str_ends_with($path, '/manifest.json')
                        ? $this->root . '/' . $path
                        : $this->unreadablePath . '/' . $path;
                }
            };

            $this->expectException(ViteException::class);
            $this->expectExceptionMessageIsOrContains('Unable to read file from Vite manifest');

            $vite->content('resources/js/app.js');
        });
    }

    public function testItCanPrefetchEntrypoint(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/Fixtures/prefetching-manifest.json'));
        $buildDir = Str::random();
        $this->makeViteManifest($manifest, $buildDir);

        $html = (string) ViteFacade::withEntryPoints(['resources/js/app.js'])->useBuildDirectory($buildDir)->prefetch(concurrency: 3)->toHtml();

        $expectedAssets = Js::from([
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ConfirmPassword-CDwcgU8E.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/GuestLayout-BY3LC-73.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/TextInput-C8CCB_U_.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/PrimaryButton-DuXwr-9M.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ApplicationLogo-BhIZH06z.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/_plugin-vue_export-helper-DlAUqK2U.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ForgotPassword-B0WWE0BO.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Login-DAFSdGSW.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Register-CfYQbTlA.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ResetPassword-BNl7a4X1.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/VerifyEmail-CyukB_SZ.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Dashboard-DM_LxQy2.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/AuthenticatedLayout-DfWF52N1.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Edit-CYV2sXpe.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/DeleteUserForm-B1oHFaVP.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/UpdatePasswordForm-CaeWqGla.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/UpdateProfileInformationForm-CJwkYwQQ.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Welcome-D_7l79PQ.js"),
        ]);
        $this->assertSame(<<<HTML
        <link rel="preload" as="style" href="https://example.com/{$buildDir}/assets/index-B3s1tYeC.css" /><link rel="modulepreload" as="script" href="https://example.com/{$buildDir}/assets/app-lliD09ip.js" /><link rel="modulepreload" as="script" href="https://example.com/{$buildDir}/assets/index-BSdK3M0e.js" /><link rel="stylesheet" href="https://example.com/{$buildDir}/assets/index-B3s1tYeC.css" /><script type="module" src="https://example.com/{$buildDir}/assets/app-lliD09ip.js"></script>
        <script>
             window.addEventListener('load', () => window.setTimeout(() => {
                const makeLink = (asset) => {
                    const link = document.createElement('link')

                    Object.keys(asset).forEach((attribute) => {
                        link.setAttribute(attribute, asset[attribute])
                    })

                    return link
                }

                const loadNext = (assets, count) => window.setTimeout(() => {
                    if (count > assets.length) {
                        count = assets.length

                        if (count === 0) {
                            return
                        }
                    }

                    const fragment = new DocumentFragment

                    while (count > 0) {
                        const link = makeLink(assets.shift())
                        fragment.append(link)
                        count--

                        if (assets.length) {
                            link.onload = () => loadNext(assets, 1)
                            link.onerror = () => loadNext(assets, 1)
                        }
                    }

                    document.head.append(fragment)
                })

                loadNext({$expectedAssets}, 3)
            }))
        </script>
        HTML, $html);
    }

    public function testItHandlesSpecifyingPageWithAppJs(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/Fixtures/prefetching-manifest.json'));
        $buildDir = Str::random();
        $this->makeViteManifest($manifest, $buildDir);

        $html = (string) ViteFacade::withEntryPoints(['resources/js/app.js', 'resources/js/Pages/Auth/Login.vue'])->useBuildDirectory($buildDir)->prefetch(concurrency: 3)->toHtml();

        $expectedAssets = Js::from([
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ConfirmPassword-CDwcgU8E.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ForgotPassword-B0WWE0BO.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Register-CfYQbTlA.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ResetPassword-BNl7a4X1.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/VerifyEmail-CyukB_SZ.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Dashboard-DM_LxQy2.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/AuthenticatedLayout-DfWF52N1.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Edit-CYV2sXpe.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/DeleteUserForm-B1oHFaVP.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/UpdatePasswordForm-CaeWqGla.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/UpdateProfileInformationForm-CJwkYwQQ.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Welcome-D_7l79PQ.js"),
        ]);
        $this->assertStringContainsString(<<<JAVASCRIPT
                loadNext({$expectedAssets}, 3)
            JAVASCRIPT, $html);
    }

    public function testItCanSpecifyWaterfallChunks(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/Fixtures/prefetching-manifest.json'));
        $buildDir = Str::random();
        $this->makeViteManifest($manifest, $buildDir);

        $html = (string) ViteFacade::withEntryPoints(['resources/js/app.js'])->useBuildDirectory($buildDir)->prefetch(concurrency: 10)->toHtml();

        $expectedAssets = Js::from([
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ConfirmPassword-CDwcgU8E.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/GuestLayout-BY3LC-73.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/TextInput-C8CCB_U_.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/PrimaryButton-DuXwr-9M.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ApplicationLogo-BhIZH06z.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/_plugin-vue_export-helper-DlAUqK2U.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ForgotPassword-B0WWE0BO.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Login-DAFSdGSW.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Register-CfYQbTlA.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ResetPassword-BNl7a4X1.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/VerifyEmail-CyukB_SZ.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Dashboard-DM_LxQy2.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/AuthenticatedLayout-DfWF52N1.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Edit-CYV2sXpe.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/DeleteUserForm-B1oHFaVP.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/UpdatePasswordForm-CaeWqGla.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/UpdateProfileInformationForm-CJwkYwQQ.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Welcome-D_7l79PQ.js"),
        ]);
        $this->assertStringContainsString(<<<JAVASCRIPT
                loadNext({$expectedAssets}, 10)
            JAVASCRIPT, $html);
    }

    public function testItCanPrefetchAggressively(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/Fixtures/prefetching-manifest.json'));
        $buildDir = Str::random();
        $this->makeViteManifest($manifest, $buildDir);

        $html = (string) ViteFacade::withEntryPoints(['resources/js/app.js'])->useBuildDirectory($buildDir)->prefetch()->toHtml();

        $expectedAssets = Js::from([
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ConfirmPassword-CDwcgU8E.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/GuestLayout-BY3LC-73.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/TextInput-C8CCB_U_.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/PrimaryButton-DuXwr-9M.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ApplicationLogo-BhIZH06z.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/_plugin-vue_export-helper-DlAUqK2U.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ForgotPassword-B0WWE0BO.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Login-DAFSdGSW.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Register-CfYQbTlA.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ResetPassword-BNl7a4X1.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/VerifyEmail-CyukB_SZ.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Dashboard-DM_LxQy2.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/AuthenticatedLayout-DfWF52N1.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Edit-CYV2sXpe.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/DeleteUserForm-B1oHFaVP.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/UpdatePasswordForm-CaeWqGla.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/UpdateProfileInformationForm-CJwkYwQQ.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Welcome-D_7l79PQ.js"),
        ]);

        $this->assertSame(<<<HTML
        <link rel="preload" as="style" href="https://example.com/{$buildDir}/assets/index-B3s1tYeC.css" /><link rel="modulepreload" as="script" href="https://example.com/{$buildDir}/assets/app-lliD09ip.js" /><link rel="modulepreload" as="script" href="https://example.com/{$buildDir}/assets/index-BSdK3M0e.js" /><link rel="stylesheet" href="https://example.com/{$buildDir}/assets/index-B3s1tYeC.css" /><script type="module" src="https://example.com/{$buildDir}/assets/app-lliD09ip.js"></script>
        <script>
             window.addEventListener('load', () => window.setTimeout(() => {
                const makeLink = (asset) => {
                    const link = document.createElement('link')

                    Object.keys(asset).forEach((attribute) => {
                        link.setAttribute(attribute, asset[attribute])
                    })

                    return link
                }

                const fragment = new DocumentFragment;
                {$expectedAssets}.forEach((asset) => fragment.append(makeLink(asset)))
                document.head.append(fragment)
             }))
        </script>
        HTML, $html);
    }

    public function testPrefetchSkipsAssetsExcludedByThePreloadResolver(): void
    {
        $buildDir = Str::random();
        $this->makeViteManifest(json_decode(file_get_contents(__DIR__ . '/Fixtures/prefetching-manifest.json')), $buildDir);

        $html = ViteFacade::withEntryPoints(['resources/js/app.js'])->useBuildDirectory($buildDir)->prefetch()
            ->usePreloadTagAttributes(static fn (?string $src) => $src === 'resources/js/Pages/Auth/Login.vue' ? false : [])
            ->toHtml();

        $this->assertStringNotContainsString('Login-DAFSdGSW.js', $html);
        $this->assertStringContainsString('ForgotPassword-B0WWE0BO.js', $html);
    }

    public function testAddsAttributesToPrefetchTags(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/Fixtures/prefetching-manifest.json'));
        $buildDir = Str::random();
        $this->makeViteManifest($manifest, $buildDir);

        $html = (string) tap(ViteFacade::withEntryPoints(['resources/js/app.js'])->useBuildDirectory($buildDir)->prefetch(concurrency: 3))->useCspNonce('abc123')->toHtml();

        $expectedAssets = Js::from([
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ConfirmPassword-CDwcgU8E.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/GuestLayout-BY3LC-73.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/TextInput-C8CCB_U_.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/PrimaryButton-DuXwr-9M.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ApplicationLogo-BhIZH06z.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/_plugin-vue_export-helper-DlAUqK2U.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ForgotPassword-B0WWE0BO.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Login-DAFSdGSW.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Register-CfYQbTlA.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ResetPassword-BNl7a4X1.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/VerifyEmail-CyukB_SZ.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Dashboard-DM_LxQy2.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/AuthenticatedLayout-DfWF52N1.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Edit-CYV2sXpe.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/DeleteUserForm-B1oHFaVP.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/UpdatePasswordForm-CaeWqGla.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/UpdateProfileInformationForm-CJwkYwQQ.js", ['nonce' => 'abc123']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Welcome-D_7l79PQ.js", ['nonce' => 'abc123']),
        ]);
        $this->assertStringContainsString(<<<JAVASCRIPT
                loadNext({$expectedAssets}, 3)
        JAVASCRIPT, $html);
    }

    public function testItNormalisesAttributes(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/Fixtures/prefetching-manifest.json'));
        $buildDir = Str::random();
        $this->makeViteManifest($manifest, $buildDir);

        $html = (string) tap(ViteFacade::withEntryPoints(['resources/js/app.js']))->useBuildDirectory($buildDir)->prefetch(concurrency: 3)->usePreloadTagAttributes([
            'key' => 'value',
            'key-only',
            'true-value' => true,
            'false-value' => false,
            'null-value' => null,
        ])->toHtml();

        $expectedAssets = Js::from([
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ConfirmPassword-CDwcgU8E.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/GuestLayout-BY3LC-73.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/TextInput-C8CCB_U_.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/PrimaryButton-DuXwr-9M.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ApplicationLogo-BhIZH06z.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/_plugin-vue_export-helper-DlAUqK2U.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ForgotPassword-B0WWE0BO.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Login-DAFSdGSW.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Register-CfYQbTlA.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ResetPassword-BNl7a4X1.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/VerifyEmail-CyukB_SZ.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Dashboard-DM_LxQy2.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/AuthenticatedLayout-DfWF52N1.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Edit-CYV2sXpe.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/DeleteUserForm-B1oHFaVP.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/UpdatePasswordForm-CaeWqGla.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/UpdateProfileInformationForm-CJwkYwQQ.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Welcome-D_7l79PQ.js", ['key' => 'value', 'key-only' => 'key-only', 'true-value' => 'true-value']),
        ]);

        $this->assertStringContainsString(<<<JAVASCRIPT
                loadNext({$expectedAssets}, 3)
        JAVASCRIPT, $html);
    }

    public function testItPrefetchesCss(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/Fixtures/prefetching-manifest.json'));
        $buildDir = Str::random();
        $this->makeViteManifest($manifest, $buildDir);

        $html = (string) ViteFacade::withEntryPoints(['resources/js/admin.js'])->useBuildDirectory($buildDir)->prefetch(concurrency: 3)->toHtml();

        $expectedAssets = Js::from([
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ConfirmPassword-CDwcgU8E.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/GuestLayout-BY3LC-73.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/TextInput-C8CCB_U_.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/PrimaryButton-DuXwr-9M.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ApplicationLogo-BhIZH06z.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/_plugin-vue_export-helper-DlAUqK2U.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ForgotPassword-B0WWE0BO.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Login-DAFSdGSW.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Register-CfYQbTlA.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/ResetPassword-BNl7a4X1.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/VerifyEmail-CyukB_SZ.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Dashboard-DM_LxQy2.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/AuthenticatedLayout-DfWF52N1.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Edit-CYV2sXpe.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/DeleteUserForm-B1oHFaVP.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/UpdatePasswordForm-CaeWqGla.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/UpdateProfileInformationForm-CJwkYwQQ.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Welcome-D_7l79PQ.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/admin-runtime-import-CRvLQy6v.js"),
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/admin-runtime-import-import-DKMIaPXC.js"),
            ['rel' => 'prefetch', 'as' => 'style', 'href' => "https://example.com/{$buildDir}/assets/admin-runtime-import-BlmN0T4U.css", 'fetchpriority' => 'low'],
        ]);
        $this->assertSame(<<<HTML
        <link rel="preload" as="style" href="https://example.com/{$buildDir}/assets/index-B3s1tYeC.css" /><link rel="preload" as="style" href="https://example.com/{$buildDir}/assets/admin-BctAalm_.css" /><link rel="modulepreload" as="script" href="https://example.com/{$buildDir}/assets/admin-Sefg0Q45.js" /><link rel="modulepreload" as="script" href="https://example.com/{$buildDir}/assets/index-BSdK3M0e.js" /><link rel="stylesheet" href="https://example.com/{$buildDir}/assets/index-B3s1tYeC.css" /><link rel="stylesheet" href="https://example.com/{$buildDir}/assets/admin-BctAalm_.css" /><script type="module" src="https://example.com/{$buildDir}/assets/admin-Sefg0Q45.js"></script>
        <script>
             window.addEventListener('load', () => window.setTimeout(() => {
                const makeLink = (asset) => {
                    const link = document.createElement('link')

                    Object.keys(asset).forEach((attribute) => {
                        link.setAttribute(attribute, asset[attribute])
                    })

                    return link
                }

                const loadNext = (assets, count) => window.setTimeout(() => {
                    if (count > assets.length) {
                        count = assets.length

                        if (count === 0) {
                            return
                        }
                    }

                    const fragment = new DocumentFragment

                    while (count > 0) {
                        const link = makeLink(assets.shift())
                        fragment.append(link)
                        count--

                        if (assets.length) {
                            link.onload = () => loadNext(assets, 1)
                            link.onerror = () => loadNext(assets, 1)
                        }
                    }

                    document.head.append(fragment)
                })

                loadNext({$expectedAssets}, 3)
            }))
        </script>
        HTML, $html);
    }

    public function testSupportCspNonceInPrefetchScript(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/Fixtures/prefetching-manifest.json'));
        $buildDir = Str::random();
        $this->makeViteManifest($manifest, $buildDir);

        $html = (string) tap(ViteFacade::withEntryPoints(['resources/js/app.js']))
            ->useCspNonce('abc123')
            ->useBuildDirectory($buildDir)
            ->prefetch()
            ->toHtml();
        $this->assertStringContainsString('<script nonce="abc123">', $html);

        $html = (string) tap(ViteFacade::withEntryPoints(['resources/js/app.js']))
            ->useCspNonce('abc123')
            ->useBuildDirectory($buildDir)
            ->prefetch(concurrency: 3)
            ->toHtml();
        $this->assertStringContainsString('<script nonce="abc123">', $html);
    }

    public function testItCanConfigureThePrefetchTriggerEvent(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/Fixtures/prefetching-manifest.json'));
        $buildDir = Str::random();
        $this->makeViteManifest($manifest, $buildDir);

        $html = (string) tap(ViteFacade::withEntryPoints(['resources/js/app.js']))
            ->useBuildDirectory($buildDir)
            ->prefetch(event: 'vite:prefetch')
            ->toHtml();
        $this->assertStringNotContainsString("window.addEventListener('load', ", $html);
        $this->assertStringContainsString("window.addEventListener('vite:prefetch', ", $html);
    }

    public function testItCanFlushState(): void
    {
        $this->makeViteManifest();

        ViteFacade::useCspNonce('test-nonce');
        ViteFacade::withEntryPoints(['resources/js/app.js']);
        ViteFacade::__invoke('resources/js/app.js');

        $this->assertNotNull(ViteFacade::cspNonce());
        $this->assertCount(1, ViteFacade::preloadedAssets());

        ViteFacade::flush();

        $this->assertNull(ViteFacade::cspNonce());
        $this->assertCount(0, ViteFacade::preloadedAssets());
        $this->assertSame('', ViteFacade::toHtml());
    }

    public function testResolveImportsVisitsSharedChunksOnlyOnce(): void
    {
        $manifest = $this->sharedChunksManifest();

        $vite = new class extends Vite {
            public function exposedResolveImports(array $manifest, array $chunk): array
            {
                return $this->resolveImports($manifest, $chunk);
            }
        };

        $this->assertSame(
            ['_a.js', '_shared.js', '_leaf.js', '_b.js'],
            $vite->exposedResolveImports($manifest, $manifest['resources/js/app.js'])
        );
    }

    public function testItRendersSharedChunksOnlyOnce(): void
    {
        $buildDir = Str::random();
        $this->makeViteManifest($this->sharedChunksManifest(), $buildDir);

        $html = app(Vite::class)->usePrefetchStrategy('aggressive')(['resources/js/app.js'], $buildDir)->toHtml();

        $expectedAssets = Js::from([
            $this->prefetchScriptAsset("https://example.com/{$buildDir}/assets/Show.versioned.js"),
        ]);
        $this->assertSame(<<<HTML
        <link rel="preload" as="style" href="https://example.com/{$buildDir}/assets/shared.versioned.css" /><link rel="preload" as="style" href="https://example.com/{$buildDir}/assets/leaf.versioned.css" /><link rel="modulepreload" as="script" href="https://example.com/{$buildDir}/assets/app.versioned.js" /><link rel="modulepreload" as="script" href="https://example.com/{$buildDir}/assets/a.versioned.js" /><link rel="modulepreload" as="script" href="https://example.com/{$buildDir}/assets/shared.versioned.js" /><link rel="modulepreload" as="script" href="https://example.com/{$buildDir}/assets/leaf.versioned.js" /><link rel="modulepreload" as="script" href="https://example.com/{$buildDir}/assets/b.versioned.js" /><link rel="stylesheet" href="https://example.com/{$buildDir}/assets/shared.versioned.css" /><link rel="stylesheet" href="https://example.com/{$buildDir}/assets/leaf.versioned.css" /><script type="module" src="https://example.com/{$buildDir}/assets/app.versioned.js"></script>
        <script>
             window.addEventListener('load', () => window.setTimeout(() => {
                const makeLink = (asset) => {
                    const link = document.createElement('link')

                    Object.keys(asset).forEach((attribute) => {
                        link.setAttribute(attribute, asset[attribute])
                    })

                    return link
                }

                const fragment = new DocumentFragment;
                {$expectedAssets}.forEach((asset) => fragment.append(makeLink(asset)))
                document.head.append(fragment)
             }))
        </script>
        HTML, $html);
    }

    protected function sharedChunksManifest(): array
    {
        return [
            'resources/js/app.js' => [
                'src' => 'resources/js/app.js',
                'file' => 'assets/app.versioned.js',
                'imports' => ['_a.js', '_b.js'],
                'dynamicImports' => ['resources/js/Pages/Show.vue'],
                'isEntry' => true,
            ],
            'resources/js/Pages/Show.vue' => [
                'src' => 'resources/js/Pages/Show.vue',
                'file' => 'assets/Show.versioned.js',
                'imports' => ['_a.js', '_shared.js'],
                'isDynamicEntry' => true,
            ],
            '_a.js' => [
                'file' => 'assets/a.versioned.js',
                'imports' => ['_shared.js'],
            ],
            '_b.js' => [
                'file' => 'assets/b.versioned.js',
                'imports' => ['_shared.js'],
            ],
            '_shared.js' => [
                'file' => 'assets/shared.versioned.js',
                'imports' => ['_leaf.js'],
                'css' => ['assets/shared.versioned.css'],
            ],
            '_leaf.js' => [
                'file' => 'assets/leaf.versioned.js',
                'css' => ['assets/leaf.versioned.css'],
            ],
            'resources/css/shared.css' => [
                'src' => 'resources/css/shared.css',
                'file' => 'assets/shared.versioned.css',
            ],
        ];
    }

    protected function makeViteManifest($contents = null, $path = 'build')
    {
        if (! file_exists(public_path($path))) {
            mkdir(public_path($path), 0777, true);
        }

        $manifest = json_encode($contents ?? [
            'resources/js/app.js' => [
                'src' => 'resources/js/app.js',
                'file' => 'assets/app.versioned.js',
            ],
            'resources/js/app-with-css-import.js' => [
                'src' => 'resources/js/app-with-css-import.js',
                'file' => 'assets/app-with-css-import.versioned.js',
                'css' => [
                    'assets/imported-css.versioned.css',
                ],
            ],
            'resources/css/imported-css.css' => [
                // 'src' => 'resources/css/imported-css.css',
                'file' => 'assets/imported-css.versioned.css',
            ],
            'resources/js/app-with-shared-css.js' => [
                'src' => 'resources/js/app-with-shared-css.js',
                'file' => 'assets/app-with-shared-css.versioned.js',
                'imports' => [
                    '_someFile.js',
                ],
            ],
            'resources/css/app.css' => [
                'src' => 'resources/css/app.css',
                'file' => 'assets/app.versioned.css',
            ],
            '_someFile.js' => [
                'file' => 'assets/someFile.versioned.js',
                'css' => [
                    'assets/shared-css.versioned.css',
                ],
            ],
            'resources/css/shared-css' => [
                'src' => 'resources/css/shared-css',
                'file' => 'assets/shared-css.versioned.css',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        file_put_contents(public_path("{$path}/manifest.json"), $manifest);
    }

    protected function makeAsset($asset, $content)
    {
        $path = public_path('build/assets');

        if (! file_exists($path)) {
            mkdir($path, recursive: true);
        }

        file_put_contents($path . '/' . $asset, $content);
    }

    protected function prefetchScriptAsset(string $url, array $attributes = []): array
    {
        return [
            'rel' => 'prefetch',
            'as' => 'script',
            'href' => $url,
            ...$attributes,
            'fetchpriority' => 'low',
        ];
    }

    protected function makeViteHotFile($path = null)
    {
        $path ??= public_path('hot');

        file_put_contents($path, 'http://localhost:3000');
    }

    protected function withUnreadableViteStream(callable $callback): mixed
    {
        $scheme = 'hypervel-vite-unreadable';

        $this->assertTrue(stream_wrapper_register($scheme, ViteUnreadableStreamWrapper::class));

        try {
            return $callback($scheme . '://file');
        } finally {
            stream_wrapper_unregister($scheme);
        }
    }
}

class ViteUnreadableStreamWrapper
{
    public mixed $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return false;
    }

    public function url_stat(string $path, int $flags): array
    {
        return [
            2 => 0100444,
            7 => 1,
            'mode' => 0100444,
            'size' => 1,
        ];
    }
}
