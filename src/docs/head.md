# Head

- [Introduction](#introduction)
- [Installation](#installation)
- [Quickstart](#quickstart)
- [Resolution Precedence](#resolution-precedence)
- [Defining Metadata](#defining-metadata)
    - [Defaults](#defaults)
    - [Runtime Defaults](#runtime-defaults)
    - [Route Metadata](#route-metadata)
    - [Runtime Metadata](#runtime-metadata)
    - [Error Pages](#error-pages)
- [Open Graph](#open-graph)
    - [X / Twitter Cards](#twitter-cards)
- [Theme Colors](#theme-colors)
- [Application Metadata and Icons](#app-metadata-and-icons)
- [Progressive Web Apps](#progressive-web-apps)
- [Performance and Discovery](#performance-and-discovery)
- [Custom Tags](#custom-tags)
- [Schemas](#schemas)
    - [Events](#events)
    - [Breadcrumbs](#breadcrumbs)
    - [Item Lists](#item-lists)
    - [FAQs](#faqs)
    - [Profile Pages](#profile-pages)
    - [Referencing Schemas](#referencing-schemas)
    - [Custom Schemas](#custom-schemas)
- [Rendering](#rendering)
    - [Blade](#blade)
    - [Inertia](#inertia)
    - [Static Analysis](#static-analysis)

<a name="introduction"></a>
## Introduction

Head provides a fluent API for managing your application's document `<head>` element, including title and meta tags, Open Graph metadata, canonical URLs, robots directives, performance hints, and structured data. It works with Blade and Inertia.

<a name="installation"></a>
## Installation

You may install Head using the Composer package manager:

```shell
composer require hypervel/head
```

<a name="quickstart"></a>
## Quickstart

Register site-wide defaults in a service provider:

```php
use Hypervel\Head\Facades\Head;
use Hypervel\Head\HeadBuilder;

Head::defaults(fn (HeadBuilder $head) => $head
    ->title('Hypervel', suffix: ' - Hypervel')
    ->description('Build something great.'));
```

Set page-specific metadata at runtime:

```php
Head::title($post->title)
    ->description($post->description);
```

Render the resolved tags in your layout:

```blade
<head>
    @head
</head>
```

<a name="resolution-precedence"></a>
## Resolution Precedence

Page metadata resolves in the following order, from lowest to highest priority:

1. Page defaults registered with `defaults()`
2. Runtime defaults
3. Route group and route metadata, in their declared order
4. Runtime page metadata
5. Registered error metadata
6. Runtime error metadata

Higher layers replace lower layers field by field. For example, a runtime title replaces the route title without replacing the route description. The sections that follow describe how to set metadata at each layer. For information about rendering the resolved metadata in Blade and Inertia, see [Rendering](#rendering).

<a name="defining-metadata"></a>
## Defining Metadata

Head allows you to define metadata using site-wide defaults, route metadata, runtime calls, and error page definitions.

<a name="defaults"></a>
### Defaults

Register page defaults in a service provider's `boot` method. The callback runs immediately, and its values are shared by every request handled by the worker:

```php
use Hypervel\Head\Enums\OgType;
use Hypervel\Head\Facades\Head;
use Hypervel\Head\HeadBuilder;

Head::defaults(function (HeadBuilder $head): void {
    $head
        ->title('Hypervel', suffix: ' - Hypervel')
        ->description('Build something great.')
        ->canonical()
        ->og(siteName: 'Hypervel', type: OgType::Website)
        ->searchableByRobots()
        ->preconnect('https://fonts.example.com');
});
```

Defaults are the lowest-priority page metadata layer. If no route, runtime, or error metadata sets a title, `Hypervel` renders as-is. When a higher layer sets a page title, the inherited suffix is applied, so `Head::title('About')` renders `About - Hypervel`. Pass `exact: true` for titles that should ignore an inherited prefix or suffix.

Calling `Head::canonical()` renders a canonical URL using the current request URL. To set an explicit URL, pass a string such as `Head::canonical('/about')`. Canonical URLs are normalized to `https` by default; pass `forceHttps: false` to preserve the request scheme.

Robots directives may be passed as a raw string, as `RobotsRule` enum cases, or as a list mixing both forms. Lists are rendered as comma-separated directives, so `Head::robots([RobotsRule::NoIndex, RobotsRule::NoFollow])` renders `noindex, nofollow`.

For convenience, the `searchableByRobots` method renders `all`, while the `hiddenFromRobots` method renders `none`.

<a name="runtime-defaults"></a>
### Runtime Defaults

When defaults depend on the current request, register a callback with `resolveDefaultsUsing`. For example, an application may choose its title, description, and manifest from the current team's settings:

```php
use App\Support\TeamContext;
use Hypervel\Head\Facades\Head;
use Hypervel\Head\HeadBuilder;

public function boot(TeamContext $teams): void
{
    Head::resolveDefaultsUsing(function (HeadBuilder $head) use ($teams): void {
        $settings = $teams->settings();

        $head->title($settings->name, suffix: ' - '.$settings->name)
            ->description($settings->description)
            ->canonical()
            ->manifest($settings->manifestUrl);
    });

    Head::resolveErrorsUsing(function (HeadBuilder $head, int $status) use ($teams): void {
        $head->title($teams->errorTitle($status));
    });

    Head::resolveCanonicalOriginUsing(fn (): ?string => $teams->canonicalOrigin());
}
```

In this example, `TeamContext` is an application service that reads the current team's already-loaded settings from coroutine-local storage. Register the callbacks during boot and read request-specific values inside them. Do not capture a particular team during boot or change global configuration while handling a request.

Runtime defaults override registered defaults and remain fallbacks for route and page metadata. The error callback runs after registered error metadata whenever a status has been set, including statuses without a registered definition. Passing a status explicitly to `Head::render()` overrides the current status.

The canonical origin callback returns a value such as `https://team.example.com:8443`, without a path, or `null` to use the request's origin. It applies to automatic and relative canonical URLs; an explicit absolute URL keeps its own origin. Query strings and fragments in explicit URLs are preserved. Outside an HTTP request, automatic canonical URLs use `app.url`; supply the page path explicitly when rendering a particular page from a command or job.

When `hypervel/tenancy` is enabled and no custom callback is registered, domain-resolved tenant pages default automatic and relative canonical URLs to the tenant's primary serving domain for the active role; see [Tenancy Head](/docs/{{version}}/tenancy#head).

Each registration replaces the previous callback. Pass `null` to remove it. Callbacks may run more than once per response, such as when Inertia shares metadata and Blade renders the layout. Reuse settings already loaded for the request instead of querying the database each time.

Page metadata and response status are isolated between concurrent requests. If one coroutine renders several independent pages, call `Head::flush()` between pages to clear its page metadata and status. Registered defaults and callbacks remain available.

Custom tag builders or schema subclasses that hold mutable objects should implement `__clone()` when those objects need independent copies in child coroutines created with copied context. Built-in builders and schemas handle this automatically.

<a name="route-metadata"></a>
### Route Metadata

You may define metadata directly on routes, which is especially useful for semi-static pages whose metadata is known ahead of time.

<a name="routes-and-groups"></a>
#### Routes and Groups

```php
Route::view('/contact', 'contact')
    ->name('contact')
    ->withHead(
        title: 'Contact Us',
        description: 'Get in touch.',
    );
```

Shared route metadata may be applied to a group at any position in the chain:

```php
Route::withHead(robots: 'noindex, nofollow')
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/dashboard', DashboardController::class)
            ->name('dashboard')
            ->withHead(title: 'Dashboard');
    });
```

You may also define metadata for resource and singleton routes:

```php
Route::resource('posts', PostController::class)->withHead(
    robots: 'index, follow',
);

Route::singleton('profile', ProfileController::class)->withHead(
    title: 'Your Profile',
);
```

The `withHead` method stores plain arrays through Hypervel's native route metadata API. It is equivalent to calling the `metadata` method with the attributes nested under a `head` key, so the metadata remains compatible with cached routes.

The named arguments are intentionally limited to Head's built-in route properties so editors and static analysis can catch misspelled names. Route attributes registered by custom tag builders may be passed through `extensions`:

```php
Route::get('/article', ArticleController::class)->withHead(
    title: 'Article',
    extensions: ['readingTime' => 4],
);
```

<a name="supported-properties"></a>
#### Supported Properties

The supported route properties map to the same names as the fluent builder methods:

| Category | Properties |
| --- | --- |
| Document | `title`, `description`, `canonical`, `robots` |
| Application metadata | `themeColor`, `applicationName`, `colorScheme`, `referrer`, `viewport`, `appleWebAppTitle`, `webAppCapable`, `appleWebAppStatusBarStyle` |
| Social | `og`, `ogImage`, `ogVideo`, `ogAudio`, `twitter`, `twitterImage`, `twitterPlayer` |
| Performance | `preload`, `prefetch`, `preconnect`, `dnsPrefetch` |
| Discovery | `alternates`, `feed`, `icon`, `favicon`, `appleTouchIcon`, `appleTouchStartupImage`, `maskIcon`, `manifest` |
| Structured data | `schema` |
| Custom tags | `meta`, `link` |

Nested option names use the same `camelCase` naming as the fluent API, such as `forceHttps`, `siteName`, and `secureUrl`.

Repeatable properties, such as `ogImage`, `preload`, `feed`, `schema`, `icon`, and `appleTouchStartupImage`, accept either a single value or a list.

<a name="runtime-metadata"></a>
### Runtime Metadata

When a value isn't known until a request arrives, such as the title of a post being viewed, you may set it at runtime:

```php
use Hypervel\Head\Facades\Head;

public function __invoke(Post $post): Response
{
    Head::title($post->title);

    // ...
}
```

Runtime calls made via the `Head` facade override route metadata for request-dependent data. Controllers and actions are the most common places to make these calls:

```php
use App\Models\Post;
use Hypervel\Head\Facades\Head;

public function show(Post $post)
{
    Head::title($post->title)
        ->description($post->description);

    return view('posts.show', ['post' => $post]);
}
```

Multiple runtime calls are merged in the order they run. For single-value fields such as title, description, canonical URL, and robots directives, the later call takes precedence. Repeatable fields retain multiple entries, but adding the same key again updates the earlier entry. For the `ogImage` method, the URL is the key:

```php
Head::ogImage('/images/cover.jpg', alt: 'Draft cover')
    ->ogImage('/images/gallery.jpg', alt: 'Gallery image')
    ->ogImage('/images/cover.jpg', alt: 'Final cover', width: 1200, height: 630);
```

```html
<meta property="og:image" content="/images/cover.jpg">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="Final cover">
<meta property="og:image" content="/images/gallery.jpg">
<meta property="og:image:alt" content="Gallery image">
```

Open Graph media inherited from your defaults acts as a fallback. When route, runtime, or error metadata defines its own media of the same type, the default media is replaced instead of merged, so a page's `og:image` takes precedence over a site-wide default image. Media added across several `defaults` calls is combined.

You may fluently define conditional metadata using the `when` and `unless` methods:

```php
Head::title($post->title)
    ->when($post->isDraft(), fn ($head) => $head->hiddenFromRobots());
```

<a name="error-pages"></a>
### Error Pages

Typically, you should register error metadata within the `boot` method of your application's `AppServiceProvider` class:

```php
use Hypervel\Head\ErrorPages;
use Hypervel\Head\Facades\Head;

/**
 * Bootstrap any application services.
 */
public function boot(): void
{
    Head::errors(function (ErrorPages $errors): void {
        $errors->defaults(robots: 'noindex, follow');

        $errors->status(
            404,
            title: 'Page Not Found',
            description: 'The page you are looking for could not be found.',
        );
    });
}
```

The `defaults` and `status` methods also accept the same fluent builder callback used by `Head::defaults()`:

```php
use Hypervel\Head\ErrorPages;
use Hypervel\Head\Facades\Head;
use Hypervel\Head\HeadBuilder;

Head::errors(function (ErrorPages $errors): void {
    $errors->status(404, fn (HeadBuilder $head) => $head
        ->title('Page Not Found')
        ->description('The page you are looking for could not be found.'));
});
```

When a response is rendered for a registered error status, that metadata takes precedence over page metadata. A [runtime error callback](#runtime-defaults) may customize it further.

With the framework exception handler, Head automatically detects the response status when rendering an error view or executing a response callback such as Inertia's `handleExceptionsUsing()` method. If an `$exceptions->render()` callback or an exception's own `render()` or `toResponse()` method renders Head before returning its response, call `Head::status(404)` first or pass the status to `@head(404)` so the error metadata is applied.

<a name="open-graph"></a>
## Open Graph

You may set Open Graph properties using the `og` method. Repeatable media may be added using the top-level methods, which accept named arguments directly:

```php
use Hypervel\Head\Enums\ImageType;
use Hypervel\Head\Enums\OgType;

Head::og(type: OgType::Article, title: $post->title)
    ->ogImage($post->hero_image_url)
    ->ogImage(
        $post->gallery_image_url,
        alt: $post->gallery_image_alt,
        width: 1200,
        height: 630,
        type: ImageType::Jpeg,
    );
```

The `ogImage`, `ogVideo`, and `ogAudio` methods accept a URL as their first argument, along with optional named arguments such as `alt`, `width`, `height`, `type`, and `secureUrl` where supported by the Open Graph specification.

You may pass image MIME types as `ImageType` enum cases anywhere the API accepts an image `type`, such as `ImageType::Svg`, `ImageType::Png`, `ImageType::Jpeg`, and `ImageType::Webp`.

For a single Open Graph image with no other attributes, you may pass the `image` named argument to the `og` method:

```php
Head::og(
    type: OgType::Website,
    title: $page->title,
    description: $page->description,
    image: $page->og_image_url,
);
```

The `og(image: ...)` and `ogImage(...)` calls write to the same underlying image list, so you may use whichever is more expressive at the call site. You may use the [`meta`](#custom-tags) method for custom Open Graph extensions such as product or article properties.

> [!NOTE]
> Document `title` and `description` automatically fill missing `og:title` and `og:description` values.

When a page renders Open Graph tags without a `url`, Hypervel Head uses the page's [canonical URL](#defaults) as the `og:url` value. Since the canonical URL is resolved for each request, you may register both in your defaults:

```php
use Hypervel\Head\Enums\OgType;
use Hypervel\Head\Facades\Head;
use Hypervel\Head\HeadBuilder;

Head::defaults(fn (HeadBuilder $head) => $head
    ->canonical()
    ->og(siteName: 'Hypervel', type: OgType::Website));
```

For a request to `/pricing`, this renders:

```html
<link rel="canonical" href="https://example.com/pricing">
<meta property="og:type" content="website">
<meta property="og:site_name" content="Hypervel">
<meta property="og:url" content="https://example.com/pricing">
```

If neither an explicit `url` nor a canonical URL is set, `og:url` is omitted. An explicit `url` passed to the `og` method always takes precedence over the canonical URL.

<a name="twitter-cards"></a>
### X / Twitter Cards

To render X / Twitter cards from the same title, description, and image used by Open Graph, register `twitter()` in your defaults:

```php
use Hypervel\Head\Enums\TwitterCard;
use Hypervel\Head\Facades\Head;
use Hypervel\Head\HeadBuilder;

Head::defaults(fn (HeadBuilder $head) => $head->twitter(
    card: TwitterCard::SummaryWithLargeImage,
));
```

Then set page-level metadata:

```php
Head::title('Introducing Hypervel Head')
    ->description('A fluent API for Hypervel document head metadata.')
    ->ogImage('https://example.com/social.jpg', alt: 'Introducing Hypervel Head');
```

This renders matching Twitter tags:

```html
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="Introducing Hypervel Head">
<meta name="twitter:description" content="A fluent API for Hypervel document head metadata.">
<meta name="twitter:image" content="https://example.com/social.jpg">
<meta name="twitter:image:alt" content="Introducing Hypervel Head">
```

You may customize individual pages with explicit Twitter values:

```php
Head::twitter(title: $post->social_title)
    ->twitterImage($post->social_image_url, alt: $post->title);
```

If the page has a video or audio player, use the `twitterPlayer` method. It switches the page to the player card, so you do not need to set the card type yourself:

```php
Head::twitterPlayer(
    url: $video->embed_url,
    width: 1280,
    height: 720,
    stream: $video->stream_url,
);
```

The `url` should point to a page that contains only the player. The `stream` argument is optional and points to the raw media file.

Route metadata accepts `twitter`, `twitterImage`, and `twitterPlayer`.

<a name="theme-colors"></a>
## Theme Colors

You may set theme colors globally, per route, or at runtime:

```php
Head::themeColor('#0f172a');
```

This renders a `<meta name="theme-color">` tag. For media-specific theme colors, you may use the `Media` enum:

```php
use Hypervel\Head\Enums\Media;

Head::themeColor('#ffffff', media: Media::Light)
    ->themeColor('#111827', media: Media::Dark);
```

The `Media` enum also includes `Portrait` and `Landscape`. The `media` argument also accepts a custom media query string.

Route metadata supports a single theme color through the same `camelCase` key:

```php
Route::view('/dashboard', 'dashboard')->withHead(
    themeColor: '#0f172a',
);
```

<a name="app-metadata-and-icons"></a>
## Application Metadata and Icons

Head includes methods for common browser and application metadata:

```php
use Hypervel\Head\Enums\ImageType;
use Hypervel\Head\Enums\Media;

Head::applicationName('Hypervel')
    ->colorScheme('light dark')
    ->referrer('strict-origin-when-cross-origin')
    ->viewport('width=device-width, initial-scale=1')
    ->appleWebAppTitle('Hypervel')
    ->webAppCapable()
    ->appleWebAppStatusBarStyle('black')
    ->favicon('/favicon.svg', type: ImageType::Svg)
    ->icon('/favicon-32x32.png', type: ImageType::Png, sizes: '32x32')
    ->appleTouchIcon('/apple-touch-icon.png', sizes: '180x180')
    ->appleTouchStartupImage('/launch.png', media: Media::Portrait)
    ->maskIcon('/safari-pinned-tab.svg', color: '#111827')
    ->manifest('/site.webmanifest');
```

The `favicon` method is an alias for the `icon` method and accepts the same `type`, `sizes`, and `media` arguments.

Route metadata uses the same names:

```php
use Hypervel\Head\Enums\ImageType;
use Hypervel\Head\Enums\Media;

Route::view('/dashboard', 'dashboard')->withHead(
    applicationName: 'Hypervel',
    colorScheme: 'light dark',
    appleWebAppTitle: 'Hypervel',
    webAppCapable: true,
    appleWebAppStatusBarStyle: 'black',
    favicon: [
        ['href' => '/favicon.svg', 'type' => ImageType::Svg],
        ['href' => '/favicon-32x32.png', 'type' => ImageType::Png, 'sizes' => '32x32'],
    ],
    appleTouchIcon: ['href' => '/apple-touch-icon.png', 'sizes' => '180x180'],
    appleTouchStartupImage: ['href' => '/launch.png', 'media' => Media::Portrait],
    manifest: '/site.webmanifest',
);
```

<a name="progressive-web-apps"></a>
## Progressive Web Apps

The `pwa` method configures the common document `<head>` tags needed for an installable web app:

```php
Head::pwa(
    name: 'Hypervel',
    manifest: '/site.webmanifest',
    themeColor: '#0f172a',
    appleTouchIcon: '/apple-touch-icon.png',
    appleWebAppStatusBarStyle: 'black',
);
```

This renders the application name, web application manifest link, and iOS standalone metadata. If provided, the theme color, Apple status bar style, and Apple touch icon are also rendered. Creating the web application manifest and registering a service worker remain your application's responsibility.

You may use the `pwa` method in defaults or runtime metadata. Route metadata supports the individual properties shown above.

<a name="performance-and-discovery"></a>
## Performance and Discovery

Head renders performance hints, pagination links, locale alternates, and feed discovery:

```php
Head::preload(asset('fonts/inter.woff2'), as: 'font', crossorigin: true)
    ->prefetch(asset('images/next.webp'))
    ->preconnect('https://cdn.example.com')
    ->dnsPrefetch('https://analytics.example.com')
    ->paginate($posts)
    ->alternates([
        'en' => 'https://example.com/en/about',
        'fr' => 'https://example.com/fr/about',
        'x-default' => 'https://example.com/about',
    ])
    ->feed('/feed', title: 'Hypervel RSS')
    ->feed('/feed.atom', type: 'atom', title: 'Hypervel Atom');
```

The `paginate` method accepts both ordinary and cursor paginators. Each call replaces the complete set of previous and next links, removing links that do not apply to the new page.

Feed route metadata accepts a URL, a list of URLs, a URL-to-title map, or a structured definition with `href`, optional `title`, and optional `type`. A bare URL produces an untitled RSS feed. When calling `Head::feed()` directly, pass an empty title to omit the title attribute.

For local assets, `preloadAsset()` and `prefetchAsset()` resolve the URL through the `asset()` helper and detect the `as` attribute from the file extension. Font preloads automatically include `crossorigin`, which the preload specification requires even for same-origin fonts:

```php
Head::preloadAsset('fonts/inter.woff2')
    ->prefetchAsset('images/next.webp');
```

```html
<link rel="preload" href="https://example.com/fonts/inter.woff2" as="font" crossorigin>
<link rel="prefetch" href="https://example.com/images/next.webp" as="image">
```

You may pass `as` explicitly to override detection. The `preloadAsset` method will throw an exception when the `as` attribute cannot be detected from the extension because browsers ignore preloads without this attribute; the `prefetchAsset` method will simply omit it.

<a name="custom-tags"></a>
## Custom Tags

For tags without a dedicated method, use `meta()` and `link()`:

```php
Head::meta('format-detection', 'telephone=no')
    ->meta('article:author', $post->author->name)
    ->link('search', '/opensearch.xml', [
        'type' => 'application/opensearchdescription+xml',
        'title' => 'Hypervel Search',
    ])
    ->link('me', 'https://social.example.com/@hypervel');
```

You may include a media query on a meta tag when the browser should only apply the tag under matching conditions:

```php
use Hypervel\Head\Enums\Media;

Head::meta('theme-color', '#ffffff', media: Media::Light)
    ->meta('theme-color', '#111827', media: Media::Dark);
```

The `meta` method uses the `name` attribute for regular meta tags. For keys that typically use the `property` attribute, such as Open Graph (`og:`) or article metadata (`article:`), the method switches automatically:

```php
Head::meta('description', 'About Hypervel')
    ->meta('og:title', 'About Hypervel');
```

```html
<meta name="description" content="About Hypervel">
<meta property="og:title" content="About Hypervel">
```

You may pass `property: true` or `property: false` to explicitly select either attribute.

<a name="schemas"></a>
## Schemas

Built-in schema builders cover the common JSON-LD types:

```php
use Hypervel\Head\Enums\OfferAvailability;
use Hypervel\Head\Facades\Schema;

Head::schema(
    Schema::product()
        ->name($product->name)
        ->offers(
            Schema::offer()
                ->price($product->price)
                ->currency('USD')
                ->availability(OfferAvailability::InStock)
        )
);
```

The built-in factory methods are `aggregateRating`, `article`, `blogPosting`, `brand`, `breadcrumbs`, `event`, `faq`, `imageObject`, `itemList`, `offer`, `organization`, `person`, `place`, `product`, `profilePage`, `softwareApplication`, `webApplication`, `webPage`, and `webSite`. Unknown factory methods create a generic schema object, so you can still express custom schema.org types.

You may set any property by calling a method with its name or by using the `set` method. In both cases, `null` values are skipped, so optional values need no extra check:

```php
Schema::article()
    ->headline($post->title)
    ->set('description', $post->excerpt)
    ->wordCount($post->word_count);
```

Built-in methods, such as `modifiedAt`, only accept the types they declare. To call one conditionally, use the `when` or `unless` method:

```php
use Hypervel\Head\Schema\Article;

Schema::article()
    ->headline($post->title)
    ->when($post->edited_at, fn (Article $article, $date) => $article->modifiedAt($date));
```

Image and logo methods accept a URL or an `imageObject`, which may include the image's dimensions:

```php
Schema::organization()
    ->name('Acme')
    ->logo(
        Schema::imageObject()
            ->url('https://example.com/logo.png')
            ->width(600)
            ->height(60)
    );
```

When JSON-LD schema data is invalid, Head throws an exception in non-production environments and logs a warning in production.

<a name="events"></a>
### Events

The event builder provides methods for dates, locations, images, performers, organizers, and offers. Use the `EventStatus` and `EventAttendanceMode` enums to describe the event's status and how people attend:

```php
use Hypervel\Head\Enums\EventAttendanceMode;
use Hypervel\Head\Enums\EventStatus;
use Hypervel\Head\Facades\Head;
use Hypervel\Head\Facades\Schema;

Head::schema(
    Schema::event()
        ->name('Community Workshop')
        ->startDate($event->starts_at)
        ->location(
            Schema::place()->name('Community Center')->address([
                '@type' => 'PostalAddress',
                'streetAddress' => '123 Main Street',
                'addressLocality' => 'Portland',
                'addressRegion' => 'OR',
                'postalCode' => '97201',
                'addressCountry' => 'US',
            ])
        )
        ->image($event->image_url)
        ->eventStatus(EventStatus::Scheduled)
        ->eventAttendanceMode(EventAttendanceMode::Offline)
);
```

Google requires an address for a physical location, so `location` accepts a `Place` rather than a venue name. For online events, pass another schema object, such as `Schema::virtualLocation()->url($event->stream_url)`. The `performer` method accepts a person, an organization, or a list of those builders, and `image` accepts an image or a list of images.

For raw values or shapes outside the typed helpers, every schema builder provides a `set` method. For example, `$eventSchema->set('location', [$place, $virtualLocation])` defines multiple locations, and `$eventSchema->set('location', 'Venue')` preserves a plain text location.

<a name="breadcrumbs"></a>
### Breadcrumbs

Breadcrumb items may be added one at a time or in bulk. Positions are assigned automatically in the order the items are added:

```php
Head::schema(
    Schema::breadcrumbs()->items([
        'Home' => route('home'),
        'Shop' => route('shop.index'),
        'Shoes' => route('shop.category', 'shoes'),
    ])
);
```

You may use the `item` method to append a single breadcrumb item:

```php
Schema::breadcrumbs()
    ->item('Home', route('home'))
    ->item('Shop', route('shop.index'));
```

<a name="item-lists"></a>
### Item Lists

Item lists describe an ordered set of things, such as a ranking or the products on a category page. Pass the item names and their URLs to the `items` method:

```php
Head::schema(
    Schema::itemList()
        ->name('Best Sellers')
        ->items([
            'Trail Shoes' => route('products.show', 'trail-shoes'),
            'Road Shoes' => route('products.show', 'road-shoes'),
        ])
);
```

You may use the `item` method to append a single item. Both methods also accept schema objects when an item needs more than a name and URL:

```php
Schema::itemList()->item(
    Schema::product()->name($product->name)->image($product->image_url)
);
```

<a name="faqs"></a>
### FAQs

FAQ entries follow the same pattern. You may add them one at a time using the `question` method or in bulk using the `questions` method:

```php
Head::schema(
    Schema::faq()->questions([
        'What is Hypervel Head?' => 'A fluent API for managing the document head.',
        'Is it free?' => 'Yes, it is open source.',
    ])
);
```

The `question` method also accepts additional properties for the question. If the answer needs its own properties, pass a schema object instead of text:

```php
Schema::faq()->question(
    $faq->question,
    Schema::answer()->text($faq->answer)->dateModified($faq->updated_at),
    ['url' => route('faqs.show', $faq)],
);
```

<a name="profile-pages"></a>
### Profile Pages

Profile pages describe the person or organization a page is about. Use the `sameAs` method to link their other profiles:

```php
Head::schema(
    Schema::profilePage()
        ->createdAt($user->created_at)
        ->mainEntity(
            Schema::person()
                ->name($user->name)
                ->image($user->avatar_url)
                ->sameAs($user->github_url, $user->website_url)
        )
);
```

<a name="referencing-schemas"></a>
### Referencing Schemas

You may give a schema an identifier using the `id` method, then refer to it from other schemas using `Schema::ref`. For example, you may describe your organization once in your defaults:

```php
Head::defaults(fn (HeadBuilder $head) => $head->schema(
    Schema::organization()
        ->id('https://example.com/#organization')
        ->name('Acme')
        ->url('https://example.com')
));
```

Then, reference it as the author of an article:

```php
Head::schema(
    Schema::article()
        ->headline($post->title)
        ->author(Schema::ref('https://example.com/#organization'))
);
```

When a page has several schemas and any of them has an identifier, Head combines them into a single `@graph`. Schemas with the same identifier are merged, with later values taking precedence.

You may also pass a complete `@graph` as an array. Use the `toArray` method to include a schema builder in it:

```php
Head::schema([
    '@context' => 'https://schema.org',
    '@graph' => [
        ['@type' => 'Organization', '@id' => '#organization', 'name' => 'Acme'],
        Schema::webSite()->name('Acme')->publisher(Schema::ref('#organization'))->toArray(),
    ],
]);
```

<a name="custom-schemas"></a>
### Custom Schemas

You may explicitly register custom schema types during provider boot:

```php
use DateTimeInterface;
use Hypervel\Head\Facades\Schema;
use Hypervel\Head\Schema\SchemaObject;
use Hypervel\Head\SchemaType;

#[SchemaType('JobPosting')]
class JobPosting extends SchemaObject
{
    public function title(string $title): static
    {
        return $this->set('title', $title);
    }

    public function datePosted(DateTimeInterface|string $date): static
    {
        return $this->date('datePosted', $date);
    }
}

Schema::register(JobPosting::class);

Head::schema(
    Schema::jobPosting()
        ->title('Senior Hypervel Developer')
        ->datePosted(now())
);
```

<a name="rendering"></a>
## Rendering

Head resolves page metadata into tags for the current response. How these tags are rendered depends on your application stack.

The HTML renderer powers the `@head` directive and the rendered elements that Head shares with Inertia via the `head` prop. The array renderer powers `Head::toArray()` for applications that need the resolved metadata as structured data.

<a name="blade"></a>
### Blade

Render the accumulated tags in your layout's `<head>` with the `@head` directive:

```blade
<head>
    <meta charset="utf-8">
    @head
</head>
```

The `@head` directive renders synchronously, so you should define page metadata before the layout is rendered.

<a name="inertia"></a>
### Inertia

Use the same `@head` directive in your Inertia root template, alongside Inertia's own components:

```blade
<html>
<head>
    <meta charset="utf-8">
    @head

    @viteReactRefresh
    @vite(['resources/css/app.css', 'resources/js/app.tsx'])
    <x-inertia::head />
</head>
<body>
    <x-inertia::app />
</body>
</html>
```

When the [Inertia adapter](/docs/{{version}}/inertia) is installed and its service provider is registered, Head automatically shares the page-managed head as an array of rendered element strings under a `head` prop on every page object:

```json
{
    "props": {
        "head": [
            "<title data-inertia=\"title\">Dashboard - Hypervel</title>",
            "<meta data-inertia=\"description\" name=\"description\" content=\"Your application overview.\">"
        ]
    }
}
```

Enable Inertia's `serverHead` option wherever your application calls `createInertiaApp()`. The option is available in Inertia 3.5 and later:

```js
createInertiaApp({
    // ...
    serverHead: true,
});
```

Each page-managed element has a stable `data-inertia` key. The `@head` directive renders the initial document, after which Inertia adopts those elements and keeps them synchronized during standard visits, [instant visits](https://inertiajs.com/docs/v3/the-basics/instant-visits), and back and forward navigation. The elements are present in the initial HTML response, so crawlers and link-preview bots can read them without executing JavaScript. No client-side `<Head>` component is required.

This works with or without [server-side rendering (SSR)](https://inertiajs.com/docs/v3/advanced/server-side-rendering). If your application has a separate SSR entry point, enable `serverHead` there too. Head automatically deduplicates page-managed elements between `@head` and `<x-inertia::head />`, regardless of their order, while preserving other head elements produced by JavaScript SSR.

> [!NOTE]
> When adding Head to an existing Inertia application, remove title callbacks from `resources/js/app.tsx` and `resources/js/ssr.tsx`. Move overlapping tags from Inertia's [`<Head>` component](https://inertiajs.com/docs/v3/the-basics/title-and-meta) and static branding from your root template into Head. Use the self-closing `<x-inertia::head />` shown above so a fallback title does not compete with Head's title.

The `head` prop is omitted from partial reload responses, so Inertia retains the last full page's head. Use a full visit when changing pages or teams requires fresh metadata. Instant visits likewise retain the current head until the background response arrives. If your application already uses the `head` prop, change its name in a service provider:

```php
use Hypervel\Head\Facades\Head;

public function boot(): void
{
    Head::inertia(prop: '_head');
}
```

Then point Inertia at the same prop with `serverHead: '_head'` in both client and SSR entry points.

<a name="static-inertia-tags"></a>
#### Static Inertia Tags

Most tags should live in defaults, route metadata, or runtime metadata so Head can resolve the right value for each page. Use Inertia globals only for document tags rendered in the first HTML response and left unchanged by Inertia for the rest of the session.

Register them in a service provider with `Head::inertiaGlobals()`:

```php
use Hypervel\Head\Facades\Head;
use Hypervel\Head\HeadBuilder;

Head::inertiaGlobals(function (HeadBuilder $head): void {
    $head
        ->viewport('width=device-width, initial-scale=1')
        ->colorScheme('light dark');
});
```

Inertia globals are excluded from the `head` prop, rendered without `data-inertia` ownership attributes, and never updated after the first response. These globals are suitable for stable browser hints such as viewport and color scheme. Team branding, icons, manifests, and other values that may change belong in defaults, route metadata, or runtime metadata instead.

Applications that need the resolved metadata as structured data instead of rendered tags may call `Head::toArray()`. The returned data includes titles, Open Graph values, JSON-LD schemas, and other resolved metadata.

<a name="static-analysis"></a>
### Static Analysis

Head includes editor declarations for its route macros. The [`hypervel/phpstan`](/docs/{{version}}/static-analysis) extension checks their named arguments and fluent return types.
