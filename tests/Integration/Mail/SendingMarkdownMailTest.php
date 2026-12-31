<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Mail;

use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Mail\Mailable;
use Hypervel\Mail\Mailables\Content;
use Hypervel\Mail\Mailables\Envelope;
use Hypervel\Mail\Markdown;
use Hypervel\Support\Facades\Mail;
use Hypervel\Testbench\TestCase;
use Hypervel\View\Component;
use Hypervel\View\RawTemplate;
use Symfony\Component\Mime\Email;

use function html_entity_decode;
use function pathinfo;
use function preg_match;
use function quoted_printable_decode;
use function trim;

class SendingMarkdownMailTest extends TestCase
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('config')->set('mail', [
            'default' => 'array',
            'from' => ['address' => 'hello@hypervel.org', 'name' => 'Hypervel'],
            'mailers' => [
                'array' => ['transport' => 'array'],
            ],
        ]);

        $app->make('view')->addNamespace('mail', __DIR__ . '/Fixtures')
            ->addLocation(__DIR__ . '/Fixtures');
    }

    public function testInlineComponentsRenderInFreshMailFactoriesAfterAnExternalClear(): void
    {
        $this->app->make('blade.compiler')->component('mail-greeting', MailGreeting::class);
        $markdown = $this->app->make(Markdown::class);

        $this->assertSame('Hi Jo', trim((string) $markdown->renderText('inline-component', ['name' => 'Jo'])));
        (new Filesystem)->cleanDirectory(config('view.compiled'));
        $this->assertSame('Hi Sam', trim((string) $markdown->renderText('inline-component', ['name' => 'Sam'])));
    }

    public function testMailIsSent(): void
    {
        $mailable = new MarkdownBasicMailable;

        $mailable
            ->assertHasSubject('My basic title')
            ->assertSeeInText('My basic content')
            ->assertSeeInHtml('My basic content');
    }

    public function testMarkdownMailRendersWithANullApplicationUrl(): void
    {
        config([
            'app.name' => 'Example App',
            'app.url' => null,
        ]);

        Mail::to('test@mail.com')->send(new MarkdownMessageLayoutMailable);

        /** @var Email $email */
        $email = $this->app->make('mailer')->getSymfonyTransport()->messages()[0]->getOriginalMessage();
        $html = $email->getHtmlBody();
        $text = $email->getTextBody();

        $this->assertIsString($html);
        $this->assertIsString($text);
        $this->assertStringContainsString('My basic content', $html);
        $this->assertStringContainsString('My basic content', $text);
        $this->assertStringContainsString('Example App', $html);
        $this->assertStringContainsString('Example App', $text);
        $this->assertStringContainsString('<a href=""', $html);
        $this->assertMatchesRegularExpression('/Example App:\s*(?:\r?\n|$)/', $text);
    }

    public function testMarkdownLayoutRendersHeadSlotLocaleAndStyles(): void
    {
        $html = (new Mailable)->markdown('layout-with-head')->locale('pt_BR')->render();

        $this->assertStringContainsString('lang="pt-BR"', $html);
        $this->assertMatchesRegularExpression(
            '~<head>.*<meta name="custom-head" content="present"\s*/?>.*</head>~s',
            $html
        );
        $this->assertMatchesRegularExpression('~<h3[^>]*style="[^"]*text-align: start;~', $html);
        $this->assertMatchesRegularExpression('~<p[^>]*style="[^"]*text-align: start;~', $html);
    }

    public function testMailMayHaveSpecificTextView(): void
    {
        $mailable = new MarkdownBasicMailableWithTextView;

        $mailable
            ->assertHasSubject('My basic title')
            ->assertSeeInHtml('My basic content')
            ->assertSeeInText('My basic text view')
            ->assertDontSeeInText('My basic content');
    }

    public function testEmbed(): void
    {
        Mail::to('test@mail.com')->send($mailable = new MarkdownEmbedMailable);

        $mailable->assertSeeInHtml('Embed content: cid:');
        $mailable->assertSeeInText('Embed content: ');
        $mailable->assertDontSeeInText('Embed content: cid:');

        /** @var Email $email */
        $email = $this->app->make('mailer')->getSymfonyTransport()->messages()[0]->getOriginalMessage();

        // The longer HTML filename may be folded or encoded in MIME headers.
        $this->assertSame(1, preg_match('/Embed file: ([^\s<]+)/', $email->getHtmlBody(), $filename));
        $this->assertSame(1, preg_match('/Embed content: cid:([^\s<]+)/', $email->getHtmlBody(), $contentId));
        $this->assertSame(1, preg_match('/Embed file: ([^\s<]+)/', $email->getTextBody(), $textFilename));
        $this->assertCount(1, $attachments = $email->getAttachments());
        $attachment = $attachments[0];

        $this->assertSame($filename[1], $attachment->getFilename());
        $this->assertSame($contentId[1], $attachment->getContentId());
        $this->assertSame('inline', $attachment->getDisposition());
        $this->assertSame('application', $attachment->getMediaType());
        $this->assertSame('x-php', $attachment->getMediaSubtype());
        $this->assertSame('base64', $attachment->getPreparedHeaders()->get('Content-Transfer-Encoding')->getBodyAsString());
        $this->assertStringStartsWith(pathinfo($textFilename[1], PATHINFO_FILENAME) . '_', $filename[1]);

        $raw = $email->toString();
        $this->assertStringContainsString('Content-Type: application/x-php;', $raw);
        $this->assertStringContainsString(pathinfo($textFilename[1], PATHINFO_FILENAME), $raw);
        $this->assertStringContainsString("Content-ID: <{$contentId[1]}>", $raw);
    }

    public function testEmbedData(): void
    {
        Mail::to('test@mail.com')->send($mailable = new MarkdownEmbedDataMailable);

        $mailable->assertSeeInText('Embed data content: ');
        $mailable->assertSeeInHtml('Embed data content: cid:');

        $email = $this->app->make('mailer')->getSymfonyTransport()->messages()[0]->getOriginalMessage()->toString();

        $this->assertStringContainsString(<<<EOT
        Content-Type: image/png; name=foo.jpg\r
        Content-Transfer-Encoding: base64\r
        Content-Disposition: inline; name=foo.jpg; filename=foo.jpg\r
        EOT, $email);
    }

    public function testEmbedMultilineImage(): void
    {
        Mail::to('test@mail.com')->send($mailable = new MarkdownEmbedMultilineMailable);

        $html = html_entity_decode($mailable->render());

        $this->assertStringContainsString('Embed multiline content: <img', $html);
        $this->assertStringContainsString('alt="multiline image"', $html);
        $this->assertStringContainsString('src="data:image/png;base64,', $html);
        $this->assertStringNotContainsString('src="cid:', $html);
    }

    public function testEmbeddedImagesAreInlinedWhenRenderingMailable(): void
    {
        $html = $this->app->make('mailer')->render('embed-image', [
            'image' => __DIR__ . '/Fixtures/empty_image.jpg',
        ]);

        $this->assertStringContainsString('src="data:image/jpeg;base64,', $html);
        $this->assertStringNotContainsString('src="cid:', $html);
    }

    public function testMessageAsPublicPropertyMayBeDefinedAsViewData(): void
    {
        Mail::to('test@mail.com')->send($mailable = new MarkdownMessageAsPublicPropertyMailable);

        $mailable
            ->assertSeeInText('My message is: My message.')
            ->assertSeeInHtml('My message is: My message.');

        $email = $this->app->make('mailer')->getSymfonyTransport()->messages()[0]->getOriginalMessage()->toString();

        $this->assertStringContainsString('My message is: My message.', $email);
    }

    public function testMessageAsWithNamedParameterMayBeDefinedAsViewData(): void
    {
        Mail::to('test@mail.com')->send($mailable = new MarkdownMessageAsWithNamedParameterMailable);

        $mailable
            ->assertSeeInText('My message is: My message.')
            ->assertSeeInHtml('My message is: My message.');

        $email = $this->app->make('mailer')->getSymfonyTransport()->messages()[0]->getOriginalMessage()->toString();

        $this->assertStringContainsString('My message is: My message.', $email);
    }

    public function testTheme(): void
    {
        Mail::to('test@mail.com')->send(new MarkdownBasicMailable);
        $this->assertSame('default', $this->app->make(Markdown::class)->getTheme());

        Mail::to('test@mail.com')->send(new MarkdownBasicMailableWithTheme);
        $this->assertSame('default', $this->app->make(Markdown::class)->getTheme());

        Mail::to('test@mail.com')->send(new MarkdownBasicMailable);
        $this->assertSame('default', $this->app->make(Markdown::class)->getTheme());
    }

    public function testEmbeddedImageContentIdConsistencyAcrossMailerFailoverClones(): void
    {
        Mail::to('test@mail.com')->send(new MarkdownEmbedImageMailable);

        /** @var Email $originalEmail */
        $originalEmail = $this->app->make('mailer')->getSymfonyTransport()->messages()[0]->getOriginalMessage();
        $expectedContentId = $originalEmail->getAttachments()[0]->getContentId();

        // Simulate failover mailer scenario where email is cloned for retry.
        $firstClonedEmail = quoted_printable_decode((clone $originalEmail)->toString());
        [$htmlCid, $attachmentContentId] = $this->extractContentIdsFromEmail($firstClonedEmail);

        $this->assertEquals($htmlCid, $attachmentContentId, 'HTML img src CID should match attachment Content-ID header');
        $this->assertEquals($expectedContentId, $htmlCid, 'Cloned email CID should match original attachment CID');

        // Verify consistency is maintained across multiple clone operations.
        $secondClonedEmail = quoted_printable_decode((clone $originalEmail)->toString());
        [$htmlCid, $attachmentContentId] = $this->extractContentIdsFromEmail($secondClonedEmail);

        $this->assertEquals($htmlCid, $attachmentContentId, 'HTML img src CID should match attachment Content-ID header on subsequent clone');
        $this->assertEquals($expectedContentId, $htmlCid, 'Multiple clones should preserve original CID');
    }

    /**
     * Extract Content IDs from email for embedded image validation.
     *
     * @return array{0: null|string, 1: null|string}
     */
    private function extractContentIdsFromEmail(string $rawEmail): array
    {
        preg_match('/<img[^>]+src="cid:([^"]+)"/', $rawEmail, $htmlMatches);
        $htmlImageCid = $htmlMatches[1] ?? null;

        preg_match('/Content-ID:\s*<([^>]+)>/', $rawEmail, $headerMatches);
        $attachmentContentId = $headerMatches[1] ?? null;

        return [$htmlImageCid, $attachmentContentId];
    }
}

class MailGreeting extends Component
{
    public function __construct(public readonly string $name)
    {
    }

    public function render(): RawTemplate
    {
        return new RawTemplate('Hi {{ $name }}');
    }
}

class MarkdownBasicMailable extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'My basic title',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'basic',
        );
    }
}

class MarkdownMessageLayoutMailable extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'My message title',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'message-layout',
        );
    }
}

class MarkdownBasicMailableWithTheme extends Mailable
{
    public ?string $theme = 'taylor';

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'My basic title',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'basic',
        );
    }
}

class MarkdownBasicMailableWithTextView extends Mailable
{
    public ?string $textView = 'text';

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'My basic title',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'basic',
        );
    }
}

class MarkdownEmbedMailable extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'My basic title',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'embed',
        );
    }
}

class MarkdownEmbedMultilineMailable extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'My basic title',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'embed-multiline',
        );
    }
}

class MarkdownEmbedDataMailable extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'My basic title',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'embed-data',
        );
    }
}

class MarkdownEmbedImageMailable extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'My basic title',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'embed-image',
            with: [
                'image' => __DIR__ . DIRECTORY_SEPARATOR . 'Fixtures' . DIRECTORY_SEPARATOR . 'empty_image.jpg',
            ]
        );
    }
}

class MarkdownMessageAsPublicPropertyMailable extends Mailable
{
    public string $message = 'My message';

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'My basic title',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'message',
        );
    }
}

class MarkdownMessageAsWithNamedParameterMailable extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'My basic title',
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'message',
            with: [
                'message' => 'My message',
            ]
        );
    }
}
