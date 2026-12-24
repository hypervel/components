<?php

declare(strict_types=1);

namespace Hypervel\Head\Concerns;

use BackedEnum;
use Hypervel\Contracts\Pagination\CursorPaginator;
use Hypervel\Contracts\Pagination\Paginator;
use Hypervel\Head\Enums\ImageType;
use Hypervel\Head\Enums\Media;
use Hypervel\Head\Enums\OgType;
use Hypervel\Head\Enums\RobotsRule;
use Hypervel\Head\Enums\TwitterCard;
use Hypervel\Head\HeadData;
use Hypervel\Head\Schema\SchemaFactory;
use Hypervel\Head\Schema\SchemaObject;
use Hypervel\Head\Tags\AlternateLinks;
use Hypervel\Head\Tags\Canonical;
use Hypervel\Head\Tags\Description;
use Hypervel\Head\Tags\FeedLinks;
use Hypervel\Head\Tags\GenericLinks;
use Hypervel\Head\Tags\MetaTags;
use Hypervel\Head\Tags\OpenGraph;
use Hypervel\Head\Tags\PaginationLinks;
use Hypervel\Head\Tags\PerformanceLinks;
use Hypervel\Head\Tags\Robots;
use Hypervel\Head\Tags\Schemas;
use Hypervel\Head\Tags\Title;
use Hypervel\Head\Tags\Twitter;

use function array_filter;
use function is_callable;
use function is_null;

trait BuildsHead
{
    /**
     * Get the head data instance the fluent methods should write to.
     */
    abstract protected function headData(): HeadData;

    /**
     * Get the schema factory used to resolve schema callbacks.
     */
    abstract protected function schemaFactory(): SchemaFactory;

    /**
     * Use $exact to render the title without inherited prefix or suffix.
     */
    public function title(string $title, ?string $prefix = null, ?string $suffix = null, ?bool $exact = null): static
    {
        $this->headData()->overlayBuilder(Title::make($title, prefix: $prefix, suffix: $suffix, exact: $exact));

        return $this;
    }

    /**
     * Set the page description.
     */
    public function description(string $description): static
    {
        $this->headData()->overlayBuilder(Description::make($description));

        return $this;
    }

    /**
     * Set the theme color for the given media.
     */
    public function themeColor(string $color, Media|string|null $media = null): static
    {
        return $this->meta('theme-color', $color, media: $media);
    }

    /**
     * Set the application name.
     */
    public function applicationName(string $name): static
    {
        return $this->meta('application-name', $name);
    }

    /**
     * Set the supported color schemes.
     */
    public function colorScheme(string $scheme): static
    {
        return $this->meta('color-scheme', $scheme);
    }

    /**
     * Set the referrer policy.
     */
    public function referrer(string $policy): static
    {
        return $this->meta('referrer', $policy);
    }

    /**
     * Set the viewport metadata.
     */
    public function viewport(string $content): static
    {
        return $this->meta('viewport', $content);
    }

    /**
     * Set the Apple web app title.
     */
    public function appleWebAppTitle(string $title): static
    {
        return $this->meta('apple-mobile-web-app-title', $title);
    }

    /**
     * Set whether the page supports web app mode.
     */
    public function webAppCapable(bool $capable = true): static
    {
        return $this->meta('mobile-web-app-capable', $capable ? 'yes' : 'no');
    }

    /**
     * Set the Apple web app status bar style.
     */
    public function appleWebAppStatusBarStyle(string $style): static
    {
        return $this->meta('apple-mobile-web-app-status-bar-style', $style);
    }

    /**
     * Set the canonical URL and its normalization options.
     */
    public function canonical(?string $url = null, ?bool $forceHttps = null, ?bool $trailingSlash = null): static
    {
        $this->headData()->overlayBuilder(Canonical::make($url, forceHttps: $forceHttps, trailingSlash: $trailingSlash));

        return $this;
    }

    /**
     * Set the robots directives.
     *
     * @param array<int, RobotsRule|string>|RobotsRule|string $directives
     */
    public function robots(string|RobotsRule|array $directives): static
    {
        $this->headData()->overlayBuilder(Robots::make($directives));

        return $this;
    }

    /**
     * Add a robots meta tag with the "all" directive, allowing search engines to index the page.
     */
    public function searchableByRobots(): static
    {
        return $this->robots(RobotsRule::All);
    }

    /**
     * Add a robots meta tag with the "none" directive, preventing search engines from indexing the page.
     */
    public function hiddenFromRobots(): static
    {
        return $this->robots(RobotsRule::None);
    }

    /**
     * Set Open Graph metadata.
     */
    public function og(
        OgType|string|null $type = null,
        ?string $title = null,
        ?string $description = null,
        ?string $url = null,
        ?string $image = null,
        ?string $video = null,
        ?string $audio = null,
        ?string $siteName = null,
        ?string $locale = null,
        ?string $determiner = null,
    ): static {
        $this->headData()->overlayBuilder(OpenGraph::make(
            type: $type,
            title: $title,
            description: $description,
            url: $url,
            image: $image,
            video: $video,
            audio: $audio,
            siteName: $siteName,
            locale: $locale,
            determiner: $determiner,
        ));

        return $this;
    }

    /**
     * Add an Open Graph image.
     */
    public function ogImage(
        string $url,
        ?string $alt = null,
        ?int $width = null,
        ?int $height = null,
        ImageType|string|null $type = null,
        ?string $secureUrl = null,
    ): static {
        $this->headData()->builder(OpenGraph::class)->image($url, alt: $alt, width: $width, height: $height, type: $type, secureUrl: $secureUrl);

        return $this;
    }

    /**
     * Add an Open Graph video.
     */
    public function ogVideo(
        string $url,
        ?string $alt = null,
        ?int $width = null,
        ?int $height = null,
        ?string $type = null,
        ?string $secureUrl = null,
    ): static {
        $this->headData()->builder(OpenGraph::class)->video($url, alt: $alt, width: $width, height: $height, type: $type, secureUrl: $secureUrl);

        return $this;
    }

    /**
     * Add Open Graph audio.
     */
    public function ogAudio(string $url, ?string $type = null, ?string $secureUrl = null): static
    {
        $this->headData()->builder(OpenGraph::class)->audio($url, type: $type, secureUrl: $secureUrl);

        return $this;
    }

    /**
     * Set Twitter card metadata.
     */
    public function twitter(
        TwitterCard|string|null $card = null,
        ?string $site = null,
        ?string $creator = null,
        ?string $title = null,
        ?string $description = null,
        ?string $image = null,
    ): static {
        $this->headData()->overlayBuilder(Twitter::make(
            card: $card,
            site: $site,
            creator: $creator,
            title: $title,
            description: $description,
            image: $image,
        ));

        return $this;
    }

    /**
     * Set the Twitter card image.
     */
    public function twitterImage(string $url, ?string $alt = null): static
    {
        $this->headData()->builder(Twitter::class)->image($url, alt: $alt);

        return $this;
    }

    /**
     * Set the Twitter card player.
     */
    public function twitterPlayer(
        string $url,
        int $width,
        int $height,
        ?string $stream = null,
    ): static {
        $this->headData()->builder(Twitter::class)->player($url, $width, $height, $stream);

        return $this;
    }

    /**
     * Add a resource preload hint.
     */
    public function preload(string $href, ?string $as = null, bool|string|null $crossorigin = null, ImageType|string|null $type = null, Media|string|null $media = null): static
    {
        $this->headData()->builder(PerformanceLinks::class)->preload($href, as: $as, crossorigin: $crossorigin, type: $type, media: $media);

        return $this;
    }

    /**
     * Add an asset preload hint.
     */
    public function preloadAsset(string $path, ?string $as = null, bool|string|null $crossorigin = null, ImageType|string|null $type = null, Media|string|null $media = null): static
    {
        $this->headData()->builder(PerformanceLinks::class)->preloadAsset($path, as: $as, crossorigin: $crossorigin, type: $type, media: $media);

        return $this;
    }

    /**
     * Add a resource prefetch hint.
     */
    public function prefetch(string $href, ?string $as = null): static
    {
        $this->headData()->builder(PerformanceLinks::class)->prefetch($href, as: $as);

        return $this;
    }

    /**
     * Add an asset prefetch hint.
     */
    public function prefetchAsset(string $path, ?string $as = null): static
    {
        $this->headData()->builder(PerformanceLinks::class)->prefetchAsset($path, as: $as);

        return $this;
    }

    /**
     * Add a connection hint for an origin.
     */
    public function preconnect(string $href, bool|string|null $crossorigin = null): static
    {
        $this->headData()->builder(PerformanceLinks::class)->preconnect($href, crossorigin: $crossorigin);

        return $this;
    }

    /**
     * Add a DNS prefetch hint.
     */
    public function dnsPrefetch(string $href): static
    {
        $this->headData()->builder(PerformanceLinks::class)->dnsPrefetch($href);

        return $this;
    }

    /**
     * Add rel=prev/next links from a paginator instance.
     *
     * @param CursorPaginator<int, mixed>|Paginator<int, mixed> $paginator
     */
    public function paginate(Paginator|CursorPaginator $paginator): static
    {
        $this->headData()->overlayBuilder(PaginationLinks::fromPaginator($paginator));

        return $this;
    }

    /**
     * Add localized alternate URLs.
     *
     * @param array<string, string> $alternates
     */
    public function alternates(array $alternates): static
    {
        $this->headData()->overlayBuilder(new AlternateLinks($alternates));

        return $this;
    }

    /**
     * Add a feed link.
     */
    public function feed(string $href, string $title, string $type = 'rss'): static
    {
        $this->headData()->builder(FeedLinks::class)->feed($href, $title, $type);

        return $this;
    }

    /**
     * Add a JSON-LD schema object to the page.
     *
     * @param array<string, mixed>|callable(SchemaFactory): (array<string, mixed>|SchemaObject)|SchemaObject $schema
     */
    public function schema(SchemaObject|array|callable $schema): static
    {
        if (is_callable($schema)) {
            $schema = $schema($this->schemaFactory());
        }

        $this->headData()->builder(Schemas::class)->schema($schema);

        return $this;
    }

    /**
     * Add a named or property-based meta tag.
     */
    public function meta(string $key, string $content, ?bool $property = null, Media|string|null $media = null): static
    {
        $this->headData()->builder(MetaTags::class)->tag($key, $content, $property, $media);

        return $this;
    }

    /**
     * Add a link with optional attributes.
     *
     * @param array<string, null|BackedEnum|bool|float|int|string> $attributes
     */
    public function link(string $rel, string $href, array $attributes = []): static
    {
        $this->headData()->builder(GenericLinks::class)->link($rel, $href, $attributes);

        return $this;
    }

    /**
     * Add an icon candidate.
     */
    public function icon(string $href, ImageType|string|null $type = null, ?string $sizes = null, Media|string|null $media = null): static
    {
        return $this->link('icon', $href, static::linkAttributes([
            'type' => $type instanceof ImageType ? $type->value : $type,
            'sizes' => $sizes,
            'media' => $media instanceof Media ? $media->value : $media,
        ]));
    }

    /**
     * Add a favicon candidate.
     */
    public function favicon(string $href, ImageType|string|null $type = null, ?string $sizes = null, Media|string|null $media = null): static
    {
        return $this->icon($href, type: $type, sizes: $sizes, media: $media);
    }

    /**
     * Add an Apple touch icon.
     */
    public function appleTouchIcon(string $href, ?string $sizes = null): static
    {
        return $this->link('apple-touch-icon', $href, static::linkAttributes([
            'sizes' => $sizes,
        ]));
    }

    /**
     * Add a pinned-tab mask icon.
     */
    public function maskIcon(string $href, ?string $color = null): static
    {
        return $this->link('mask-icon', $href, static::linkAttributes([
            'color' => $color,
        ]));
    }

    /**
     * Set the web app manifest link.
     */
    public function manifest(string $href = '/site.webmanifest', bool|string|null $crossorigin = null): static
    {
        return $this->link('manifest', $href, static::linkAttributes([
            'crossorigin' => $crossorigin,
        ]));
    }

    /**
     * Add an Apple startup image.
     */
    public function appleTouchStartupImage(string $href, Media|string|null $media = null): static
    {
        return $this->link('apple-touch-startup-image', $href, static::linkAttributes([
            'media' => $media instanceof Media ? $media->value : $media,
        ]));
    }

    /**
     * Set progressive web app metadata.
     */
    public function pwa(
        string $name,
        string $manifest = '/site.webmanifest',
        ?string $themeColor = null,
        ?string $appleTouchIcon = null,
        ?string $appleTouchIconSizes = '180x180',
        ?string $appleWebAppStatusBarStyle = null,
    ): static {
        $this->applicationName($name)
            ->appleWebAppTitle($name)
            ->webAppCapable()
            ->manifest($manifest);

        if (! is_null($themeColor)) {
            $this->themeColor($themeColor);
        }

        if (! is_null($appleTouchIcon)) {
            $this->appleTouchIcon($appleTouchIcon, sizes: $appleTouchIconSizes);
        }

        if (! is_null($appleWebAppStatusBarStyle)) {
            $this->appleWebAppStatusBarStyle($appleWebAppStatusBarStyle);
        }

        return $this;
    }

    /**
     * Remove unspecified link attributes.
     *
     * @param array<string, null|bool|float|int|string> $attributes
     * @return array<string, null|bool|float|int|string>
     */
    protected static function linkAttributes(array $attributes): array
    {
        return array_filter($attributes, fn (bool|float|int|string|null $value): bool => ! is_null($value));
    }
}
