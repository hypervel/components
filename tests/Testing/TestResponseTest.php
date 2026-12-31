<?php

declare(strict_types=1);

namespace Hypervel\Tests\Testing\TestResponseTest;

use ArgumentCountError;
use Exception;
use Hypervel\Container\Container;
use Hypervel\Contracts\Session\Session as SessionContract;
use Hypervel\Contracts\View\View;
use Hypervel\Cookie\CookieValuePrefix;
use Hypervel\Database\Eloquent\Collection as EloquentCollection;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Encryption\Encrypter;
use Hypervel\Http\IterableStreamedResponse;
use Hypervel\Http\JsonResponse;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Http\Response;
use Hypervel\Routing\Redirector;
use Hypervel\Routing\RouteCollection;
use Hypervel\Routing\UrlGenerator;
use Hypervel\Session\ArraySessionHandler;
use Hypervel\Session\NullSessionHandler;
use Hypervel\Session\Store;
use Hypervel\Support\Collection;
use Hypervel\Support\Json;
use Hypervel\Support\MessageBag;
use Hypervel\Support\Uri;
use Hypervel\Support\ViewErrorBag;
use Hypervel\Testing\Fluent\AssertableJson;
use Hypervel\Testing\TestResponse;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JsonSerializable;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\ExpectationFailedException;
use stdClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\VarDumper\VarDumper;

use function fpassthru;
use function fwrite;
use function json_decode;
use function json_encode;
use function rewind;
use function str_repeat;
use function time;

class TestResponseTest extends TestCase
{
    use VerifiesDoubles;

    public function testAssertViewIs(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'getData' => ['foo' => 'bar'],
            'name' => 'dir.my-view',
        ]);

        $response->assertViewIs('dir.my-view');
    }

    public function testAssertViewHas(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foo' => 'bar'],
        ]);

        $response->assertViewHas('foo');
    }

    public function testAssertViewHasModel(): void
    {
        $model = new TestModel(['id' => 1]);

        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foo' => $model],
        ]);

        $response->assertViewHas('foo', $model);
    }

    public function testAssertViewHasWithClosure(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foo' => 'bar'],
        ]);

        $response->assertViewHas('foo', function ($value) {
            return $value === 'bar';
        });
    }

    public function testAssertViewHasWithValue(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foo' => 'bar'],
        ]);

        $response->assertViewHas('foo', 'bar');
    }

    public function testAssertViewHasNested(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => [
                'foo' => [
                    'nested' => 'bar',
                ],
            ],
        ]);

        $response->assertViewHas('foo.nested');
    }

    public function testAssertViewHasWithNestedValue(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => [
                'foo' => [
                    'nested' => 'bar',
                ],
            ],
        ]);

        $response->assertViewHas('foo.nested', 'bar');
    }

    public function testAssertViewHasEloquentCollection(): void
    {
        $collection = new EloquentCollection([
            new TestModel(['id' => 1]),
            new TestModel(['id' => 2]),
            new TestModel(['id' => 3]),
        ]);

        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foos' => $collection],
        ]);

        $response->assertViewHas('foos', $collection);
    }

    public function testAssertViewHasEloquentCollectionRespectsOrder(): void
    {
        $collection = new EloquentCollection([
            new TestModel(['id' => 3]),
            new TestModel(['id' => 2]),
            new TestModel(['id' => 1]),
        ]);

        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foos' => $collection],
        ]);

        $this->expectException(AssertionFailedError::class);

        $response->assertViewHas('foos', $collection->reverse()->values());
    }

    public function testAssertViewHasEloquentCollectionRespectsType(): void
    {
        $actual = new EloquentCollection([
            new TestModel(['id' => 1]),
            new TestModel(['id' => 2]),
        ]);

        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foos' => $actual],
        ]);

        $expected = new EloquentCollection([
            new AnotherTestModel(['id' => 1]),
            new AnotherTestModel(['id' => 2]),
        ]);

        $this->expectException(AssertionFailedError::class);

        $response->assertViewHas('foos', $expected);
    }

    public function testAssertViewHasEloquentCollectionRespectsSize(): void
    {
        $actual = new EloquentCollection([
            new TestModel(['id' => 1]),
            new TestModel(['id' => 2]),
        ]);

        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foos' => $actual],
        ]);

        $this->expectException(AssertionFailedError::class);

        $response->assertViewHas('foos', $actual->concat([new TestModel(['id' => 3])]));
    }

    public function testAssertViewHasWithArray(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foo' => 'bar'],
        ]);

        $response->assertViewHas(['foo' => 'bar']);
    }

    public function testViewBatchRejectsASeparateValue(): void
    {
        $response = $this->makeMockResponse(['render' => '', 'gatherData' => ['foo' => 'bar']]);

        $this->expectException(AssertionFailedError::class);
        $response->assertViewHas(['foo' => 'bar'], null);
    }

    public function testAssertViewHasWithNullBinding(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foo' => 'bar', 'empty' => null],
        ]);

        $response->assertViewHas([
            'foo' => 'bar',
            'empty' => null,
        ]);

        $this->expectException(AssertionFailedError::class);
        $response->assertViewHas('foo', null);
    }

    public function testMissingViewDataNeverReachesAPredicate(): void
    {
        $response = $this->makeMockResponse(['render' => '', 'gatherData' => []]);

        $this->expectException(AssertionFailedError::class);
        $response->assertViewHas('missing', static fn (string $value): bool => $value === '');
    }

    public function testAssertViewMissing(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foo' => 'bar'],
        ]);

        $response->assertViewMissing('baz');
    }

    public function testAssertViewMissingNested(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => [
                'foo' => [
                    'nested' => 'bar',
                ],
            ],
        ]);

        $response->assertViewMissing('foo.baz');

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('[foo.nested]');
        $response->assertViewMissing('foo.nested');
    }

    public function testViewData(): void
    {
        $data = ['foo' => 'bar', 'user' => ['name' => 'Taylor'], 'user.id' => null];
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => $data,
        ]);

        $this->assertSame('bar', $response->viewData('foo'));
        $this->assertNull($response->viewData('user.id'));
        $this->assertSame($data, $response->viewData());

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('[user.name]');
        $response->viewData('user.name');
    }

    public function testAssertContent(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'expected response data',
        ]);

        $response->assertContent('expected response data');

        try {
            $response->assertContent('expected');
            $this->fail('xxxx');
        } catch (AssertionFailedError $e) {
            $this->assertSame('Failed asserting that two strings are identical.', $e->getMessage());
        }

        try {
            $response->assertContent('expected response data with extra');
            $this->fail('xxxx');
        } catch (AssertionFailedError $e) {
            $this->assertSame('Failed asserting that two strings are identical.', $e->getMessage());
        }
    }

    public function testAssertStreamedAndAssertNotStreamed(): void
    {
        $notStreamedResponse = $this->makeMockResponse([
            'render' => 'expected response data',
        ]);

        $streamedResponse = TestResponse::fromBaseResponse(
            new StreamedResponse(function () {
                $stream = fopen('php://memory', 'r+');
                fwrite($stream, 'expected response data');
                rewind($stream);
                fpassthru($stream);
            })
        );

        $notStreamedResponse->assertNotStreamed();
        $streamedResponse->assertStreamed();

        try {
            $notStreamedResponse->assertStreamed();
            $this->fail('xxxx');
        } catch (AssertionFailedError $e) {
            $this->assertSame("Expected the response to be streamed, but it wasn't.\nFailed asserting that false is true.", $e->getMessage());
        }

        try {
            $streamedResponse->assertNotStreamed();
            $this->fail('xxxx');
        } catch (AssertionFailedError $e) {
            $this->assertSame("Response was unexpectedly streamed.\nFailed asserting that false is true.", $e->getMessage());
        }
    }

    public function testAssertStreamedContent(): void
    {
        $response = TestResponse::fromBaseResponse(
            new StreamedResponse(function () {
                $stream = fopen('php://memory', 'r+');
                fwrite($stream, 'expected response data');
                rewind($stream);
                fpassthru($stream);
            })
        );

        $response->assertStreamedContent('expected response data');

        try {
            $response->assertStreamedContent('expected');
            $this->fail('xxxx');
        } catch (AssertionFailedError $e) {
            $this->assertSame('Failed asserting that two strings are identical.', $e->getMessage());
        }

        try {
            $response->assertStreamedContent('expected response data with extra');
            $this->fail('xxxx');
        } catch (AssertionFailedError $e) {
            $this->assertSame('Failed asserting that two strings are identical.', $e->getMessage());
        }
    }

    public function testContentAssertionsCaptureStreamedContentOnce(): void
    {
        $invocations = 0;
        $response = TestResponse::fromBaseResponse(
            new StreamedResponse(function () use (&$invocations): void {
                ++$invocations;

                echo '<p>expected response data</p>';
            })
        );

        $response
            ->assertContent('<p>expected response data</p>')
            ->assertSee('expected response data')
            ->assertSeeText('expected response data');

        $this->assertSame('<p>expected response data</p>', $response->getContent());
        $this->assertSame(1, $invocations);
    }

    public function testStreamedContentKeepsWhatAFailedStreamWrote(): void
    {
        $failure = new Exception('The stream failed.');
        $response = TestResponse::fromBaseResponse(
            new StreamedResponse(function () use ($failure): void {
                echo 'partial';

                throw $failure;
            })
        );

        try {
            $response->streamedContent();
            $this->fail('The stream failure was not thrown.');
        } catch (Exception $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame('partial', $response->streamedContent());
    }

    public function testAssertStreamedJsonContent(): void
    {
        $response = TestResponse::fromBaseResponse(
            new StreamedJsonResponse([
                'data' => $this->yieldTestModels(),
            ])
        );

        $response->assertStreamedJsonContent([
            'data' => [
                ['id' => 1],
                ['id' => 2],
                ['id' => 3],
            ],
        ]);

        try {
            $response->assertStreamedJsonContent([
                'data' => [
                    ['id' => 1],
                    ['id' => 2],
                ],
            ]);
            $this->fail('xxxx');
        } catch (AssertionFailedError $e) {
            $this->assertSame('Failed asserting that two strings are identical.', $e->getMessage());
        }

        try {
            $response->assertStreamedContent('not expected response string');
            $this->fail('xxxx');
        } catch (AssertionFailedError $e) {
            $this->assertSame('Failed asserting that two strings are identical.', $e->getMessage());
        }
    }

    public function testAssertStreamedBinaryFile(): void
    {
        $response = TestResponse::fromBaseResponse(
            new BinaryFileResponse(__DIR__ . '/Fixtures/file.json')
        );

        $response->assertStreamedContent('{"foo":"bar"}');

        try {
            $response->assertStreamedContent('not expected response string');
            $this->fail('xxxx');
        } catch (AssertionFailedError $e) {
            $this->assertSame('Failed asserting that two strings are identical.', $e->getMessage());
        }
    }

    public function testAssertStreamedJsonFile(): void
    {
        $response = TestResponse::fromBaseResponse(
            new BinaryFileResponse(__DIR__ . '/Fixtures/file.json')
        );

        $response->assertStreamedJsonContent(['foo' => 'bar']);

        try {
            $response->assertStreamedJsonContent([
                'data' => [
                    ['id' => 1],
                    ['id' => 2],
                ],
            ]);
            $this->fail('xxxx');
        } catch (AssertionFailedError $e) {
            $this->assertSame('Failed asserting that two strings are identical.', $e->getMessage());
        }
    }

    public function testJsonAssertionsOnStreamedJsonContent(): void
    {
        $response = TestResponse::fromBaseResponse(
            new StreamedJsonResponse([
                'data' => $this->yieldTestModels(),
            ])
        );

        $response->assertJsonPath('data', [
            ['id' => 1],
            ['id' => 2],
            ['id' => 3],
        ]);

        try {
            $response->assertJsonPath('data', [
                ['id' => 1],
                ['id' => 2],
            ]);
            $this->fail('The path contains a third item.');
        } catch (AssertionFailedError $e) {
            $this->assertSame("Unexpected value at JSON path [data].\nFailed asserting that two arrays are identical.", $e->getMessage());
        }

        $response->assertJsonCount(3, 'data');

        try {
            $response->assertJsonCount(2, 'data');
            $this->fail('xxxx');
        } catch (AssertionFailedError $e) {
            $this->assertSame("Failed to assert that the response count matched the expected 2\nFailed asserting that actual size 3 matches expected size 2.", $e->getMessage());
        }
    }

    /**
     * Yield the test models.
     */
    public function yieldTestModels(): iterable
    {
        yield new TestModel(['id' => 1]);
        yield new TestModel(['id' => 2]);
        yield new TestModel(['id' => 3]);
    }

    public function testAssertSee(): void
    {
        $response = $this->makeMockResponse([
            'render' => '<ul><li>foo</li><li>bar</li><li>baz</li><li>foo</li></ul>',
        ]);

        $response->assertSee('foo');
        $response->assertSee(['baz', 'bar']);
    }

    public function testAssertSeeCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = $this->makeMockResponse([
            'render' => '<ul><li>foo</li><li>bar</li><li>baz</li><li>foo</li></ul>',
        ]);

        $response->assertSee('item');
        $response->assertSee(['not', 'found']);
    }

    public function testAssertSeeEscaped(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'laravel &amp; php &amp; friends',
        ]);

        $response->assertSee('laravel & php');
        $response->assertSee(['php & friends', 'laravel & php']);
    }

    public function testAssertSeeEscapedCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = $this->makeMockResponse([
            'render' => 'laravel &amp; php &amp; friends',
        ]);

        $response->assertSee('foo & bar');
        $response->assertSee(['bar & baz', 'baz & qux']);
    }

    public function testAssertSeeHtml(): void
    {
        $response = $this->makeMockResponse([
            'render' => '<ul><li>foo</li><li>bar</li><li>baz</li><li>foo</li></ul>',
        ]);

        $response->assertSeeHtml('<li>foo</li>');
        $response->assertSeeHtml(['<li>baz</li>', '<li>bar</li>']);
    }

    public function testAssertSeeHtmlCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = $this->makeMockResponse([
            'render' => '<ul><li>foo</li><li>bar</li><li>baz</li><li>foo</li></ul>',
        ]);

        $response->assertSeeHtml('<li>item</li>');
        $response->assertSeeHtml(['<li>not</li>', '<li>found</li>']);
    }

    #[TestWith(['assertSee', ''])]
    #[TestWith(['assertDontSee', []])]
    #[TestWith(['assertSeeText', []])]
    #[TestWith(['assertDontSeeText', ''])]
    #[TestWith(['assertSeeInOrder', []])]
    #[TestWith(['assertSeeInOrder', ['foo', '']])]
    public function testOutputAssertionsRequireNonEmptySubstrings(string $method, string|array $expected): void
    {
        $response = TestResponse::fromBaseResponse(new Response('foo'));
        $this->expectException(AssertionFailedError::class);
        $response->{$method}($expected);
    }

    public function testOrderedEscapedContentDoesNotMatchRawMarkup(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('<script>raw</script>'));
        $response->assertSeeHtmlInOrder(['<script>', 'raw']);

        $this->expectException(AssertionFailedError::class);
        $response->assertSeeInOrder(['<script>', 'raw']);
    }

    public function testAssertSeeInOrder(): void
    {
        $response = $this->makeMockResponse([
            'render' => '<ul><li>foo</li><li>bar</li><li>baz</li><li>foo</li></ul>',
        ]);

        $response->assertSeeInOrder(['foo', 'bar', 'baz']);

        $response->assertSeeInOrder(['foo', 'bar', 'baz', 'foo']);
    }

    public function testAssertSeeInOrderCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = $this->makeMockResponse([
            'render' => '<ul><li>foo</li><li>bar</li><li>baz</li><li>foo</li></ul>',
        ]);

        $response->assertSeeInOrder(['baz', 'bar', 'foo']);
    }

    public function testAssertSeeInOrderCanFail2(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = $this->makeMockResponse([
            'render' => '<ul><li>foo</li><li>bar</li><li>baz</li><li>foo</li></ul>',
        ]);

        $response->assertSeeInOrder(['foo', 'qux', 'bar', 'baz']);
    }

    public function testAssertSeeHtmlInOrder(): void
    {
        $response = $this->makeMockResponse([
            'render' => '<ul><li>foo</li><li>bar</li><li>baz</li><li>foo</li></ul>',
        ]);

        $response->assertSeeHtmlInOrder(['<li>foo</li>', '<li>bar</li>', '<li>baz</li>']);

        $response->assertSeeHtmlInOrder(['<li>foo</li>', '<li>bar</li>', '<li>baz</li>', '<li>foo</li>']);
    }

    public function testAssertSeeHtmlInOrderCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = $this->makeMockResponse([
            'render' => '<ul><li>foo</li><li>bar</li><li>baz</li><li>foo</li></ul>',
        ]);

        $response->assertSeeHtmlInOrder(['<li>baz</li>', '<li>bar</li>', '<li>foo</li>']);
    }

    public function testAssertSeeHtmlInOrderCanFail2(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = $this->makeMockResponse([
            'render' => '<ul><li>foo</li><li>bar</li><li>baz</li><li>foo</li></ul>',
        ]);

        $response->assertSeeHtmlInOrder(['<li>foo</li>', '<li>qux</li>', '<li>bar</li>', '<li>baz</li>']);
    }

    public function testAssertSeeText(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'foo<strong>bar</strong>baz<strong>qux</strong>',
        ]);

        $response->assertSeeText('foobar');
        $response->assertSeeText(['bazqux', 'foobar']);
    }

    public function testAssertSeeTextCanFail(): void
    {
        $this->expectExceptionObject(new AssertionFailedError('Failed asserting that \'foo<strong>bar</strong>\' contains "bazfoo".'));

        $response = $this->makeMockResponse([
            'render' => 'foo<strong>bar</strong>',
        ]);

        $response->assertSeeText('bazfoo');
        $response->assertSeeText(['bazfoo', 'barqux']);
    }

    public function testAssertSeeTextEscaped(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'laravel &amp; php &amp; friends',
        ]);

        $response->assertSeeText('laravel & php');
        $response->assertSeeText(['php & friends', 'laravel & php']);
    }

    public function testAssertSeeTextWhitespace(): void
    {
        $response = $this->makeMockResponse([
            'render' => <<<'EOT'
<p>
    Hello,
    hypervel &amp; php &amp; friends
</p>,
EOT,
        ]);

        $response->assertSeeText('Hello, hypervel & php & friends');
    }

    public function testAssertSeeTextEscapedCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = $this->makeMockResponse([
            'render' => 'laravel &amp; php &amp; friends',
        ]);

        $response->assertSeeText('foo & bar');
        $response->assertSeeText(['foo & bar', 'bar & baz']);
    }

    public function testAssertSeeTextInOrder(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'foo<strong>bar</strong> baz <strong>foo</strong>',
        ]);

        $response->assertSeeTextInOrder(['foobar', 'baz']);

        $response->assertSeeTextInOrder(['foobar', 'baz', 'foo']);
    }

    public function testAssertSeeTextInOrderEscaped(): void
    {
        $response = $this->makeMockResponse([
            'render' => '<strong>laravel &amp; php</strong> <i>phpstorm &gt; sublime</i>',
        ]);

        $response->assertSeeTextInOrder(['laravel & php', 'phpstorm > sublime']);
    }

    public function testAssertSeeTextInOrderWhitespace(): void
    {
        $response = $this->makeMockResponse([
            'render' => <<<'EOT'
<p>
    Hello,
    hypervel &amp; php &amp; friends
</p>,
EOT,
        ]);

        $response->assertSeeTextInOrder(['Hello', 'hypervel & php', 'friends']);
    }

    public function testAssertSeeTextInOrderCanFail(): void
    {
        $this->expectExceptionObject(new AssertionFailedError('Failed asserting that \'foo<strong>bar</strong> baz <strong>foo</strong>\' contains "foobar" in specified order.'));

        $response = $this->makeMockResponse([
            'render' => 'foo<strong>bar</strong> baz <strong>foo</strong>',
        ]);

        $response->assertSeeTextInOrder(['baz', 'foobar']);
    }

    public function testAssertSeeTextInOrderCanFail2(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = $this->makeMockResponse([
            'render' => 'foo<strong>bar</strong> baz <strong>foo</strong>',
        ]);

        $response->assertSeeTextInOrder(['foobar', 'qux', 'baz']);
    }

    public function testAssertDontSee(): void
    {
        $response = $this->makeMockResponse([
            'render' => '<ul><li>foo</li><li>bar</li><li>baz</li><li>foo</li></ul>',
        ]);

        $response->assertDontSee('laravel');
        $response->assertDontSee(['php', 'friends']);
    }

    public function testAssertDontSeeCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = $this->makeMockResponse([
            'render' => '<ul><li>foo</li><li>bar</li><li>baz</li><li>foo</li></ul>',
        ]);

        $response->assertDontSee('foo');
        $response->assertDontSee(['baz', 'bar']);
    }

    public function testAssertDontSeeEscaped(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'laravel &amp; php &amp; friends',
        ]);

        $response->assertDontSee('foo & bar');
        $response->assertDontSee(['bar & baz', 'foo & bar']);
    }

    public function testAssertDontSeeEscapedCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = $this->makeMockResponse([
            'render' => 'laravel &amp; php &amp; friends',
        ]);

        $response->assertDontSee('laravel & php');
        $response->assertDontSee(['php & friends', 'laravel & php']);
    }

    public function testAssertDontSeeHtml(): void
    {
        $response = $this->makeMockResponse([
            'render' => '<ul><li>foo</li><li>bar</li><li>baz</li><li>foo</li></ul>',
        ]);

        $response->assertDontSeeHtml('<li>laravel</li>');
        $response->assertDontSeeHtml(['<li>php</li>', '<li>friends</li>']);
    }

    public function testAssertDontSeeHtmlCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = $this->makeMockResponse([
            'render' => '<ul><li>foo</li><li>bar</li><li>baz</li><li>foo</li></ul>',
        ]);

        $response->assertDontSeeHtml('<li>foo</li>');
        $response->assertDontSeeHtml(['<li>baz</li>', '<li>bar</li>']);
    }

    public function testAssertDontSeeText(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'foo<strong>bar</strong>baz<strong>qux</strong>',
        ]);

        $response->assertDontSeeText('laravelphp');
        $response->assertDontSeeText(['phpfriends', 'laravelphp']);
    }

    public function testAssertDontSeeTextCanFail(): void
    {
        $this->expectExceptionObject(new AssertionFailedError('Failed asserting that \'foo<strong>bar</strong>baz<strong>qux</strong>\' does not contain "foobar".'));

        $response = $this->makeMockResponse([
            'render' => 'foo<strong>bar</strong>baz<strong>qux</strong>',
        ]);

        $response->assertDontSeeText('foobar');
        $response->assertDontSeeText(['bazqux', 'foobar']);
    }

    public function testAssertDontSeeTextEscaped(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'laravel &amp; php &amp; friends',
        ]);

        $response->assertDontSeeText('foo & bar');
        $response->assertDontSeeText(['bar & baz', 'foo & bar']);
    }

    public function testAssertDontSeeTextEscapedCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = $this->makeMockResponse([
            'render' => 'laravel &amp; php &amp; friends',
        ]);

        $response->assertDontSeeText('laravel & php');
        $response->assertDontSeeText(['php & friends', 'laravel & php']);
    }

    public function testAssertOk(): void
    {
        $statusCode = 500;

        $this->expectExceptionObject(new AssertionFailedError('Expected response status code'));

        $baseResponse = tap(new Response, function ($response) use ($statusCode) {
            $response->setStatusCode($statusCode);
        });

        $response = TestResponse::fromBaseResponse($baseResponse);
        $response->assertOk();
    }

    public function testAssertCreated(): void
    {
        $statusCode = 500;

        $this->expectExceptionObject(new AssertionFailedError('Expected response status code'));

        $baseResponse = tap(new Response, function ($response) use ($statusCode) {
            $response->setStatusCode($statusCode);
        });

        $response = TestResponse::fromBaseResponse($baseResponse);
        $response->assertCreated();
    }

    public function testAssertNotFound(): void
    {
        $statusCode = 500;

        $this->expectExceptionObject(new AssertionFailedError('Expected response status code'));

        $baseResponse = tap(new Response, function ($response) use ($statusCode) {
            $response->setStatusCode($statusCode);
        });

        $response = TestResponse::fromBaseResponse($baseResponse);
        $response->assertNotFound();
    }

    public function testAssertMethodNotAllowed(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_METHOD_NOT_ALLOWED)
        );

        $response->assertMethodNotAllowed();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [405] but received 200.\nFailed asserting that 200 is identical to 405."));

        $response->assertMethodNotAllowed();
    }

    public function testAssertNotAcceptable(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_NOT_ACCEPTABLE)
        );

        $response->assertNotAcceptable();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [406] but received 200.\nFailed asserting that 200 is identical to 406."));

        $response->assertNotAcceptable();
        $this->fail();
    }

    public function testAssertForbidden(): void
    {
        $statusCode = 500;

        $this->expectExceptionObject(new AssertionFailedError('Expected response status code'));

        $baseResponse = tap(new Response, function ($response) use ($statusCode) {
            $response->setStatusCode($statusCode);
        });

        $response = TestResponse::fromBaseResponse($baseResponse);
        $response->assertForbidden();
    }

    public function testAssertUnauthorized(): void
    {
        $statusCode = 500;

        $this->expectExceptionObject(new AssertionFailedError('Expected response status code'));

        $baseResponse = tap(new Response, function ($response) use ($statusCode) {
            $response->setStatusCode($statusCode);
        });

        $response = TestResponse::fromBaseResponse($baseResponse);
        $response->assertUnauthorized();
    }

    public function testAssertBadRequest(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_BAD_REQUEST)
        );

        $response->assertBadRequest();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [400] but received 200.\nFailed asserting that 200 is identical to 400."));

        $response->assertBadRequest();
        $this->fail();
    }

    public function testAssertRequestTimeout(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_REQUEST_TIMEOUT)
        );

        $response->assertRequestTimeout();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [408] but received 200.\nFailed asserting that 200 is identical to 408."));

        $response->assertRequestTimeout();
        $this->fail();
    }

    public function testAssertPaymentRequired(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_PAYMENT_REQUIRED)
        );

        $response->assertPaymentRequired();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [402] but received 200.\nFailed asserting that 200 is identical to 402."));

        $response->assertPaymentRequired();
        $this->fail();
    }

    public function testAssertMovedPermanently(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_MOVED_PERMANENTLY)
        );

        $response->assertMovedPermanently();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [301] but received 200.\nFailed asserting that 200 is identical to 301."));

        $response->assertMovedPermanently();
        $this->fail();
    }

    public function testAssertFound(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_FOUND)
        );

        $response->assertFound();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [302] but received 200.\nFailed asserting that 200 is identical to 302."));

        $response->assertFound();
        $this->fail();
    }

    public function testAssertNotModified(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_NOT_MODIFIED)
        );

        $response->assertNotModified();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [304] but received 200.\nFailed asserting that 200 is identical to 304."));

        $response->assertNotModified();
        $this->fail();
    }

    public function testAssertTemporaryRedirect(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_TEMPORARY_REDIRECT)
        );

        $response->assertTemporaryRedirect();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [307] but received 200.\nFailed asserting that 200 is identical to 307."));

        $response->assertTemporaryRedirect();
        $this->fail();
    }

    public function testAssertPermanentRedirect(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_PERMANENTLY_REDIRECT)
        );

        $response->assertPermanentRedirect();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [308] but received 200.\nFailed asserting that 200 is identical to 308."));

        $response->assertPermanentRedirect();
        $this->fail();
    }

    public function testAssertConflict(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_CONFLICT)
        );

        $response->assertConflict();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [409] but received 200.\nFailed asserting that 200 is identical to 409."));

        $response->assertConflict();
        $this->fail();
    }

    public function testAssertGone(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_GONE)
        );

        $response->assertGone();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [410] but received 200.\nFailed asserting that 200 is identical to 410."));

        $response->assertGone();
    }

    public function testAssertTooManyRequests(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_TOO_MANY_REQUESTS)
        );

        $response->assertTooManyRequests();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [429] but received 200.\nFailed asserting that 200 is identical to 429."));

        $response->assertTooManyRequests();
        $this->fail();
    }

    public function testAssertAccepted(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_ACCEPTED)
        );

        $response->assertAccepted();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [202] but received 200.\nFailed asserting that 200 is identical to 202."));

        $response->assertAccepted();
        $this->fail();
    }

    public function testAssertUnprocessable(): void
    {
        $statusCode = 500;

        $this->expectExceptionObject(new AssertionFailedError('Expected response status code'));

        $baseResponse = tap(new Response, function ($response) use ($statusCode) {
            $response->setStatusCode($statusCode);
        });

        $response = TestResponse::fromBaseResponse($baseResponse);
        $response->assertUnprocessable();
    }

    public function testAssertFailedDependency(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_FAILED_DEPENDENCY)
        );

        $response->assertFailedDependency();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [424] but received 200.\nFailed asserting that 200 is identical to 424."));

        $response->assertFailedDependency();
        $this->fail();
    }

    public function testAssertClientError(): void
    {
        $statusCode = 400;

        $baseResponse = tap(new Response, function ($response) use ($statusCode) {
            $response->setStatusCode($statusCode);
        });

        $response = TestResponse::fromBaseResponse($baseResponse);
        $response->assertClientError();
    }

    public function testAssertServerError(): void
    {
        $statusCode = 500;

        $baseResponse = tap(new Response, function ($response) use ($statusCode) {
            $response->setStatusCode($statusCode);
        });

        $response = TestResponse::fromBaseResponse($baseResponse);
        $response->assertServerError();
    }

    public function testAssertInternalServerError(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_INTERNAL_SERVER_ERROR)
        );

        $response->assertInternalServerError();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [500] but received 200.\nFailed asserting that 200 is identical to 500."));

        $response->assertInternalServerError();
    }

    public function testAssertServiceUnavailable(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_SERVICE_UNAVAILABLE)
        );

        $response->assertServiceUnavailable();

        $response = TestResponse::fromBaseResponse(
            (new Response)->setStatusCode(Response::HTTP_OK)
        );

        $this->expectExceptionObject(new AssertionFailedError("Expected response status code [503] but received 200.\nFailed asserting that 200 is identical to 503."));

        $response->assertServiceUnavailable();
    }

    public function testAssertNoContentAsserts204StatusCodeByDefault(): void
    {
        $statusCode = 500;

        $this->expectExceptionObject(new AssertionFailedError('Expected response status code'));

        $baseResponse = tap(new Response, function ($response) use ($statusCode) {
            $response->setStatusCode($statusCode);
        });

        $response = TestResponse::fromBaseResponse($baseResponse);
        $response->assertNoContent();
    }

    public function testAssertNoContentAssertsExpectedStatusCode(): void
    {
        $statusCode = 500;
        $expectedStatusCode = 418;

        $this->expectExceptionObject(new AssertionFailedError('Expected response status code'));

        $baseResponse = tap(new Response, function ($response) use ($statusCode) {
            $response->setStatusCode($statusCode);
        });

        $response = TestResponse::fromBaseResponse($baseResponse);
        $response->assertNoContent($expectedStatusCode);
    }

    public function testAssertNoContentAssertsEmptyContent(): void
    {
        $this->expectExceptionObject(new AssertionFailedError('Response content is not empty'));

        $baseResponse = tap(new Response, function ($response) {
            $response->setStatusCode(204);
            $response->setContent('non-empty-response-content');
        });

        $response = TestResponse::fromBaseResponse($baseResponse);
        $response->assertNoContent();
    }

    public function testAssertNoContentEvaluatesStreamedContent(): void
    {
        TestResponse::fromBaseResponse(
            new StreamedResponse(static function (): void {
            }, 204)
        )->assertNoContent();

        $this->expectExceptionObject(new AssertionFailedError('Response content is not empty'));

        TestResponse::fromBaseResponse(
            new StreamedResponse(static function (): void {
                echo 'non-empty-response-content';
            }, 204)
        )->assertNoContent();
    }

    public function testAssertStatus(): void
    {
        $statusCode = 500;
        $expectedStatusCode = 401;

        $this->expectExceptionObject(new AssertionFailedError('Expected response status code'));

        $baseResponse = tap(new Response, function ($response) use ($statusCode) {
            $response->setStatusCode($statusCode);
        });

        $response = TestResponse::fromBaseResponse($baseResponse);
        $response->assertStatus($expectedStatusCode);
    }

    public function testAssertHeader(): void
    {
        $this->expectException(AssertionFailedError::class);

        $baseResponse = tap(new Response, function ($response) {
            $response->header('Location', '/foo');
        });

        $response = TestResponse::fromBaseResponse($baseResponse);

        $response->assertHeader('Location', '/Foo');
    }

    public function testHeaderAssertionsCheckEveryLine(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('', 200, ['Vary' => ['Origin', 'Accept-Language']]));
        $response->assertHeader('vary')->assertHeaderContains('VARY', 'Language');

        $this->expectException(AssertionFailedError::class);
        $response->assertHeader('Vary', 'Origin');
    }

    public function testHeaderAssertionsOnlyConsiderEmittedLines(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('', 200, [
            'X-Null' => null,
            'X-None' => [],
            'X-Empty' => '',
            'X-Mixed' => [null, 'yes'],
        ]));

        $response->assertHeaderMissing('x-null')
            ->assertHeaderMissing('X-None')
            ->assertHeader('X-Empty', '')
            ->assertHeader('X-Mixed', 'yes')
            ->assertHeaderContains('X-Mixed', 'es');

        $this->expectExceptionObject(new AssertionFailedError('assertHeaderMissing()'));
        $response->assertHeader('X-Null', null);
    }

    #[TestWith(['assertHeaderMissing'])]
    #[TestWith(['assertCookieMissing'])]
    public function testMissingChecksRejectBlankNames(string $method): void
    {
        $response = TestResponse::fromBaseResponse(new Response);

        $this->expectException(AssertionFailedError::class);
        $response->{$method}(" \t");
    }

    public function testAssertHeaderMissing(): void
    {
        $this->expectExceptionObject(new ExpectationFailedException('Unexpected header [Location] is present on response.'));

        $baseResponse = tap(new Response, function ($response) {
            $response->header('Location', '/foo');
        });

        $response = TestResponse::fromBaseResponse($baseResponse);

        $response->assertHeaderMissing('Location');
    }

    public function testAssertPrecognitionSuccessfulWithMissingHeader(): void
    {
        $this->expectExceptionObject(new AssertionFailedError('Header [Precognition-Success] not present on response.'));

        $baseResponse = new Response('', 204);

        $response = TestResponse::fromBaseResponse($baseResponse);

        $response->assertSuccessfulPrecognition();
    }

    public function testAssertPrecognitionSuccessfulWithIncorrectValue(): void
    {
        $this->expectExceptionObject(new AssertionFailedError('Expected one matching [Precognition-Success] header.'));

        $baseResponse = tap(new Response('', 204), function ($response) {
            $response->header('Precognition-Success', '');
        });

        $response = TestResponse::fromBaseResponse($baseResponse);

        $response->assertSuccessfulPrecognition();
    }

    public function testAssertJsonWithArray(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceStub));

        $resource = new JsonSerializableSingleResourceStub;

        $response->assertJson($resource->jsonSerialize());
    }

    #[TestWith([['id' => '1']])]
    #[TestWith([['items' => []]])]
    #[TestWith([['items' => [2, 1]]])]
    #[TestWith([['item.id' => 1]])]
    public function testJsonSubsetsRequireTypesLiteralKeysAndListPositions(array $expected): void
    {
        $response = TestResponse::fromBaseResponse(new JsonResponse(['id' => 1, 'items' => [1, 2], 'item' => ['id' => 1]]));

        $this->expectException(AssertionFailedError::class);
        $response->assertJson($expected);
    }

    #[TestWith(['assertJson', true])]
    #[TestWith(['assertJsonMissing', true])]
    #[TestWith(['assertJsonStructure', ['id' => 1]])]
    #[TestWith(['assertExactJsonStructure', ['id' => 1]])]
    public function testJsonAssertionsRejectRemovedArguments(string $method, bool|array $argument): void
    {
        $response = TestResponse::fromBaseResponse(new JsonResponse(['id' => 1]));

        $this->expectException(ArgumentCountError::class);
        $response->{$method}(['id'], $argument);
    }

    public function testAssertJsonWithNull(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(null));

        $this->expectExceptionObject(new AssertionFailedError('Invalid JSON was returned from the route.'));

        $resource = new JsonSerializableSingleResourceStub;

        $response->assertJson($resource->jsonSerialize());
    }

    public function testAssertJsonWithFluent(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceStub));

        $response->assertJson(function (AssertableJson $json) {
            $json->where('0.foo', 'foo 0');
            $json->where('0.meta', []);
        });
    }

    public function testFluentJsonRequiresAnObjectOrList(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('true'));

        $this->expectException(AssertionFailedError::class);

        $response->assertJson(fn (AssertableJson $json) => $json->etc());
    }

    public function testAssertJsonWithFluentFailsWhenNotInteractingWithAllProps(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $this->expectExceptionObject(new AssertionFailedError('Unexpected properties were found on the root level.'));

        $response->assertJson(function (AssertableJson $json) {
            $json->where('foo', 'bar');
        });
    }

    public function testAssertJsonWithFluentSkipsInteractionWhenTopLevelKeysNonAssociative(): void
    {
        $response = TestResponse::fromBaseResponse(new Response([
            ['foo' => 'bar'],
            ['foo' => 'baz'],
        ]));

        $this->assertSame($response, $response->assertJson(function (AssertableJson $json) {
        }));
    }

    public function testAssertJsonWithFluentHasAnyThrows(): void
    {
        $response = TestResponse::fromBaseResponse(new Response([]));

        $this->expectExceptionObject(new AssertionFailedError('None of properties [data, errors, meta] exist.'));

        $response->assertJson(function (AssertableJson $json) {
            $json->hasAny(['data', 'errors', 'meta']);
        });
    }

    public function testAssertJsonWithFluentHasAnyPasses(): void
    {
        $response = TestResponse::fromBaseResponse(new Response([
            'data' => [],
        ]));

        $response->assertJson(function (AssertableJson $json) {
            $json->hasAny(['data', 'errors', 'meta']);
        });
    }

    public function testAssertSimilarJsonWithMixed(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $resource = new JsonSerializableMixedResourcesStub;

        $expected = $resource->jsonSerialize();

        $response->assertSimilarJson($expected);

        $expected['bars'][0] = ['bar' => 'foo 2', 'foo' => 'bar 2'];
        $expected['bars'][2] = ['bar' => 'foo 0', 'foo' => 'bar 0'];

        $response->assertSimilarJson($expected);
    }

    public function testSimilarJsonIgnoresListOrderAtEveryDepthAndPreservesObjectKeys(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('{"a.b":[[],{"ids":[2,"2",2]}],"a":{"b":0}}'));
        $response->assertExactJson(['a' => ['b' => 0], 'a.b' => [[], ['ids' => [2, '2', 2]]]])
            ->assertSimilarJson(['a.b' => [['ids' => ['2', 2, 2]], []], 'a' => ['b' => 0]]);

        $this->expectException(AssertionFailedError::class);
        $response->assertSimilarJson(['a.b' => [['ids' => ['2', '2', 2]], []], 'a' => ['b' => 0]]);
    }

    public function testExactJsonPreservesNumericObjectKeysWhenSorting(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('{"0":"a","1":"b"}'));
        $response->assertExactJson([1 => 'b', 0 => 'a']);

        $this->expectException(AssertionFailedError::class);
        $response->assertExactJson(['a', 'b']);
    }

    public function testAssertExactJsonWithMixedWhenDataIsExactlySame(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $resource = new JsonSerializableMixedResourcesStub;

        $expected = $resource->jsonSerialize();

        $response->assertExactJson($expected);
    }

    public function testAssertExactJsonWithMixedWhenDataIsSimilar(): void
    {
        $this->expectExceptionObject(new AssertionFailedError('Failed asserting that two strings are identical.'));

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $resource = new JsonSerializableMixedResourcesStub;

        $expected = $resource->jsonSerialize();
        $expected['bars'][0] = ['bar' => 'foo 2', 'foo' => 'bar 2'];
        $expected['bars'][2] = ['bar' => 'foo 0', 'foo' => 'bar 0'];

        $response->assertExactJson($expected);
    }

    public function testAssertJsonPath(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceStub));

        $response->assertJsonPath('0.foo', 'foo 0');
        $response->assertJsonPath('0.bar', 'bar 0');
        $response->assertJsonPath('0.foobar', 'foobar 0');

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $response->assertJsonPath('foo', 'bar');

        $response->assertJsonPath('foobar.foobar_foo', 'foo');
        $response->assertJsonPath('foobar.foobar_bar', 'bar');

        $response->assertJsonPath('foobar.foobar_foo', 'foo')->assertJsonPath('foobar.foobar_bar', 'bar');

        $response->assertJsonPath('bars', [
            ['bar' => 'foo 0', 'foo' => 'bar 0'],
            ['bar' => 'foo 1', 'foo' => 'bar 1'],
            ['bar' => 'foo 2', 'foo' => 'bar 2'],
        ]);
        $response->assertJsonPath('bars.0', ['bar' => 'foo 0', 'foo' => 'bar 0']);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceWithIntegersStub));

        $response->assertJsonPath('0.id', 10);
        $response->assertJsonPath('1.id', 20);
        $response->assertJsonPath('2.id', 30);
    }

    public function testJsonPathsPreferLiteralKeysAndKeepNumericLookingObjectKeysDistinct(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('{"a.b":{"1":null,"01":2},"a":{"b":[]},"*":1,"\\\*":2}'));
        $response->assertJsonPath('*', 1)->assertJsonPath('\*', 2);
        $response->assertJsonPath('a.b', ['01' => 2, 1 => null])->assertJsonIsObject('a.b')->assertJsonCount(2, 'a.b');

        $this->expectException(AssertionFailedError::class);
        $response->assertJsonPath('a.b', [1 => 2, '01' => null]);
    }

    #[TestWith(['assertJsonPaths'])]
    #[TestWith(['assertJsonPathsCanonicalizing'])]
    #[TestWith(['assertJsonMissingPaths'])]
    #[TestWith(['assertJsonFragments'])]
    #[TestWith(['assertJsonFragment'])]
    #[TestWith(['assertJsonMissing'])]
    #[TestWith(['assertJsonMissingExact'])]
    public function testJsonAssertionsRequireExpectations(string $method): void
    {
        $response = TestResponse::fromBaseResponse(new JsonResponse(['id' => 1]));

        $this->expectException(AssertionFailedError::class);
        $response->{$method}([]);
    }

    public function testMissingJsonPathNeverReachesThePredicate(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('{"items":[{"id":null},{}]}'));
        $response->assertJsonPath('items.0.id', null);

        $this->expectException(AssertionFailedError::class);
        $response->assertJsonPath('items.*.id', static fn () => throw new Exception('Predicate ran'));
    }

    public function testAssertJsonPathCanFail(): void
    {
        $this->expectExceptionObject(new AssertionFailedError('Failed asserting that 10 is identical to \'10\'.'));

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceWithIntegersStub));

        $response->assertJsonPath('0.id', '10');
    }

    public function testAssertJsonPathWithClosure(): void
    {
        $response = TestResponse::fromBaseResponse(new Response([
            'data' => ['foo' => 'bar'],
        ]));

        $response->assertJsonPath('data.foo', fn ($value) => $value === 'bar');
    }

    public function testAssertJsonPathWithClosureCanFail(): void
    {
        $response = TestResponse::fromBaseResponse(new Response([
            'data' => ['foo' => 'bar'],
        ]));

        $this->expectExceptionObject(new AssertionFailedError('Failed asserting that false is true.'));

        $response->assertJsonPath('data.foo', fn ($value) => $value === null);
    }

    public function testAssertJsonPathWithEnum(): void
    {
        $response = TestResponse::fromBaseResponse(new Response([
            'data' => ['status' => 'booked'],
        ]));

        $response->assertJsonPath('data.status', TestStatus::Booked);
    }

    public function testAssertJsonPathWithEnumCanFail(): void
    {
        $response = TestResponse::fromBaseResponse(new Response([
            'data' => ['status' => 'failed'],
        ]));

        $this->expectExceptionObject(new AssertionFailedError('Failed asserting that two strings are identical.'));

        $response->assertJsonPath('data.status', TestStatus::Booked);
    }

    public function testAssertJsonPathCanonicalizing(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceStub));

        $response->assertJsonPathCanonicalizing('*.foo', ['foo 0', 'foo 1', 'foo 2', 'foo 3']);
        $response->assertJsonPathCanonicalizing('*.foo', ['foo 1', 'foo 0', 'foo 3', 'foo 2']);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceWithIntegersStub));

        $response->assertJsonPathCanonicalizing('*.id', [10, 20, 30]);
        $response->assertJsonPathCanonicalizing('*.id', [30, 10, 20]);
    }

    public function testCanonicalizingPreservesNestedListOrder(): void
    {
        $response = TestResponse::fromBaseResponse(new JsonResponse(['items' => [[1, 2], [3]]]));
        $response->assertJsonPathCanonicalizing('items', [[3], [1, 2]]);

        $this->expectException(AssertionFailedError::class);
        $response->assertJsonPathCanonicalizing('items', [[3], [2, 1]]);
    }

    public function testAssertJsonPathCanonicalizingCanFail(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceStub));

        $this->expectExceptionObject(new AssertionFailedError('Failed asserting that two arrays are identical.'));

        $response->assertJsonPathCanonicalizing('*.foo', ['foo 0', 'foo 2', 'foo 3']);
    }

    public function testAssertJsonPathsCanonicalizing(): void
    {
        $response = TestResponse::fromBaseResponse(new Response([
            'data' => [
                ['id' => 10, 'name' => 'Taylor'],
                ['id' => 20, 'name' => 'Mohamed'],
                ['id' => 30, 'name' => 'Nuno'],
            ],
        ]));

        $response->assertJsonPathsCanonicalizing([
            'data.*.id' => [30, 10, 20],
            'data.*.name' => ['Nuno', 'Taylor', 'Mohamed'],
        ]);
    }

    public function testAssertJsonPathsCanonicalizingCanFail(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceStub));

        $this->expectExceptionObject(new AssertionFailedError('Failed asserting that two arrays are identical.'));

        $response->assertJsonPathsCanonicalizing([
            '*.foo' => ['foo 0', 'foo 2', 'foo 3'],
        ]);
    }

    public function testAssertJsonPaths(): void
    {
        $response = TestResponse::fromBaseResponse(new Response([
            'data' => [
                'id' => 1,
                'name' => 'Taylor',
            ],
            'meta' => [
                'count' => 3,
            ],
        ]));

        $response->assertJsonPaths([
            'data.id' => 1,
            'data.name' => fn ($value) => $value === 'Taylor',
            'meta.count' => 3,
        ]);
    }

    public function testAssertJsonPathsCanFail(): void
    {
        $this->expectExceptionObject(new AssertionFailedError('Failed asserting that 10 is identical to 11.'));

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceWithIntegersStub));

        $response->assertJsonPaths([
            '0.id' => 11,
            '1.id' => 20,
        ]);
    }

    public function testAssertJsonFragment(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceStub));

        $response->assertJsonFragment(['foo' => 'foo 0']);

        $response->assertJsonFragment(['foo' => 'foo 0', 'bar' => 'bar 0', 'foobar' => 'foobar 0']);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $response->assertJsonFragment(['foo' => 'bar']);

        $response->assertJsonFragment(['foobar_foo' => 'foo']);

        $response->assertJsonFragment(['foobar' => ['foobar_foo' => 'foo', 'foobar_bar' => 'bar']]);

        $response->assertJsonFragment(['foo' => 'bar 0', 'bar' => ['foo' => 'bar 0', 'bar' => 'foo 0']]);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceWithIntegersStub));

        $response->assertJsonFragment(['id' => 10]);
    }

    public function testJsonAssertionsCompareTheEncodedValueOfSerializableFields(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('{"roles":["editor"]}'));
        $fields = ['roles' => new Collection(['editor'])];

        $response->assertJson($fields)->assertJsonFragment($fields);

        $this->expectException(AssertionFailedError::class);
        $response->assertJsonMissing($fields);
    }

    public function testJsonFragmentFieldsMustMatchOneRecord(): void
    {
        $response = TestResponse::fromBaseResponse(new JsonResponse([['id' => 1], ['name' => 'A']]));
        $fragment = ['id' => 1, 'name' => 'A'];
        $response->assertJsonMissingExact($fragment);

        $this->expectException(AssertionFailedError::class);
        $response->assertJsonFragment($fragment);
    }

    public function testJsonMissingRejectsAnyMatchingPairAndPreservesNestedListOrder(): void
    {
        $response = TestResponse::fromBaseResponse(new JsonResponse(['ids' => [1, 2]]));
        $response->assertJsonMissing(['ids' => [2, 1]])->assertJsonMissingExact(['ids' => [1]]);

        $this->expectException(AssertionFailedError::class);
        $response->assertJsonMissing(['id' => 1, 'ids' => [1, 2]]);
    }

    public function testAssertJsonFragments(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceStub));

        $response->assertJsonFragments([
            ['foo' => 'foo 0'],
        ]);

        $response->assertJsonFragments([
            ['foo' => 'foo 0'],
            ['foo' => 'foo 1'],
        ]);
    }

    public function testAssertJsonFragmentCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceWithIntegersStub));

        $response->assertJsonFragment(['id' => 1]);
    }

    public function testAssertJsonFragmentUnicodeCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageMatches('/Привет|Мир/');

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceWithUnicodeStub));

        $response->assertJsonFragment(['id' => 1]);
    }

    public function testAssertJsonStructure(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $response->assertJsonIsObject();

        // At root
        $response->assertJsonStructure(['foo']);

        // Nested
        $response->assertJsonStructure(['foobar' => ['foobar_foo', 'foobar_bar']]);

        // Wildcard (repeating structure)
        $response->assertJsonStructure(['bars' => ['*' => ['bar', 'foo']]]);

        // Wildcard (numeric keys)
        $response->assertJsonStructure(['numeric_keys' => ['*' => ['bar', 'foo']]]);

        // Nested after wildcard
        $response->assertJsonStructure(['baz' => ['*' => ['foo', 'bar' => ['foo', 'bar']]]]);

        // Wildcard (repeating structure) at root
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceStub));

        $response->assertJsonStructure(['*' => ['foo', 'bar', 'foobar']]);
    }

    #[TestWith([['child' => null], ['child' => ['child']]])]
    #[TestWith([['child' => 0], ['child' => []]])]
    #[TestWith([['children' => []], ['children' => ['*' => ['id']]]])]
    #[TestWith([['children' => [null]], ['children' => ['*' => ['children']]]])]
    public function testJsonStructureRequiresAnActualContainerAtEveryLevel(array $body, array $structure): void
    {
        $this->expectException(AssertionFailedError::class);
        TestResponse::fromBaseResponse(new JsonResponse($body))->assertJsonStructure($structure);
    }

    public function testAssertExactJsonStructure(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $response->assertJsonIsObject();

        // At root
        try {
            $response->assertExactJsonStructure(['foo']);
            $failed = false;
        } catch (AssertionFailedError) {
            $failed = true;
        }

        $this->assertTrue($failed);

        $response->assertExactJsonStructure(['foo', 'foobar', '0', 'bars', 'baz', 'barfoo', 'numeric_keys']);

        // Nested
        try {
            $response->assertExactJsonStructure(['foobar' => ['foobar_foo'], 'foo', 0, 'bars', 'baz', 'barfoo', 'numeric_keys']);
            $failed = false;
        } catch (AssertionFailedError) {
            $failed = true;
        }

        $this->assertTrue($failed);

        $response->assertExactJsonStructure(['foobar' => ['foobar_foo', 'foobar_bar'], 'foo', 0, 'bars', 'baz', 'barfoo', 'numeric_keys']);

        // Wildcard (repeating structure)
        try {
            $response->assertExactJsonStructure(['bars' => ['*' => ['bar']], 'foo', 'foobar', 0, 'baz', 'barfoo', 'numeric_keys']);
            $failed = false;
        } catch (AssertionFailedError) {
            $failed = true;
        }

        $this->assertTrue($failed);

        $response->assertExactJsonStructure(['bars' => ['*' => ['bar', 'foo']], 'foo', 'foobar', 0, 'baz', 'barfoo', 'numeric_keys']);

        // Wildcard (numeric keys)
        try {
            $response->assertExactJsonStructure(['numeric_keys' => ['*' => ['bar']], 'foo', 'foobar', 0, 'bars', 'baz', 'barfoo']);
            $failed = false;
        } catch (AssertionFailedError) {
            $failed = true;
        }

        $this->assertTrue($failed);

        $response->assertExactJsonStructure(['numeric_keys' => ['*' => ['bar', 'foo']], 'foo', 'foobar', 0, 'bars', 'baz', 'barfoo']);

        // Nested after wildcard
        try {
            $response->assertExactJsonStructure(['baz' => ['*' => ['foo', 'bar' => ['foo']]], 'foo', 'foobar', 0, 'bars', 'barfoo', 'numeric_keys']);
            $failed = false;
        } catch (AssertionFailedError) {
            $failed = true;
        }

        $this->assertTrue($failed);

        $response->assertExactJsonStructure(['baz' => ['*' => ['foo', 'bar' => ['foo', 'bar']]], 'foo', 'foobar', 0, 'bars', 'barfoo', 'numeric_keys']);

        // Wildcard (repeating structure) at root
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceStub));

        try {
            $response->assertExactJsonStructure(['*' => ['foo', 'bar']]);
            $failed = false;
        } catch (AssertionFailedError) {
            $failed = true;
        }

        $this->assertTrue($failed);

        $response->assertExactJsonStructure(['*' => ['foo', 'bar', 'foobar', 'meta']]);
    }

    public function testAssertJsonCount(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        // With falsey key
        $response->assertJsonCount(1, '0');

        // With simple key
        $response->assertJsonCount(3, 'bars');

        // With nested key
        $response->assertJsonCount(1, 'barfoo.0.bar');
        $response->assertJsonCount(3, 'barfoo.2.bar');

        // Without structure
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceStub));
        $response->assertJsonCount(4);
    }

    public function testAssertJsonMissing(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceWithIntegersStub));

        $response->assertJsonMissing(['id' => 20]);
    }

    public function testAssertJsonMissingExact(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceWithIntegersStub));

        $this->assertSame($response, $response->assertJsonMissingExact(['id' => 2]));

        // This is missing because bar has changed to baz
        $this->assertSame($response, $response->assertJsonMissingExact(['id' => 20, 'foo' => 'baz']));
    }

    public function testAssertJsonMissingExactCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceWithIntegersStub));

        $response->assertJsonMissingExact(['id' => 20]);
    }

    public function testAssertJsonMissingExactCanFail2(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceWithIntegersStub));

        $response->assertJsonMissingExact(['id' => 20, 'foo' => 'bar']);
    }

    public function testAssertJsonMissingPath(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        // With simple key
        $response->assertJsonMissingPath('missing');

        // With nested key
        $response->assertJsonMissingPath('foobar.missing');
        $response->assertJsonMissingPath('numeric_keys.0');
    }

    public function testAssertJsonMissingPathCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $response->assertJsonMissingPath('foo');
    }

    public function testAssertJsonMissingPathCanFail2(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $response->assertJsonMissingPath('foobar.foobar_foo');
    }

    public function testAssertJsonMissingPathCanFail3(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $response->assertJsonMissingPath('numeric_keys.3');
    }

    public function testAssertJsonMissingPathWithWildcard(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $response->assertJsonMissingPath('bars.*.missing');
        $response->assertJsonMissingPath('missing.*.bar');

        // A wildcard matches a single segment, so this must not match "barfoo.*.bar.foo"...
        $response->assertJsonMissingPath('barfoo.*.foo');

        $literalKeys = TestResponse::fromBaseResponse(new JsonResponse(['users' => [['password.hash' => 'value']]]));
        $literalKeys->assertJsonMissingPath('users.*.password');
        $literalKeys->assertJsonPath('users.*.password.hash', ['value']);
        $this->assertSame(['value'], $literalKeys->json('users.*.password.hash'));
        $literalKeys->assertJsonPath('users.0.password.hash', 'value');

        TestResponse::fromBaseResponse(new JsonResponse(42))->assertJsonMissingPath('*');
        TestResponse::fromBaseResponse(new JsonResponse([]))->assertJsonMissingPath('*');
    }

    public function testAssertJsonMissingPathWithTrailingWildcardCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $response->assertJsonMissingPath('bars.*');
    }

    public function testAssertJsonMissingPathWithWildcardCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $response->assertJsonMissingPath('bars.*.bar');
    }

    public function testAssertJsonMissingPathWithWildcardCanFailWhenPresentOnSomeItems(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $response->assertJsonMissingPath('barfoo.*.bar.foo');
    }

    #[TestWith([['errors' => ['users.0.email' => ['Required.']]], 'errors.users.0.email'])]
    #[TestWith([['present'], '*'])]
    #[TestWith([['' => ['value' => null]], '*.value'])]
    #[TestWith([['child' => []], '*'])]
    public function testAssertJsonMissingPathWithWildcardCanFailForMatchingNodes(array $data, string $path): void
    {
        $this->expectException(AssertionFailedError::class);

        TestResponse::fromBaseResponse(new JsonResponse($data))->assertJsonMissingPath($path);
    }

    public function testAssertJsonMissingPaths(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $response->assertJsonMissingPaths([
            'foobar.missing',
            'numeric_keys.0',
        ]);
    }

    public function testAssertJsonMissingPathsCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $response->assertJsonMissingPaths([
            'foo',
            'foobar.missing',
        ]);
    }

    public function testAssertJsonValidationErrors(): void
    {
        $data = [
            'status' => 'ok',
            'errors' => ['foo' => 'oops'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors('foo');
    }

    public function testAssertOnlyJsonValidationErrors(): void
    {
        $data = [
            'status' => 'ok',
            'errors' => ['foo' => 'oops', 'bar' => 'another oops'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        try {
            $testResponse->assertOnlyJsonValidationErrors('foo');
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertStringStartsWith('Response has unexpected validation errors: \'bar\'', $e->getMessage());
        }

        $testResponse->assertOnlyJsonValidationErrors(['foo', 'bar']);

        try {
            $testResponse->assertOnlyJsonValidationErrors(['foo' => 'oops']);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertStringStartsWith('Response has unexpected validation errors: \'bar\'', $e->getMessage());
        }

        $testResponse->assertOnlyJsonValidationErrors(['foo' => 'oops', 'bar' => 'another oops']);
    }

    public function testAssertJsonValidationErrorsUsingAssertOnlyInvalid(): void
    {
        $data = [
            'status' => 'ok',
            'errors' => ['foo' => 'oops', 'bar' => 'another oops'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response('', 200, ['Content-Type' => 'application/json']))->setContent(json_encode($data))
        );

        try {
            $testResponse->assertOnlyInvalid('foo');
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertStringStartsWith('Response has unexpected validation errors: \'bar\'', $e->getMessage());
        }

        $testResponse->assertOnlyInvalid(['foo', 'bar']);

        try {
            $testResponse->assertOnlyInvalid(['foo' => 'oops']);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertStringStartsWith('Response has unexpected validation errors: \'bar\'', $e->getMessage());
        }

        $testResponse->assertOnlyInvalid(['foo' => 'oops', 'bar' => 'another oops']);
    }

    public function testAssertSessionOnlyValidationErrorsUsingAssertOnlyInvalid(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('errors', $errorBag = new ViewErrorBag);

        $errorBag->put('default', new MessageBag([
            'first_name' => [
                'Your first name is required',
                'Your first name must be at least 1 character',
            ],
            'last_name' => [
                'Your last name is required',
            ],
        ]));

        $testResponse = TestResponse::fromBaseResponse(new Response);

        try {
            $testResponse->assertOnlyInvalid('first_name');
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertStringStartsWith('Response has unexpected validation errors: \'last_name\'', $e->getMessage());
        }

        $testResponse->assertOnlyInvalid(['first_name', 'last_name']);

        try {
            $testResponse->assertOnlyInvalid(['first_name' => 'required']);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertStringStartsWith('Response has unexpected validation errors: \'last_name\'', $e->getMessage());
        }

        $testResponse->assertOnlyInvalid(['first_name' => 'required', 'last_name' => 'required']);
    }

    public function testAssertJsonValidationErrorsUsingAssertInvalid(): void
    {
        $data = [
            'status' => 'ok',
            'errors' => ['foo' => 'oops'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response('', 200, ['Content-Type' => 'application/json']))->setContent(json_encode($data))
        );

        $testResponse->assertInvalid('foo');
    }

    #[TestWith(['Application/Vnd.Api+Json'])]
    #[TestWith(['application/problem+json; charset=utf-8'])]
    #[TestWith(['text/json'])]
    public function testValidationChecksAndFailureDetailsRecognizeJsonMediaTypes(string $type): void
    {
        $response = TestResponse::fromBaseResponse(new Response(
            '{"data":{"errors":{"users.0.name":["Missing name"]}},"errors":{"email":["Invalid email"]}}',
            422,
            ['Content-Type' => $type],
        ));

        $response->assertOnlyInvalid(['users.0.name' => 'Missing'], responseKey: 'data.errors');
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('Invalid email');
        $response->assertValid([]);
    }

    #[TestWith(['{"errors":{"name":null}}'])]
    #[TestWith(['{"errors":false}'])]
    public function testMalformedOrPresentNullJsonErrorsDoNotCountAsMissing(string $json): void
    {
        $response = TestResponse::fromBaseResponse(new Response($json));
        $this->expectException(AssertionFailedError::class);
        $response->assertJsonMissingValidationErrors('name');
    }

    #[TestWith([null])]
    #[TestWith([[]])]
    #[TestWith([['']])]
    #[TestWith([[123]])]
    public function testFieldOnlyValidationChecksRequireAnErrorMessage(mixed $error): void
    {
        $response = TestResponse::fromBaseResponse(new JsonResponse(['errors' => ['email' => $error]]));
        $this->expectException(AssertionFailedError::class);
        $response->assertInvalid(['email']);
    }

    public function testMessageComparisonsRequireStringErrors(): void
    {
        $response = TestResponse::fromBaseResponse(new JsonResponse(['errors' => ['email' => [123]]]));
        $this->expectException(AssertionFailedError::class);
        $response->assertOnlyInvalid(['email' => '123']);
    }

    public function testAssertJsonValidationErrorsWithCharsetInContentType(): void
    {
        app()->instance('session.store', new Store('test-session', new ArraySessionHandler(1)));

        $data = [
            'message' => 'The given data was invalid.',
            'errors' => ['foo' => ['oops']],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response('', 422, ['Content-Type' => 'application/json; charset=utf-8']))->setContent(json_encode($data))
        );

        try {
            $testResponse->assertValid('foo');
            $this->fail('Expected assertValid() to fail for JSON response with charset.');
        } catch (ExpectationFailedException $e) {
            $this->assertStringContainsString('foo', $e->getMessage());
        }

        $testResponse->assertInvalid('foo');
        $testResponse->assertOnlyInvalid('foo');
    }

    public function testAssertSessionValidationErrorsUsingAssertInvalid(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('errors', $errorBag = new ViewErrorBag);

        $errorBag->put('default', new MessageBag([
            'first_name' => [
                'Your first name is required',
                'Your first name must be at least 1 character',
            ],
        ]));

        $testResponse = TestResponse::fromBaseResponse(new Response);

        $testResponse->assertValid('last_name');
        $testResponse->assertValid(['last_name']);

        $testResponse->assertSessionHasErrors();
        $testResponse->assertInvalid('first_name');
        $testResponse->assertInvalid(['first_name']);
        $testResponse->assertInvalid(['first_name' => 'required']);
        $testResponse->assertInvalid(['first_name' => 'character']);
    }

    public function testAssertSessionValidationErrorsUsingAssertValid(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('errors', $errorBag = new ViewErrorBag);

        $errorBag->put('default', new MessageBag([]));

        $testResponse = TestResponse::fromBaseResponse(new Response);

        $testResponse->assertValid();
    }

    public function testAssertingKeyIsInvalidErrorMessage(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));
        $store->put('errors', $errorBag = new ViewErrorBag);
        $testResponse = TestResponse::fromBaseResponse(new Response);

        try {
            $testResponse->assertInvalid(['input_name']);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertStringStartsWith("Failed to find a validation error in session for key: 'input_name'", $e->getMessage());
        }

        try {
            $testResponse->assertInvalid(['input_name' => 'Expected error message.']);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertStringStartsWith("Failed to find a validation error in session for key: 'input_name'", $e->getMessage());
        }
    }

    public function testInvalidWithListOfErrors(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('errors', $errorBag = new ViewErrorBag);

        $errorBag->put('default', new MessageBag([
            'first_name' => [
                'Your first name is required',
                'Your first name must be at least 1 character',
            ],
        ]));

        $testResponse = TestResponse::fromBaseResponse(new Response);

        $testResponse->assertInvalid(['first_name' => 'Your first name is required']);
        $testResponse->assertInvalid(['first_name' => 'Your first name must be at least 1 character']);
        $testResponse->assertInvalid(['first_name' => ['Your first name is required', 'Your first name must be at least 1 character']]);

        try {
            $testResponse->assertInvalid(['first_name' => ['Your first name is required', 'FOO']]);
            $this->fail();
        } catch (AssertionFailedError $e) {
            $this->assertStringStartsWith("Failed to find a validation error for key and message: 'first_name' => 'FOO'", $e->getMessage());
        }
    }

    public function testAssertJsonValidationErrorsCustomErrorsName(): void
    {
        $data = [
            'status' => 'ok',
            'data' => ['foo' => 'oops'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors('foo', 'data');
    }

    public function testAssertJsonValidationErrorsCustomNestedErrorsName(): void
    {
        $data = [
            'status' => 'ok',
            'data' => ['errors' => ['foo' => 'oops']],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors('foo', 'data.errors');
    }

    public function testAssertJsonValidationErrorsCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $data = [
            'status' => 'ok',
            'errors' => ['foo' => 'oops'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors('bar');
    }

    public function testAssertJsonValidationErrorsCanFailWhenThereAreNoErrors(): void
    {
        $this->expectException(AssertionFailedError::class);

        $data = ['status' => 'ok'];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors('bar');
    }

    public function testAssertJsonValidationErrorsFailsWhenGivenAnEmptyArray(): void
    {
        $this->expectException(AssertionFailedError::class);

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode(['errors' => ['foo' => 'oops']]))
        );

        $testResponse->assertJsonValidationErrors([]);
    }

    public function testAssertJsonValidationErrorsWithArray(): void
    {
        $data = [
            'status' => 'ok',
            'errors' => ['foo' => 'one', 'bar' => 'two'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors(['foo', 'bar']);
    }

    public function testAssertJsonValidationErrorMessages(): void
    {
        $data = [
            'status' => 'ok',
            'errors' => ['key' => 'foo'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors(['key' => 'foo']);
    }

    public function testAssertJsonValidationErrorContainsMessages(): void
    {
        $data = [
            'status' => 'ok',
            'errors' => ['key' => 'foo bar'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors(['key' => 'foo']);
    }

    public function testAssertJsonValidationErrorMessagesCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $data = [
            'status' => 'ok',
            'errors' => ['key' => 'foo'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors(['key' => 'bar']);
    }

    public function testAssertJsonValidationErrorMessageKeyCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $data = [
            'status' => 'ok',
            'errors' => ['foo' => 'value'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors(['bar' => 'value']);
    }

    public function testAssertJsonValidationErrorMessagesMultipleMessages(): void
    {
        $data = [
            'status' => 'ok',
            'errors' => ['one' => 'foo', 'two' => 'bar'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors(['one' => 'foo', 'two' => 'bar']);
    }

    public function testAssertJsonValidationErrorMessagesMultipleMessagesCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $data = [
            'status' => 'ok',
            'errors' => ['one' => 'foo', 'two' => 'bar'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors(['one' => 'foo', 'three' => 'baz']);
    }

    public function testAssertJsonValidationErrorMessagesMixed(): void
    {
        $data = [
            'status' => 'ok',
            'errors' => ['one' => 'foo', 'two' => 'bar'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors(['one' => 'foo', 'two']);
    }

    public function testAssertJsonValidationErrorMessagesMixedCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $data = [
            'status' => 'ok',
            'errors' => ['one' => 'foo', 'two' => 'bar'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors(['one' => 'taylor', 'otwell']);
    }

    public function testAssertJsonValidationErrorMessagesMultipleErrors(): void
    {
        $data = [
            'status' => 'ok',
            'errors' => [
                'one' => [
                    'First error message.',
                    'Second error message.',
                ],
            ],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors(['one' => ['First error message.', 'Second error message.']]);
    }

    public function testAssertJsonValidationErrorMessagesMultipleErrorsCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $data = [
            'status' => 'ok',
            'errors' => [
                'one' => [
                    'First error message.',
                ],
            ],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonValidationErrors(['one' => ['First error message.', 'Second error message.']]);
    }

    public function testAssertJsonMissingValidationErrors(): void
    {
        $baseResponse = tap(new Response, function ($response) {
            $response->setContent(json_encode(['errors' => [
                'foo' => [],
                'bar' => ['one', 'two'],
            ]]));
        });

        $response = TestResponse::fromBaseResponse($baseResponse);

        $response->assertJsonMissingValidationErrors('baz');

        $baseResponse = tap(new Response, function ($response) {
            $response->setContent(json_encode(['foo' => 'bar']));
        });

        $response = TestResponse::fromBaseResponse($baseResponse);
        $response->assertJsonMissingValidationErrors('foo');
    }

    public function testAssertJsonMissingValidationErrorsCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $baseResponse = tap(new Response, function ($response) {
            $response->setContent(json_encode(['errors' => [
                'foo' => [],
                'bar' => ['one', 'two'],
            ]]));
        });

        $response = TestResponse::fromBaseResponse($baseResponse);

        $response->assertJsonMissingValidationErrors('foo');
    }

    public function testAssertJsonMissingValidationErrorsCanFail2(): void
    {
        $this->expectException(AssertionFailedError::class);

        $baseResponse = tap(new Response, function ($response) {
            $response->setContent(json_encode(['errors' => [
                'foo' => [],
                'bar' => ['one', 'two'],
            ]]));
        });

        $response = TestResponse::fromBaseResponse($baseResponse);

        $response->assertJsonMissingValidationErrors('bar');
    }

    public function testAssertJsonMissingValidationErrorsCanFail3(): void
    {
        $this->expectException(AssertionFailedError::class);

        $baseResponse = tap(new Response, function ($response) {
            $response->setContent(
                json_encode([
                    'data' => [
                        'errors' => [
                            'foo' => ['one'],
                        ],
                    ],
                ]),
            );
        });

        $response = TestResponse::fromBaseResponse($baseResponse);

        $response->assertJsonMissingValidationErrors('foo', 'data.errors');
    }

    public function testAssertJsonMissingValidationErrorsWithoutArgument(): void
    {
        $data = ['status' => 'ok'];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonMissingValidationErrors();
    }

    public function testAssertJsonMissingValidationErrorsWithoutArgumentWhenErrorsIsEmpty(): void
    {
        $data = ['status' => 'ok', 'errors' => []];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $this->assertSame($testResponse, $testResponse->assertJsonMissingValidationErrors());
    }

    public function testAssertJsonMissingValidationErrorsWithoutArgumentCanFail(): void
    {
        $this->expectException(AssertionFailedError::class);

        $data = ['errors' => ['foo' => []]];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonMissingValidationErrors();
    }

    public function testAssertJsonMissingValidationErrorsOnInvalidJson(): void
    {
        $this->expectExceptionObject(new AssertionFailedError('Invalid JSON was returned from the route.'));

        $invalidJsonResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent('~invalid json')
        );

        $invalidJsonResponse->assertJsonMissingValidationErrors();
    }

    public function testAssertJsonMissingValidationErrorsCustomErrorsName(): void
    {
        $data = [
            'status' => 'ok',
            'data' => ['foo' => 'oops'],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonMissingValidationErrors('bar', 'data');
    }

    public function testAssertJsonMissingValidationErrorsNestedCustomErrorsName1(): void
    {
        $data = [
            'status' => 'ok',
            'data' => [
                'errors' => ['foo' => 'oops'],
            ],
        ];

        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode($data))
        );

        $testResponse->assertJsonMissingValidationErrors('bar', 'data.errors');
    }

    public function testAssertJsonMissingValidationErrorsNestedCustomErrorsName2(): void
    {
        $testResponse = TestResponse::fromBaseResponse(
            (new Response)->setContent(json_encode([]))
        );

        $testResponse->assertJsonMissingValidationErrors('bar', 'data.errors');
    }

    public function testAssertJsonIsArray(): void
    {
        $responseArray = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceStub));
        $responseArray->assertJsonIsArray();
    }

    public function testAssertJsonIsNotArray(): void
    {
        $this->expectException(ExpectationFailedException::class);

        $responseObject = TestResponse::fromBaseResponse(new Response([
            'foo' => 'bar',
        ]));
        $responseObject->assertJsonIsArray();
    }

    #[TestWith(['{}', null])]
    #[TestWith(['{"0":"value"}', null])]
    #[TestWith(['{"data":{}}', 'data'])]
    #[TestWith(['{"data":{"0":"value"}}', 'data'])]
    public function testAssertJsonIsNotArrayForObjectsThatDecodeToLists(string $json, ?string $key): void
    {
        $this->expectException(ExpectationFailedException::class);

        TestResponse::fromBaseResponse(new Response($json))->assertJsonIsArray($key);
    }

    public function testAssertJsonIsArrayForWildcardSelectionOfAnObject(): void
    {
        TestResponse::fromBaseResponse(new Response('{"data":{"first":[]}}'))->assertJsonIsArray('data.*');
    }

    #[TestWith(['{"data":[]}'])]
    #[TestWith(['{"data":[{"items":[]},{}]}'])]
    #[TestWith(['{"data":[{"items":[]},{"items":{}}]}'])]
    public function testJsonWildcardChecksTheShapeOfEveryMatch(string $json): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('data.*.items');
        TestResponse::fromBaseResponse(new Response($json))->assertJsonIsArray('data.*.items');
    }

    public function testAssertJsonIsObject(): void
    {
        $responseObject = TestResponse::fromBaseResponse(new Response([
            'foo' => 'bar',
        ]));
        $responseObject->assertJsonIsObject();
    }

    #[TestWith(['{}', null])]
    #[TestWith(['{"0":"value"}', null])]
    #[TestWith(['{"data":{}}', 'data'])]
    #[TestWith(['{"data":{"0":"value"}}', 'data'])]
    public function testAssertJsonIsObjectForObjectsThatDecodeToLists(string $json, ?string $key): void
    {
        TestResponse::fromBaseResponse(new Response($json))->assertJsonIsObject($key);
    }

    public function testAssertJsonIsNotObject(): void
    {
        $this->expectException(ExpectationFailedException::class);

        $responseArray = TestResponse::fromBaseResponse(new Response(new JsonSerializableSingleResourceStub));
        $responseArray->assertJsonIsObject();
    }

    public function testAssertDownloadOffered(): void
    {
        $testResponse = TestResponse::fromBaseResponse(new Response(
            'Hello World',
            200,
            [
                'Content-Disposition' => 'attachment; filename=file.txt',
            ]
        ));
        $testResponse->assertDownload();
    }

    public function testAssertDownloadOfferedWithAFileName(): void
    {
        $testResponse = TestResponse::fromBaseResponse(new Response(
            'Hello World',
            200,
            [
                'Content-Disposition' => 'attachment; filename = file.txt',
            ]
        ));
        $testResponse->assertDownload('file.txt');
    }

    public function testAssertDownloadOfferedWorksWithBinaryFileResponse(): void
    {
        $testResponse = TestResponse::fromBaseResponse(new BinaryFileResponse(
            __DIR__ . '/Fixtures/file.json',
            200,
            [],
            true,
            'attachment'
        ));
        $testResponse->assertDownload('file.json');
    }

    public function testAssertDownloadOfferedFailsWithInlineContentDisposition(): void
    {
        $this->expectException(AssertionFailedError::class);
        $testResponse = TestResponse::fromBaseResponse(new BinaryFileResponse(
            __DIR__ . '/Fixtures/file.json',
            200,
            [],
            true,
            'inline'
        ));
        $testResponse->assertDownload();
    }

    public function testDownloadRejectsAnExplicitNullFilename(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('', 200, ['Content-Disposition' => 'attachment']));

        $this->expectException(AssertionFailedError::class);
        $response->assertDownload(null);
    }

    public function testDownloadRequiresOneDisposition(): void
    {
        $response = new Response('', 200, ['Content-Disposition' => ['attachment', 'inline']]);

        $this->expectException(AssertionFailedError::class);
        TestResponse::fromBaseResponse($response)->assertDownload();
    }

    #[TestWith(['attachment; filename = "test file.txt"', 'test file.txt'])]
    #[TestWith(['Attachment; size=13; FILENAME="a; \"b\"=c.txt"', 'a; "b"=c.txt'])]
    #[TestWith(["attachment; filename*=UTF-8'en'a+b%20c.txt", 'a+b c.txt'])]
    public function testDownloadMatchesTheOriginalFilename(string $header, string $filename): void
    {
        TestResponse::fromBaseResponse(new Response('', 200, ['Content-Disposition' => $header]))
            ->assertDownload($filename);
    }

    #[TestWith(["attachment; filename=a.txt; filename*=utf-8''%C3%A4.txt"])]
    #[TestWith(["attachment; filename=a.txt; filename*=iso-8859-1''%E4.txt"])]
    public function testDownloadCannotMatchTheFallbackWhenAnExtendedNameExists(string $header): void
    {
        $this->expectException(AssertionFailedError::class);
        TestResponse::fromBaseResponse(new Response('', 200, ['Content-Disposition' => $header]))
            ->assertDownload('a.txt');
    }

    public function testMacroable(): void
    {
        TestResponse::macro('foo', function () {
            return 'bar';
        });

        $response = TestResponse::fromBaseResponse(new Response);

        $this->assertSame(
            'bar',
            $response->foo()
        );
    }

    public function testCanBeCreatedFromBinaryFileResponses(): void
    {
        $path = __DIR__ . '/Fixtures/file.json';

        $response = TestResponse::fromBaseResponse(new BinaryFileResponse($path));

        $this->assertSame($path, $response->getFile()->getPathname());
    }

    public function testJsonHelper(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(new JsonSerializableMixedResourcesStub));

        $this->assertSame(['foobar_foo' => 'foo', 'foobar_bar' => 'bar'], $response->json('foobar'));
        $this->assertSame('foo', $response->json('foobar.foobar_foo'));
        $this->assertNull($response->json('missing_key'));
        $this->assertEquals(
            json_decode($response->getContent(), true),
            $response->json()
        );
    }

    public function testItCanBeTapped(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->setContent('')->setStatusCode(418)
        );

        $response->tap(function ($response) {
            $this->assertInstanceOf(TestResponse::class, $response);
        })->assertStatus(418);
    }

    public function testAssertPlainCookie(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->withCookie(new Cookie('cookie-name', 'cookie-value'))
        );

        $response->assertPlainCookie('cookie-name')->assertPlainCookie('cookie-name', 'cookie-value');

        $this->expectException(AssertionFailedError::class);
        $response->assertPlainCookie('cookie-name', null);
    }

    public function testNullCookieDoesNotNeedAnEncrypter(): void
    {
        $response = TestResponse::fromBaseResponse((new Response)->withCookie(new Cookie('expired')));
        $response->assertCookie('expired', null);
        $this->assertNull($response->getCookie('expired')->getValue());
    }

    public function testAssertCookie(): void
    {
        $container = Container::getInstance();
        $encrypter = new Encrypter(str_repeat('a', 16));
        $container->instance('encrypter', $encrypter);

        $cookieName = 'cookie-name';
        $cookieValue = 'cookie-value';
        $encryptedValue = $encrypter->encryptString(CookieValuePrefix::create($cookieName, $encrypter->getKey()) . $cookieValue);

        $response = TestResponse::fromBaseResponse(
            (new Response)->withCookie(new Cookie($cookieName, $encryptedValue))
        );

        $response->assertCookie($cookieName, $cookieValue);

        $this->expectException(AssertionFailedError::class);
        $response->assertCookie($cookieName, null);
    }

    public function testAssertCookieExpired(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->withCookie(new Cookie('cookie-name', 'cookie-value', time() - 5000))
        );

        $response->assertCookieExpired('cookie-name');
    }

    public function testAssertSessionCookieExpiredDoesNotTriggerOnSessionCookies(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->withCookie(new Cookie('cookie-name', 'cookie-value', 0))
        );

        $this->expectException(ExpectationFailedException::class);

        $response->assertCookieExpired('cookie-name');
    }

    public function testAssertCookieNotExpired(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->withCookie(new Cookie('cookie-name', 'cookie-value', time() + 5000))
        );

        $response->assertCookieNotExpired('cookie-name');
    }

    public function testAssertSessionCookieNotExpired(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->withCookie(new Cookie('cookie-name', 'cookie-value', 0))
        );

        $response->assertCookieNotExpired('cookie-name');
    }

    public function testAssertCookieMissing(): void
    {
        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertCookieMissing('cookie-name');
    }

    public function testAssertLocation(): void
    {
        app()->instance('url', $url = new UrlGenerator(new RouteCollection, new Request));

        $response = TestResponse::fromBaseResponse(
            new RedirectResponse($url->to('https://foo.com'))
        );

        $response->assertLocation('https://foo.com');

        $this->expectException(ExpectationFailedException::class);
        $response->assertLocation('https://foo.net');
    }

    public function testAssertRedirectContains(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response('', 302))->withHeaders(['Location' => 'https://url.com'])
        );

        $response->assertRedirectContains('url.com');

        $this->expectException(ExpectationFailedException::class);

        $response->assertRedirectContains('url.net');
    }

    public function testCreatedResponseCanHaveALocationWithoutBeingARedirect(): void
    {
        app()->instance('url', new UrlGenerator(new RouteCollection, new Request));
        $response = TestResponse::fromBaseResponse(new Response('', 201, ['Location' => '/posts/1']));
        $response->assertLocation('/posts/1');

        $this->expectException(ExpectationFailedException::class);
        $response->assertRedirect();
    }

    public function testRedirectTargetReturnsTheOriginalLocationAndRejectsRepeatedLines(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('', 301, ['Location' => '/foo']));
        $this->assertSame('/foo', $response->redirectTarget());

        $response->headers->set('Location', ['/foo', '/bar']);
        $this->expectException(ExpectationFailedException::class);
        $response->redirectTarget();
    }

    public function testAssertRedirectContainsFailsForARedirectWithoutALocation(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('', 302));

        $this->expectExceptionObject(new ExpectationFailedException('one nonblank Location'));

        $response->assertRedirectContains('url.com');
    }

    public function testBlankLocationCannotMatchTheRootUrl(): void
    {
        app()->instance('url', new UrlGenerator(new RouteCollection, new Request));
        $response = TestResponse::fromBaseResponse(new Response('', 302, ['Location' => '']));

        $this->expectExceptionObject(new ExpectationFailedException('Expected one nonblank Location header.'));
        $response->assertLocation('/');
    }

    public function testAssertHeaderContainsSuccess(): void
    {
        $baseResponse = tap(new Response, function ($response) {
            $response->headers->set('X-Custom-Header', 'prefix-value-suffix');
        });

        $response = TestResponse::fromBaseResponse($baseResponse);

        $response->assertHeaderContains('X-Custom-Header', 'value');
    }

    public function testAssertHeaderContainsFailure(): void
    {
        $baseResponse = tap(new Response, function ($response) {
            $response->headers->set('X-Custom-Header', 'unrelated');
        });

        $response = TestResponse::fromBaseResponse($baseResponse);

        $this->expectExceptionObject(new AssertionFailedError('Header [X-Custom-Header] was found, but [unrelated] does not contain [value].'));

        $response->assertHeaderContains('X-Custom-Header', 'value');
    }

    public function testAssertRedirect(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response('', 302))->withHeaders(['Location' => 'https://url.com'])
        );

        $response->assertRedirect();

        app()->instance('url', new UrlGenerator(new RouteCollection, new Request));
        $uri = Uri::of('https://url.com/bar');
        $response = TestResponse::fromBaseResponse($uri->redirect());
        $response->assertRedirect($uri);
    }

    public function testRedirectRejectsAnExplicitNullDestination(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('', 302, ['Location' => '/posts']));

        $this->expectException(AssertionFailedError::class);
        $response->assertRedirect(null);
    }

    public function testAssertRedirectBack(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->setPreviousUrl('https://url.com');

        app()->instance('url', $url = new UrlGenerator(new RouteCollection, new Request));
        $url->setSessionResolver(fn () => app('session.store'));

        $response = TestResponse::fromBaseResponse(
            (new Response('', 302))->withHeaders(['Location' => 'https://url.com'])
        );

        $response->assertRedirectBack();

        $this->expectException(ExpectationFailedException::class);

        $store->setPreviousUrl('https://url.net');

        $response->assertRedirectBack();
    }

    public function testAssertRedirectBackAcceptsTheUrlRebuiltByBack(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->setPreviousUrl('https://foo.com/posts?filter[status]=open');

        app()->instance('url', $url = new UrlGenerator(new RouteCollection, Request::create('https://foo.com')));
        $url->setSessionResolver(fn () => app('session.store'));

        $response = TestResponse::fromBaseResponse((new Redirector($url))->back());

        $response->assertRedirectBack();

        $this->expectException(ExpectationFailedException::class);

        $store->setPreviousUrl('https://foo.com/posts?filter[status]=closed');

        $response->assertRedirectBack();
    }

    public function testGetDecryptedCookie(): void
    {
        $response = TestResponse::fromBaseResponse(
            (new Response)->withCookie(new Cookie('cookie-name', 'cookie-value'))
        );

        $cookie = $response->getCookie('cookie-name', false);

        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertSame('cookie-name', $cookie->getName());
        $this->assertSame('cookie-value', $cookie->getValue());
    }

    #[TestWith([null])]
    #[TestWith([['field' => 'invalid']])]
    public function testInvalidSessionErrorsFailAsAnAssertion(?array $errors): void
    {
        $store = new Store('test-session', new ArraySessionHandler(1));
        $store->put('errors', $errors);
        $response = new TestResponseWithSession(new Response, $store);

        $this->expectException(AssertionFailedError::class);
        $response->assertSessionHasErrors('field');
    }

    public function testAssertSessionHasErrors(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('errors', $errorBag = new ViewErrorBag);

        $errorBag->put('default', new MessageBag([
            'foo' => [
                'foo is required',
            ],
        ]));

        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertSessionHasErrors(['foo']);
    }

    public function testAssertJsonSerializedSessionHasErrors(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1), null, 'json'));

        $store->put('errors', $errorBag = new ViewErrorBag);

        $errorBag->put('default', new MessageBag([
            'foo' => [
                'foo is required',
            ],
        ]));

        $store->save(); // Required to serialize error bag to JSON

        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertSessionHasErrors(['foo']);
    }

    public function testAssertSessionDoesntHaveErrors(): void
    {
        $this->expectException(AssertionFailedError::class);

        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('errors', $errorBag = new ViewErrorBag);

        $errorBag->put('default', new MessageBag([
            'foo' => [
                'foo is required',
            ],
        ]));

        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertSessionDoesntHaveErrors(['foo']);
    }

    #[TestWith([['name', 'missing']])]
    #[TestWith([['name' => 'wrong']])]
    #[TestWith([['name' => null]])]
    #[TestWith([['name' => []]])]
    #[TestWith([[]])]
    public function testOnlyInvalidChecksEveryExpectedSessionFieldAndMessage(array $expected): void
    {
        $store = new Store('test', new ArraySessionHandler(1));
        $store->put('errors', (new ViewErrorBag)->put('default', new MessageBag(['name' => ['required']])));
        $response = new TestResponseWithSession(new Response, $store);

        $this->expectException(AssertionFailedError::class);
        $response->assertOnlyInvalid($expected);
    }

    public function testEmptyValidationChecksUseTheSelectedBag(): void
    {
        $store = new Store('test', new ArraySessionHandler(1));
        $store->put('errors', $bags = new ViewErrorBag);
        $response = new TestResponseWithSession(new Response, $store);
        $response->assertSessionHasNoErrors();

        $bags->put('default', new MessageBag(['name' => []]));
        $bags->put('profile', new MessageBag(['name' => ['required']]));
        $response->assertSessionDoesntHaveErrors([])->assertValid([])->assertSessionHasErrors(errorBag: 'profile');

        $this->expectException(AssertionFailedError::class);
        $response->assertSessionHasNoErrors();
    }

    public function testAssertSessionHasNoErrors(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('errors', $errorBag = new ViewErrorBag);

        $errorBag->put('default', new MessageBag([
            'foo' => [
                'foo is required',
            ],
        ]));

        $errorBag->put('some-other-bag', new MessageBag([
            'bar' => [
                'bar is required',
            ],
        ]));

        $response = TestResponse::fromBaseResponse(new Response);

        try {
            $response->assertSessionHasNoErrors();
            $this->fail('Expected errors in both session bags.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString('foo is required', $e->getMessage());
            $this->assertStringContainsString('bar is required', $e->getMessage());
        }
    }

    public function testAssertSessionHas(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('foo', 'value');
        $store->put('bar', 'value');

        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertSessionHas('foo');
        $response->assertSessionHas('bar');
        $response->assertSessionHas(['foo', 'bar']);
    }

    #[TestWith(['assertSessionHas'])]
    #[TestWith(['assertSessionHasInput'])]
    #[TestWith(['assertSessionMissing'])]
    #[TestWith(['assertSessionMissingInput'])]
    public function testSessionAssertionsRejectEmptyBatches(string $method): void
    {
        $response = new TestResponseWithSession(new Response, new Store('test', new ArraySessionHandler(1)));

        $this->expectException(AssertionFailedError::class);
        $response->{$method}([]);
    }

    #[TestWith(['assertSessionHas'])]
    #[TestWith(['assertSessionHasInput'])]
    public function testSessionBatchRejectsASeparateValue(string $method): void
    {
        $store = new Store('test', new ArraySessionHandler(1));
        $store->put('count', 2);
        $store->put('_old_input', ['count' => 2]);
        $response = new TestResponseWithSession(new Response, $store);

        $this->expectException(AssertionFailedError::class);
        $response->{$method}(['count' => 2], null);
    }

    public function testAssertSessionHasWithValues(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('foo', 'apple');
        $store->put('bar', 'banana');
        $store->put('count', 2);
        $store->put('items', []);
        $store->put('settings', (object) ['enabled' => true]);

        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertSessionHas([
            'foo' => 'apple',
            'bar' => 'banana',
            'count' => 2,
            'items' => [],
            'settings' => (object) ['enabled' => true],
        ]);

        $this->expectException(AssertionFailedError::class);
        $response->assertSessionHas(['count' => '2', 'settings' => (object) ['enabled' => true]]);
    }

    public function testSessionDiffShowsAllMismatches(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('foo', 'wrong1');
        $store->put('bar', 'wrong2');

        $response = TestResponse::fromBaseResponse(new Response);

        try {
            $response->assertSessionHas([
                'foo' => 'apple',
                'bar' => 'banana',
            ]);
        } catch (ExpectationFailedException $e) {
            $diff = $e->getComparisonFailure()->getDiff();
            $this->assertStringContainsString('wrong1', $diff);
            $this->assertStringContainsString('wrong2', $diff);
            $this->assertStringContainsString('apple', $diff);
            $this->assertStringContainsString('banana', $diff);

            return;
        }

        $this->fail('Expected both session values to differ.');
    }

    public function testAssertSessionHasWithMixedKeys(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('foo', 'apple');
        $store->put('bar', 'banana');
        $store->put('baz', 'cherry');

        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertSessionHas([
            'baz',
            'foo' => 'apple',
            'bar' => 'banana',
        ]);
    }

    public function testAssertSessionHasWithClosures(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('foo', 'apple');
        $store->put('bar', 'banana');

        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertSessionHas([
            'foo' => fn ($value) => $value === 'apple',
            'bar' => 'banana',
        ]);
    }

    public function testAssertSessionMissing(): void
    {
        $this->expectException(AssertionFailedError::class);

        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('foo', 'value');

        $response = TestResponse::fromBaseResponse(new Response);
        $response->assertSessionMissing('foo');
    }

    #[TestWith(['foo', 'goodvalue'])]
    #[TestWith([['foo', 'bar'], 'goodvalue'])]
    public function testAssertSessionMissingValueIsPresent(array|string $key, mixed $value): void
    {
        $this->expectException(AssertionFailedError::class);

        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('foo', 'goodvalue');

        $response = TestResponse::fromBaseResponse(new Response);
        $response->assertSessionMissing($key, $value);
    }

    public function testMissingSessionKeysRejectKeyValuePairs(): void
    {
        app()->instance('session.store', new Store('test-session', new ArraySessionHandler(1)));
        $response = TestResponse::fromBaseResponse(new Response);

        $this->expectException(AssertionFailedError::class);
        $response->assertSessionMissing(['status' => 'done']);
    }

    public function testAssertSessionMissingValueIsPresentClosure(): void
    {
        $this->expectException(AssertionFailedError::class);

        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('foo', 'goodvalue');

        $key = 'foo';

        $value = function ($value) {
            return $value === 'goodvalue';
        };

        $response = TestResponse::fromBaseResponse(new Response);
        $response->assertSessionMissing($key, $value);
    }

    #[TestWith(['foo', 'badvalue'])]
    #[TestWith([['foo', 'absent'], 'badvalue'])]
    #[TestWith([['foo', 'absent'], null])]
    public function testAssertSessionMissingValueIsMissing(array|string $key, mixed $value): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('foo', 'goodvalue');

        $response = TestResponse::fromBaseResponse(new Response);
        $response->assertSessionMissing($key, $value);
    }

    public function testAssertSessionMissingValueIsMissingClosure(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('foo', 'goodvalue');

        $response = TestResponse::fromBaseResponse(new Response);
        $response->assertSessionMissing(['absent', 'foo'], static fn (string $value): bool => $value === 'badvalue');
    }

    public function testAssertSessionHasInput(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('_old_input', [
            'foo' => 'value',
            'bar' => 'value',
        ]);

        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertSessionHasInput('foo');
        $response->assertSessionHasInput('foo', 'value');
        $response->assertSessionHasInput('bar');
        $response->assertSessionHasInput('bar', 'value');
        $response->assertSessionHasInput(['foo', 'bar']);
        $response->assertSessionHasInput('foo', function ($value) {
            return $value === 'value';
        });
    }

    public function testAssertSessionMissingInput(): void
    {
        app()->instance('session.store', $store = new Store('test-session', new ArraySessionHandler(1)));

        $store->put('_old_input', [
            'foo' => 'value',
        ]);

        $response = TestResponse::fromBaseResponse(new Response);

        $response->assertSessionMissingInput('bar');
        $response->assertSessionMissingInput(['bar', 'baz']);
    }

    public function testGetEncryptedCookieAfterKeyRotation(): void
    {
        $writer = new Encrypter(str_repeat('a', 16));
        $reader = (new Encrypter(str_repeat('b', 16)))->previousKeys([$writer->getKey()]);
        Container::getInstance()->instance('encrypter', $reader);

        $cookieName = 'cookie-name';
        $cookieValue = 'cookie-value';
        $encryptedValue = $writer->encryptString(CookieValuePrefix::create($cookieName, $writer->getKey()) . $cookieValue);

        $response = TestResponse::fromBaseResponse(
            (new Response)->withCookie(new Cookie($cookieName, $encryptedValue))
                ->withCookie(new Cookie('other', $encryptedValue))
        );

        $cookie = $response->getCookie($cookieName);

        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertSame($cookieName, $cookie->getName());
        $this->assertSame($cookieValue, $cookie->getValue());
        $this->assertSame($encryptedValue, $response->getCookie('other', decrypt: false)->getValue());

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('Cookie [other]');
        $response->getCookie('other');
    }

    public function testHandledExceptionIsIncludedInAssertionFailure(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('', 500))
            ->withExceptions(collect([new Exception('Unexpected exception.')]));

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessageMatches('/Expected response status code \[200\] but received 500.*Exception: Unexpected exception/s');

        $response->assertStatus(200);
    }

    public function testMalformedSessionErrorsCannotMaskARedirectAssertionFailure(): void
    {
        $session = new Store('test-session', new NullSessionHandler);
        $session->put('errors', ['field' => 'invalid']);
        $response = TestResponse::fromBaseResponse((new RedirectResponse('/'))->setSession($session));

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessageIsOrContains('Expected response status code [200] but received 302');
        $response->assertOk();
    }

    public function testValidationErrorsAreIncludedInAssertionFailure(): void
    {
        $response = TestResponse::fromBaseResponse(
            tap(new RedirectResponse('/'))
                ->setSession(new Store('test-session', new NullSessionHandler))
                ->withErrors([
                    'first_name' => 'The first name field is required.',
                    'last_name' => 'The last name field is required.',
                ])
        );

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessageMatches('/Expected response status code \[200\] but received 302.*The first name field is required.*The last name field is required/s');

        $response->assertStatus(200);
    }

    public function testValidationErrorsAreIncludedInAssertionFailureWhenSessionIsJsonSerialized(): void
    {
        $session = new Store('test-session', new NullSessionHandler, null, 'json');

        $response = TestResponse::fromBaseResponse(
            tap(new RedirectResponse('/'))
                ->setSession($session)
                ->withErrors([
                    'first_name' => 'The first name field is required.',
                    'last_name' => 'The last name field is required.',
                ])
        );

        $session->save(); // Required to serialize error bag to JSON

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessageMatches('/Expected response status code \[200\] but received 302.*The first name field is required.*The last name field is required/s');

        $response->assertStatus(200);
    }

    public function testValidationErrorsAreIncludedInAssertionFailureWhenJsonSerializedSessionIsNotSaved(): void
    {
        $response = TestResponse::fromBaseResponse(
            tap(new RedirectResponse('/'))
                ->setSession(new Store('test-session', new NullSessionHandler, null, 'json'))
                ->withErrors([
                    'first_name' => 'The first name field is required.',
                    'last_name' => 'The last name field is required.',
                ])
        );

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessageMatches('/Expected response status code \[200\] but received 302.*The first name field is required.*The last name field is required/s');

        $response->assertStatus(200);
    }

    public function testJsonErrorsAreIncludedInAssertionFailure(): void
    {
        $response = TestResponse::fromBaseResponse(new JsonResponse([
            'errors' => [
                'first_name' => ['The first name field is required.'],
                'last_name' => ['The last name field is required.'],
            ],
        ], 422));

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessageMatches('/Expected response status code \[200\] but received 422.*The first name field is required.*The last name field is required/s');

        $response->assertStatus(200);
    }

    public function testJsonErrorsAreIncludedInAssertionFailureWithCharsetInContentType(): void
    {
        $response = TestResponse::fromBaseResponse(new JsonResponse([
            'errors' => [
                'first_name' => ['The first name field is required.'],
                'last_name' => ['The last name field is required.'],
            ],
        ], 422, ['Content-Type' => 'application/json; charset=utf-8']));

        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessageMatches('/Expected response status code \[200\] but received 422.*The first name field is required.*The last name field is required/s');

        $response->assertStatus(200);
    }

    public function testAssertionFailureDoesNotConsumeUnreadJsonStreamOrThrowOnUnencodableJson(): void
    {
        $streamed = false;
        $responses = [
            new StreamedResponse(
                static function () use (&$streamed): void {
                    $streamed = true;
                    echo '{"errors":{"name":["bad"]}}';
                },
                422,
                ['Content-Type' => 'application/json; charset=utf-8']
            ),
            new Response(
                '{"errors":{"x":["bad"]},"amount":1e400}',
                422,
                ['Content-Type' => 'application/json; charset=utf-8']
            ),
        ];

        foreach ($responses as $baseResponse) {
            $caught = null;

            try {
                TestResponse::fromBaseResponse($baseResponse)->assertStatus(200);
            } catch (ExpectationFailedException $exception) {
                $caught = $exception;
            }

            $this->assertNotNull($caught);
            $this->assertStringContainsString('Expected response status code [200] but received 422.', $caught->getMessage());
        }

        $this->assertFalse($streamed);
    }

    public function testItHandlesFalseJson(): void
    {
        $response = TestResponse::fromBaseResponse(
            new Response(false, 422, ['Content-Type' => 'application/json'])
        );

        $this->expectExceptionObject(new ExpectationFailedException('Expected response status code [200] but received 422.'));

        $response->assertStatus(200);
    }

    public function testItHandlesEncodedJson(): void
    {
        $response = TestResponse::fromBaseResponse(
            new Response('b"x£½V*.I,)-V▓R╩¤V¬\x05\x00+ü\x059"', 422, ['Content-Type' => 'application/json', 'Content-Encoding' => 'gzip'])
        );

        $this->expectExceptionObject(new ExpectationFailedException('Expected response status code [200] but received 422.'));

        $response->assertStatus(200);
    }

    public function testAssertViewHasAcceptsTheExactKeylessModel(): void
    {
        $model = new TestModel;

        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foo' => $model],
        ]);

        $response->assertViewHas('foo', $model);
    }

    public function testAssertViewHasRejectsADifferentKeylessModel(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foo' => new TestModel],
        ]);

        $this->expectException(AssertionFailedError::class);

        $response->assertViewHas('foo', new TestModel);
    }

    public function testAssertViewHasAcceptsAModelWithTheSameStoredIdentity(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foo' => new TestModel(['id' => 1])],
        ]);

        $response->assertViewHas('foo', new TestModel(['id' => 1]));
    }

    public function testAssertViewHasAcceptsACollectionContainingTheExactKeylessModels(): void
    {
        $collection = new EloquentCollection([new TestModel, new TestModel]);

        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foos' => $collection],
        ]);

        $response->assertViewHas('foos', $collection);
    }

    public function testAssertViewHasRejectsACollectionContainingDifferentKeylessModels(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foos' => new EloquentCollection([new TestModel, new TestModel])],
        ]);

        $this->expectException(AssertionFailedError::class);

        $response->assertViewHas('foos', new EloquentCollection([new TestModel, new TestModel]));
    }

    public function testAssertViewHasAcceptsACollectionWithTheSameStoredIdentities(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => [
                'foos' => new EloquentCollection([
                    new TestModel(['id' => 1]),
                    new TestModel(['id' => 2]),
                ]),
            ],
        ]);

        $response->assertViewHas('foos', new EloquentCollection([
            new TestModel(['id' => 1]),
            new TestModel(['id' => 2]),
        ]));
    }

    public function testAssertViewHasRejectsANonModelAsAnAssertionFailure(): void
    {
        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foo' => 'not a model'],
        ]);

        $this->expectException(AssertionFailedError::class);

        $response->assertViewHas('foo', new TestModel);
    }

    public function testAssertViewHasReportsAMissingCollectionKeyAsAnAssertionFailure(): void
    {
        $actual = new EloquentCollection([
            0 => new TestModel(['id' => 1]),
            1 => new TestModel(['id' => 2]),
        ]);
        $expected = new EloquentCollection([
            0 => new TestModel(['id' => 1]),
            2 => new TestModel(['id' => 2]),
        ]);

        $response = $this->makeMockResponse([
            'render' => 'hello world',
            'gatherData' => ['foos' => $actual],
        ]);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('Failed asserting that the collection at [foos.2] matches the given collection.');

        $response->assertViewHas('foos', $expected);
    }

    public function testBinaryFileContentCanBeAssertedWithoutClassifyingTheResponseAsStreamed(): void
    {
        $response = TestResponse::fromBaseResponse(
            new BinaryFileResponse(__DIR__ . '/Fixtures/file.json')
        );

        $response->assertContent('{"foo":"bar"}');
        $response->assertNotStreamed();
        $response->assertStreamedContent('{"foo":"bar"}');
        $response->assertStreamedJsonContent(['foo' => 'bar']);
    }

    public function testHeadStreamedContentDoesNotInvokeCallbackProducer(): void
    {
        $invocations = 0;
        $response = TestResponse::fromBaseResponse(
            new StreamedResponse(function () use (&$invocations): void {
                ++$invocations;

                echo 'content';
            }),
            Request::create('/', 'HEAD'),
        );

        $response->assertStreamedContent('');
        $this->assertSame(0, $invocations);
    }

    public function testHeadStreamedContentDoesNotInvokeIterableProducer(): void
    {
        $invocations = 0;
        $chunks = (function () use (&$invocations): iterable {
            ++$invocations;

            yield 'content';
        })();
        $response = TestResponse::fromBaseResponse(
            new IterableStreamedResponse($chunks),
            Request::create('/', 'HEAD'),
        );
        unset($chunks);

        $response->assertStreamedContent('');
        $this->assertSame(0, $invocations);
    }

    public function testRenderedTextAssertionsNormalizeMarkupEntitiesAndWhitespace(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(
            "<main><p>Hello&nbsp;<strong>beautiful</strong>\u{2003}World</p><span>0</span></main>"
        ));

        $response
            ->assertSee(['beautiful', 'World'])
            ->assertSeeHtml(['<main>', '<strong>beautiful</strong>'])
            ->assertSeeHtmlInOrder(['<main>', '<span>0</span>'])
            ->assertSeeText(['Hello beautiful World', '0'])
            ->assertSeeTextInOrder(['Hello', 'beautiful', 'World', '0'])
            ->assertDontSee(['Goodbye', '<footer>'])
            ->assertDontSeeHtml(['<footer>', '<span>1</span>'])
            ->assertDontSeeText(['Goodbye World', '1']);
    }

    public function testRenderedTextAssertionsRetainMalformedUtf8Matching(): void
    {
        $response = TestResponse::fromBaseResponse(new Response("<p>Hello \xFF World</p>"));

        $response
            ->assertSeeText("Hello \xFF World", escape: false)
            ->assertDontSeeText("Goodbye \xFF World", escape: false);
    }

    public function testRenderedTextAssertionsRejectExpectedValuesWithoutVisibleText(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('<p>Hello World</p>'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIs(
            'Failed asserting that the expected value "<strong></strong>" contains visible text.'
        );

        $response->assertSeeText('<strong></strong>', escape: false);
    }

    public function testAssertInvalidRejectsEmptyExpectationsDespiteSessionErrors(): void
    {
        $store = new Store('test', new ArraySessionHandler(1));
        $store->put('errors', (new ViewErrorBag)->put('default', new MessageBag(['email' => ['required']])));
        $response = new TestResponseWithSession(new Response, $store);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('No validation errors were provided.');
        $response->assertInvalid([]);
    }

    public function testAssertInvalidRejectsEmptyExpectationsForJsonResponses(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(
            '{"errors":{"email":["The email field is required."]}}',
            422,
            ['Content-Type' => 'application/json'],
        ));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('No validation errors were provided.');

        $response->assertInvalid([]);
    }

    public function testAssertOnlyInvalidRejectsEmptyExpectationsForJsonResponses(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(
            '{"errors":{"email":["The email field is required."]}}',
            422,
            ['Content-Type' => 'application/json'],
        ));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('No validation errors were provided.');

        $response->assertOnlyInvalid([]);
    }

    public function testSessionMissingInputReportsTheUnexpectedKey(): void
    {
        $store = new Store('test-session', new ArraySessionHandler(1));
        $store->put('_old_input', ['present' => 'value']);
        $response = new TestResponseWithSession(new Response, $store);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('Session has unexpected key [present].');

        $response->assertSessionMissingInput('present');
    }

    public function testSessionHasRejectsNonNullValueExpectedAsNull(): void
    {
        $store = new Store('test-session', new ArraySessionHandler(1));
        $store->put('present', 'value');
        $response = new TestResponseWithSession(new Response, $store);

        $this->expectException(AssertionFailedError::class);
        $response->assertSessionHas(['present' => null]);
    }

    public function testSessionHasRejectsAnAbsentKeyExpectedAsNull(): void
    {
        $store = new Store('test-session', new ArraySessionHandler(1));
        $response = new TestResponseWithSession(new Response, $store);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('Session is missing expected key [missing].');

        $response->assertSessionHas(['missing' => null]);
    }

    public function testNullSessionValuesArePresent(): void
    {
        $store = new Store('test-session', new ArraySessionHandler(1));
        $store->put('present', null);
        $store->put('_old_input', ['present' => null]);
        $response = new TestResponseWithSession(new Response, $store);

        $response->assertSessionHas('present')
            ->assertSessionHas('present', null)
            ->assertSessionHas(['present' => null])
            ->assertSessionHasInput('present')
            ->assertSessionHasInput(['present' => null]);
    }

    #[TestWith(['assertSessionMissing'])]
    #[TestWith(['assertSessionMissingInput'])]
    public function testNullSessionValuesAreNotMissing(string $method): void
    {
        $store = new Store('test-session', new ArraySessionHandler(1));
        $store->put('present', null);
        $store->put('_old_input', ['present' => null]);
        $response = new TestResponseWithSession(new Response, $store);

        $this->expectException(AssertionFailedError::class);
        $response->{$method}('present');
    }

    #[TestWith(['assertSessionHas'])]
    #[TestWith(['assertSessionHasInput'])]
    public function testMissingSessionValuesDoNotMatchFalse(string $method): void
    {
        $response = new TestResponseWithSession(new Response, new Store('test', new ArraySessionHandler(1)));

        $this->expectException(AssertionFailedError::class);
        $response->{$method}('missing', false);
    }

    public function testJsonAcceptsEveryJsonRoot(): void
    {
        foreach ([
            ['false', false],
            ['true', true],
            ['42', 42],
            ['"value"', 'value'],
            ['null', null],
            [" \t\n\rnull \t\n\r", null],
            ['[]', []],
            ['{"id":1}', ['id' => 1]],
        ] as [$content, $expected]) {
            $response = TestResponse::fromBaseResponse(new Response($content));
            $this->assertSame($expected, $response->json());
        }
    }

    public function testJsonAcceptsTheMaximumSupportedNestingDepth(): void
    {
        $value = 'leaf';

        for ($index = 1; $index < Json::MAXIMUM_NESTING_DEPTH; ++$index) {
            $value = ['value' => $value];
        }

        $response = TestResponse::fromBaseResponse(new Response(Json::encode(['nested' => $value])));

        $this->assertSame(['nested' => $value], $response->json());
    }

    public function testJsonRejectsOneLevelOverTheMaximumNestingDepth(): void
    {
        $value = 'leaf';

        for ($index = 0; $index < Json::MAXIMUM_NESTING_DEPTH; ++$index) {
            $value = ['value' => $value];
        }

        $response = TestResponse::fromBaseResponse(new Response(
            json_encode(['nested' => $value], JSON_THROW_ON_ERROR, Json::MAXIMUM_NESTING_DEPTH + 1)
        ));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIs('Invalid JSON was returned from the route.');

        $response->json();
    }

    public function testDumpDecodesJsonAsObjectsAndPreservesInvalidBytes(): void
    {
        $dumped = [];
        VarDumper::setHandler(function (mixed $value) use (&$dumped): void {
            $dumped[] = $value;
        });

        try {
            TestResponse::fromBaseResponse(new Response('{"nested":{"value":1}}'))->dump();
            TestResponse::fromBaseResponse(new Response('{invalid'))->dump();
        } finally {
            VarDumper::setHandler(null);
        }

        $this->assertInstanceOf(stdClass::class, $dumped[0]);
        $this->assertInstanceOf(stdClass::class, $dumped[0]->nested);
        $this->assertSame('{invalid', $dumped[1]);
    }

    public function testJsonRejectsNullLikeContentWithInvalidWhitespace(): void
    {
        foreach (["null\0", "\vnull"] as $content) {
            $response = TestResponse::fromBaseResponse(new Response($content));

            try {
                $response->json();
                $this->fail('Invalid JSON was accepted.');
            } catch (AssertionFailedError $exception) {
                $this->assertStringContainsString('Invalid JSON was returned from the route.', $exception->getMessage());
            }
        }
    }

    public function testJsonReportsInvalidJsonForAPlainSymfonyResponse(): void
    {
        $response = TestResponse::fromBaseResponse(new SymfonyResponse('invalid'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIs('Invalid JSON was returned from the route.');

        $response->json();
    }

    public function testJsonPreservesTheStoredResponseException(): void
    {
        $expected = new Exception('route failed');
        $response = TestResponse::fromBaseResponse((new Response('invalid'))->withException($expected));

        try {
            $response->json();
            $this->fail('Invalid JSON was accepted.');
        } catch (Exception $exception) {
            $this->assertSame($expected, $exception);
        }
    }

    public function testJsonAcceptsStreamedScalarContentAndMemoizesIt(): void
    {
        $invocations = 0;
        $response = TestResponse::fromBaseResponse(new StreamedResponse(function () use (&$invocations): void {
            ++$invocations;

            echo 'false';
        }));

        $this->assertFalse($response->json());
        $this->assertFalse($response->json());
        $this->assertSame(1, $invocations);
    }

    public function testAssertionContextPrefersTheLastLoggedThrowable(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('content'));
        $response->exceptions->push(new Exception('logged failure'));

        try {
            $response->assertSee('missing');
            $this->fail('The response assertion did not fail.');
        } catch (AssertionFailedError $exception) {
            $this->assertStringContainsString('The following exception occurred during the last request:', $exception->getMessage());
            $this->assertStringContainsString('logged failure', $exception->getMessage());
        }
    }

    public function testAssertionContextAcceptsLoggedStrings(): void
    {
        $response = TestResponse::fromBaseResponse(new Response('content'));
        $response->exceptions->push('logged string');

        try {
            $response->assertSee('missing');
            $this->fail('The response assertion did not fail.');
        } catch (AssertionFailedError $exception) {
            $this->assertStringContainsString('The following exception occurred during the last request:', $exception->getMessage());
            $this->assertStringContainsString('logged string', $exception->getMessage());
        }
    }

    public function testEmptyLoggedStringFallsThroughToRedirectErrors(): void
    {
        $store = $this->storeWithErrors('redirect failure');
        $redirect = (new RedirectResponse('/'))->setSession($store);
        $response = TestResponse::fromBaseResponse($redirect);
        $response->exceptions->push('');

        try {
            $response->assertSee('missing');
            $this->fail('The response assertion did not fail.');
        } catch (AssertionFailedError $exception) {
            $this->assertStringContainsString('redirect failure', $exception->getMessage());
            $this->assertStringNotContainsString(
                'The following exception occurred during the last request:',
                $exception->getMessage(),
            );
        }
    }

    public function testUnsupportedLoggedContextFallsThroughToRedirectErrors(): void
    {
        $store = $this->storeWithErrors('redirect failure');
        $redirect = (new RedirectResponse('/'))->setSession($store);
        $response = TestResponse::fromBaseResponse($redirect);
        $response->exceptions->push(['unsupported']);

        try {
            $response->assertSee('missing');
            $this->fail('The response assertion did not fail.');
        } catch (AssertionFailedError $exception) {
            $this->assertStringContainsString('redirect failure', $exception->getMessage());
        }
    }

    public function testAssertionContextPrefersLoggedContextOverRedirectAndJsonErrors(): void
    {
        $store = $this->storeWithErrors('redirect failure');
        $redirect = (new RedirectResponse('/'))->setSession($store);
        $redirect->headers->set('Content-Type', 'application/json');
        $redirect->setContent('{"errors":{"field":["json failure"]}}');
        $response = TestResponse::fromBaseResponse($redirect);
        $response->exceptions->push('logged failure');

        try {
            $response->assertSee('missing');
            $this->fail('The response assertion did not fail.');
        } catch (AssertionFailedError $exception) {
            $this->assertStringContainsString('logged failure', $exception->getMessage());
            $this->assertStringNotContainsString('redirect failure', $exception->getMessage());
            $this->assertStringNotContainsString('The following errors occurred during the last request:', $exception->getMessage());
        }
    }

    public function testUnsupportedLoggedContextFallsThroughToJsonErrors(): void
    {
        $response = TestResponse::fromBaseResponse(new Response(
            '{"errors":{"field":["json failure"]}}',
            200,
            ['Content-Type' => 'application/json'],
        ));
        $response->exceptions->push(new Collection(['unsupported']));

        try {
            $response->assertSee('missing');
            $this->fail('The response assertion did not fail.');
        } catch (AssertionFailedError $exception) {
            $this->assertStringContainsString('json failure', $exception->getMessage());
        }
    }

    /**
     * Create a test response whose content is a mocked view.
     */
    private function makeMockResponse(array $content): TestResponse
    {
        $view = Double::for(View::class)->strict();

        foreach ($content as $method => $value) {
            $view->allows($method)->returns($value);
        }

        $baseResponse = tap(new Response, function ($response) use ($view) {
            $response->setContent($view);
        });

        return TestResponse::fromBaseResponse($baseResponse);
    }

    /**
     * Create a session store with validation errors.
     */
    private function storeWithErrors(string $message): Store
    {
        $store = new Store('test-session', new ArraySessionHandler(1));
        $store->put('errors', (new ViewErrorBag)->put('default', new MessageBag([
            'field' => [$message],
        ])));

        return $store;
    }
}

class TestResponseWithSession extends TestResponse
{
    /**
     * Create a test response with an explicit session store.
     */
    public function __construct(
        Response $response,
        protected SessionContract $testSession,
    ) {
        parent::__construct($response);
    }

    /**
     * Get the session store.
     */
    protected function session(): SessionContract
    {
        return $this->testSession;
    }
}

class JsonSerializableMixedResourcesStub implements JsonSerializable
{
    /**
     * Convert the object into something JSON serializable.
     */
    public function jsonSerialize(): array
    {
        return [
            'foo' => 'bar',
            'foobar' => [
                'foobar_foo' => 'foo',
                'foobar_bar' => 'bar',
            ],
            '0' => ['foo'],
            'bars' => [
                ['bar' => 'foo 0', 'foo' => 'bar 0'],
                ['bar' => 'foo 1', 'foo' => 'bar 1'],
                ['bar' => 'foo 2', 'foo' => 'bar 2'],
            ],
            'baz' => [
                ['foo' => 'bar 0', 'bar' => ['foo' => 'bar 0', 'bar' => 'foo 0']],
                ['foo' => 'bar 1', 'bar' => ['foo' => 'bar 1', 'bar' => 'foo 1']],
            ],
            'barfoo' => [
                ['bar' => ['bar' => 'foo 0']],
                ['bar' => ['bar' => 'foo 0', 'foo' => 'foo 0']],
                ['bar' => ['foo' => 'bar 0', 'bar' => 'foo 0', 'rab' => 'rab 0']],
            ],
            'numeric_keys' => [
                2 => ['bar' => 'foo 0', 'foo' => 'bar 0'],
                3 => ['bar' => 'foo 1', 'foo' => 'bar 1'],
                4 => ['bar' => 'foo 2', 'foo' => 'bar 2'],
            ],
        ];
    }
}

class JsonSerializableSingleResourceStub implements JsonSerializable
{
    /**
     * Convert the object into something JSON serializable.
     */
    public function jsonSerialize(): array
    {
        return [
            ['foo' => 'foo 0', 'bar' => 'bar 0', 'foobar' => 'foobar 0', 'meta' => []],
            ['foo' => 'foo 1', 'bar' => 'bar 1', 'foobar' => 'foobar 1', 'meta' => null],
            ['foo' => 'foo 2', 'bar' => 'bar 2', 'foobar' => 'foobar 2', 'meta' => []],
            ['foo' => 'foo 3', 'bar' => 'bar 3', 'foobar' => 'foobar 3', 'meta' => null],
        ];
    }
}

class JsonSerializableSingleResourceWithIntegersStub implements JsonSerializable
{
    /**
     * Convert the object into something JSON serializable.
     */
    public function jsonSerialize(): array
    {
        return [
            ['id' => 10, 'foo' => 'bar'],
            ['id' => 20, 'foo' => 'bar'],
            ['id' => 30, 'foo' => 'bar'],
        ];
    }
}

class JsonSerializableSingleResourceWithUnicodeStub implements JsonSerializable
{
    /**
     * Convert the object into something JSON serializable.
     */
    public function jsonSerialize(): array
    {
        return [
            ['id' => 10, 'foo' => 'bar'],
            ['id' => 20, 'foo' => 'Привет'],
            ['id' => 30, 'foo' => 'Мир'],
        ];
    }
}

class TestModel extends Model
{
    protected array $guarded = [];
}

class AnotherTestModel extends Model
{
    protected array $guarded = [];
}

enum TestStatus: string
{
    case Booked = 'booked';
}
