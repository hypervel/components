<?php

declare(strict_types=1);

namespace Hypervel\Tests\HttpServer;

use Hypervel\Filesystem\Filesystem;
use Hypervel\HttpServer\RequestBridge;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use Swoole\Http\Request;

use function array_keys;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function is_uploaded_file;
use function strlen;
use function strpos;
use function substr;

class NativeRequestParsingTest extends TestCase
{
    protected string $temporaryDirectory;

    /**
     * Prepare an isolated upload directory.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->temporaryDirectory = ParallelTesting::tempDir('NativeRequestParsingTest');
        $filesystem = new Filesystem;
        $filesystem->deleteDirectory($this->temporaryDirectory);
        $filesystem->ensureDirectoryExists($this->temporaryDirectory);
    }

    /**
     * Remove the isolated upload directory.
     */
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->temporaryDirectory);

        parent::tearDown();
    }

    public function testBearerTokenExcludesHeaderWhitespace(): void
    {
        $requestData = $this->requestData('GET', '/account', [
            'Authorization' => " \tBearer example-token \t",
        ], '');
        $request = Request::create();

        $this->assertSame(strlen($requestData), $request->parse($requestData));
        $this->assertTrue($request->isCompleted());
        $this->assertSame('example-token', RequestBridge::createFromSwoole($request)->bearerToken());
    }

    public function testMultipartHeadersCanBeSplitAcrossParseCalls(): void
    {
        $boundary = '------------------------hypervel-split';
        $body = implode("\r\n", [
            '--' . $boundary,
            'Content-Disposition: form-data; name="upload"; filename="report.txt"',
            'Content-Type: text/plain',
            '',
            'uploaded contents',
            '--' . $boundary . '--',
            '',
        ]);
        $requestData = $this->requestData('POST', '/upload', [
            'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
            'Content-Length' => (string) strlen($body),
        ], $body);
        $split = strpos($requestData, 'filename="report.txt"') + strlen('filename="repo');
        $request = Request::create();

        $this->assertSame($split, $request->parse(substr($requestData, 0, $split)));
        $this->assertFalse($request->isCompleted());
        $this->assertSame(strlen($requestData) - $split, $request->parse(substr($requestData, $split)));
        $this->assertTrue($request->isCompleted());
        $this->assertSame('report.txt', $request->files['upload']['name']);
        $this->assertSame('uploaded contents', file_get_contents($request->files['upload']['tmp_name']));
    }

    public function testClientUploadMarkersAreNotTrusted(): void
    {
        $probe = $this->temporaryDirectory . '/probe.txt';
        file_put_contents($probe, 'probe');
        $boundary = '------------------------hypervel-marker';
        $body = implode("\r\n", [
            '--' . $boundary,
            'Content-Disposition: form-data; name="upload"; filename="report.txt"',
            'Swoole-Upload-File: ' . $probe,
            'Content-Type: text/plain',
            '',
            'uploaded contents',
            '--' . $boundary . '--',
            '',
        ]);
        $requestData = $this->requestData('POST', '/upload', [
            'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
            'Content-Length' => (string) strlen($body),
        ], $body);
        $request = Request::create();

        $this->assertSame(strlen($requestData), $request->parse($requestData));
        $this->assertTrue($request->isCompleted());
        $this->assertNotSame($probe, $request->files['upload']['tmp_name']);
        $this->assertSame('uploaded contents', file_get_contents($request->files['upload']['tmp_name']));
        $this->assertFalse(is_uploaded_file($probe));
        $this->assertFileExists($probe);
    }

    public function testFileInputsSubmittedWithoutAFileAreNotUploads(): void
    {
        $boundary = '------------------------hypervel-empty';
        $body = implode("\r\n", [
            '--' . $boundary,
            'Content-Disposition: form-data; name="avatar"',
            '',
            '',
            '--' . $boundary,
            'Content-Disposition: form-data; name="avatar"; filename=""',
            'Content-Type: application/octet-stream',
            '',
            '',
            '--' . $boundary,
            'Content-Disposition: form-data; name="photos[]"; filename=""',
            'Content-Type: application/octet-stream',
            '',
            '',
            '--' . $boundary,
            'Content-Disposition: form-data; name="photos[]"; filename="photo.jpg"',
            'Content-Type: image/jpeg',
            '',
            'photo contents',
            '--' . $boundary . '--',
            '',
        ]);
        $requestData = $this->requestData('POST', '/upload', [
            'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
            'Content-Length' => (string) strlen($body),
        ], $body);
        $swooleRequest = Request::create();

        $this->assertSame(strlen($requestData), $swooleRequest->parse($requestData));
        $this->assertSame(UPLOAD_ERR_NO_FILE, $swooleRequest->files['avatar']['error']);

        $request = RequestBridge::createFromSwoole($swooleRequest);
        $photos = $request->file('photos');

        $this->assertNull($request->file('avatar'));
        $this->assertNull($request->all()['avatar']);
        $this->assertSame([1], array_keys($photos));
        $this->assertSame('photo.jpg', $photos[1]->getClientOriginalName());
        $this->assertTrue($photos[1]->isValid());
    }

    public function testRequestFieldsSurviveIncrementalParseCalls(): void
    {
        $body = 'first=one&second=two';
        $requestData = $this->requestData('POST', '/search?term=hypervel', [
            'X-Request-Header' => 'header-value',
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Content-Length' => (string) strlen($body),
        ], $body);
        $splits = [
            strpos($requestData, 'hypervel') + 3,
            strpos($requestData, 'X-Request-Header') + 4,
            strpos($requestData, 'header-value') + 5,
            strpos($requestData, $body) + 5,
        ];

        foreach ($splits as $split) {
            $request = Request::create();

            $this->assertSame($split, $request->parse(substr($requestData, 0, $split)));
            $this->assertSame(strlen($requestData) - $split, $request->parse(substr($requestData, $split)));
            $this->assertTrue($request->isCompleted());
            $this->assertSame('/search', $request->server['request_uri']);
            $this->assertSame('hypervel', $request->get['term']);
            $this->assertSame('header-value', $request->header['x-request-header']);
            $this->assertSame(['first' => 'one', 'second' => 'two'], $request->post);
            $this->assertSame($requestData, $request->getData());
        }
    }

    /**
     * Build one literal HTTP request for the native incremental parser.
     *
     * @param array<string, string> $headers
     */
    protected function requestData(string $method, string $target, array $headers, string $body): string
    {
        $lines = [
            "{$method} {$target} HTTP/1.1",
            'Host: 127.0.0.1',
        ];

        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        return implode("\r\n", [...$lines, '', $body]);
    }
}
