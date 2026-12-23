<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Mail;

use DOMDocument;
use DOMXPath;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Mail\Mailable;
use Hypervel\Mail\Mailables\Content;
use Hypervel\Mail\Mailables\Envelope;
use Hypervel\Notifications\Messages\MailMessage;
use Hypervel\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

abstract class MailableTestCase extends TestCase
{
    protected function defineEnvironment(ApplicationContract $app): void
    {
        $app->make('view')->addLocation(__DIR__ . '/Fixtures');
    }

    #[DataProvider('markdownEncodedDataProvider')]
    public function testItCanAssertMarkdownEncodedString(string $given, string $expected): void
    {
        $mailable = new class($given) extends Mailable {
            public function __construct(public string $message)
            {
            }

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
        };

        $mailable->assertSeeInHtml($expected, false);
    }

    public static function markdownEncodedDataProvider(): iterable
    {
        yield ['[Hypervel](https://hypervel.org)', 'My message is: [Hypervel](https://hypervel.org)'];

        yield [
            '![Welcome to Hypervel](https://hypervel.org/assets/img/welcome/background.svg)',
            'My message is: ![Welcome to Hypervel](https://hypervel.org/assets/img/welcome/background.svg)',
        ];

        yield [
            'Visit https://hypervel.org/docs to browse the documentation',
            'My message is: Visit https://hypervel.org/docs to browse the documentation',
        ];

        yield [
            'Visit <https://hypervel.org/docs> to browse the documentation',
            'My message is: Visit &lt;https://hypervel.org/docs&gt; to browse the documentation',
        ];

        yield [
            'Visit <span>https://hypervel.org/docs</span> to browse the documentation',
            'My message is: Visit &lt;span&gt;https://hypervel.org/docs&lt;/span&gt; to browse the documentation',
        ];
    }

    #[DataProvider('htmlActionTextDataProvider')]
    public function testNotificationActionTextIsEscapedInSubcopy(string $actionText): void
    {
        $html = (string) (new MailMessage)
            ->line('You have been invited to a team.')
            ->action($actionText, 'https://hypervel.org/accept')
            ->render();

        $xpath = $this->xpathFor($html);

        $this->assertSame(0, $xpath->query('//*[@onerror]')->length);
        $this->assertSame(0, $xpath->query('//img[contains(@src, "evil.example")]')->length);
        $this->assertSame(0, $xpath->query('//a[contains(@href, "evil.example")]')->length);

        $this->assertStringContainsString(
            'If you\'re having trouble clicking the "' . $actionText . '" button',
            $xpath->query('//table[contains(@class, "subcopy")]')->item(0)->textContent
        );
    }

    public static function htmlActionTextDataProvider(): iterable
    {
        yield 'event handler' => ['<img src=x onerror=alert(1)>'];
        yield 'html image' => ['<img src="https://evil.example/t.gif">'];
        yield 'html link' => ['<a href="https://evil.example">Sign in</a>'];
        yield 'html block' => ['<table><tr><td>Payment received. <a href="https://evil.example/login">Update billing</a></td></tr></table>'];
        yield 'ampersand' => ['Tom & Jerry'];
    }

    /**
     * Parse the given HTML for XPath queries.
     */
    protected function xpathFor(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR);

        return new DOMXPath($document);
    }
}
