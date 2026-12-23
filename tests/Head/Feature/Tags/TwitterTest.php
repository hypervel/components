<?php

declare(strict_types=1);

namespace Hypervel\Tests\Head\Feature\Tags;

use Hypervel\Head\Enums\TwitterCard;
use Hypervel\Head\Facades\Head;
use Hypervel\Head\HeadBuilder;
use Hypervel\Tests\Head\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class TwitterTest extends TestCase
{
    public function testRendersTwitterImageTags(): void
    {
        Head::twitter(card: TwitterCard::SummaryWithLargeImage, image: 'https://example.com/twitter.jpg')
            ->twitterImage('https://example.com/twitter-alt.jpg', alt: 'Twitter alt');

        $html = Head::toHtml();
        $this->assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $html);
        $this->assertStringContainsString('<meta name="twitter:image" content="https://example.com/twitter-alt.jpg">', $html);
        $this->assertStringContainsString('<meta name="twitter:image:alt" content="Twitter alt">', $html);
    }

    public function testDoesNotRenderTwitterFallbackTagsByDefault(): void
    {
        Head::title('Gallery')
            ->description('Gallery description.')
            ->ogImage('https://example.com/gallery.jpg', alt: 'Gallery image');

        $html = Head::toHtml();
        $this->assertStringNotContainsString('name="twitter:title"', $html);
        $this->assertStringNotContainsString('name="twitter:description"', $html);
        $this->assertStringNotContainsString('name="twitter:image"', $html);

        $this->assertSame([], Head::toArray()['twitter']);
    }

    public function testFallsBackFromDocumentTagsToTwitterTagsWhenConfigured(): void
    {
        Head::defaults(fn (HeadBuilder $head): HeadBuilder => $head->twitter());

        Head::title('Gallery')
            ->description('Gallery description.')
            ->ogImage('https://example.com/gallery.jpg', alt: 'Gallery image');

        $html = Head::toHtml();
        $this->assertStringContainsString('<meta name="twitter:title" content="Gallery">', $html);
        $this->assertStringContainsString('<meta name="twitter:description" content="Gallery description.">', $html);
        $this->assertStringContainsString('<meta name="twitter:image" content="https://example.com/gallery.jpg">', $html);
        $this->assertStringContainsString('<meta name="twitter:image:alt" content="Gallery image">', $html);

        $this->assertSame([
            'url' => 'https://example.com/gallery.jpg',
            'alt' => 'Gallery image',
        ], Head::toArray()['twitter']['image']);
    }

    public function testPrefersExplicitTwitterImageTagsOverOpenGraphImageTags(): void
    {
        Head::ogImage('https://example.com/gallery.jpg', alt: 'Gallery image')
            ->twitterImage('https://example.com/twitter.jpg', alt: 'Twitter image');

        $html = Head::toHtml();
        $this->assertStringContainsString('<meta name="twitter:image" content="https://example.com/twitter.jpg">', $html);
        $this->assertStringContainsString('<meta name="twitter:image:alt" content="Twitter image">', $html);
        $this->assertStringNotContainsString('<meta name="twitter:image" content="https://example.com/gallery.jpg">', $html);

        $this->assertSame([
            'url' => 'https://example.com/twitter.jpg',
            'alt' => 'Twitter image',
        ], Head::toArray()['twitter']['image']);
    }

    public function testRendersTwitterPlayerCardTags(): void
    {
        Head::twitterPlayer(
            url: 'https://example.com/embed/video-123',
            width: 1280,
            height: 720,
            stream: 'https://example.com/videos/stream.mp4',
        );

        $html = Head::toHtml();
        $this->assertStringContainsString('<meta name="twitter:card" content="player">', $html);
        $this->assertStringContainsString('<meta name="twitter:player" content="https://example.com/embed/video-123">', $html);
        $this->assertStringContainsString('<meta name="twitter:player:width" content="1280">', $html);
        $this->assertStringContainsString('<meta name="twitter:player:height" content="720">', $html);
        $this->assertStringContainsString('<meta name="twitter:player:stream" content="https://example.com/videos/stream.mp4">', $html);

        $this->assertSame([
            'card' => 'player',
            'player' => [
                'url' => 'https://example.com/embed/video-123',
                'width' => 1280,
                'height' => 720,
                'stream' => 'https://example.com/videos/stream.mp4',
            ],
        ], Head::toArray()['twitter']);
    }

    public function testReplacesTheWholeTwitterPlayerWhenSetAgain(): void
    {
        Head::twitterPlayer('https://example.com/embed/1', 1280, 720, 'https://example.com/videos/1.mp4');
        Head::twitterPlayer('https://example.com/embed/2', 640, 360);

        $html = Head::toHtml();
        $this->assertStringContainsString('<meta name="twitter:player" content="https://example.com/embed/2">', $html);
        $this->assertStringNotContainsString('twitter:player:stream', $html);

        $this->assertSame([
            'url' => 'https://example.com/embed/2',
            'width' => 640,
            'height' => 360,
        ], Head::toArray()['twitter']['player']);
    }

    public function testSwitchesAnExistingTwitterCardToPlayerWhenAPlayerIsSet(): void
    {
        Head::twitter(card: TwitterCard::SummaryWithLargeImage);
        Head::twitterPlayer('https://example.com/embed/1', 1280, 720);

        $this->assertSame('player', Head::toArray()['twitter']['card']);
    }

    public function testAllowsTheTwitterCardToBeOverriddenAfterSettingAPlayer(): void
    {
        Head::twitterPlayer('https://example.com/embed/1', 1280, 720);
        Head::twitter(card: TwitterCard::Summary);

        $this->assertSame('summary', Head::toArray()['twitter']['card']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testPreservesZeroInExplicitAndInferredProperties(bool $explicit): void
    {
        if ($explicit) {
            Head::twitter(title: '0', description: '0');
        } else {
            Head::title('0')->description('0')->twitter();
        }

        $html = Head::toHtml();
        $this->assertStringContainsString('<meta name="twitter:title" content="0">', $html);
        $this->assertStringContainsString('<meta name="twitter:description" content="0">', $html);
        $this->assertSame(['title' => '0', 'description' => '0'], Head::toArray()['twitter']);
    }
}
