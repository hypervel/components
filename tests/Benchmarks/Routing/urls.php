#!/usr/bin/env php
<?php

declare(strict_types=1);

namespace Hypervel\Tests\Benchmarks\Routing;

use Hypervel\Context\RequestContext;
use Hypervel\Database\Eloquent\Model;
use Hypervel\Http\Request;
use Hypervel\Routing\Route;
use Hypervel\Routing\RouteCollection;
use Hypervel\Routing\UrlGenerator;
use Hypervel\Tests\Benchmarks\MicroBenchmark;
use RuntimeException;

use function dirname;

require dirname(__DIR__, 3) . '/tests/bootstrap.php';

class Article extends Model
{
}

enum Status
{
    case Open;
}

$request = Request::create('https://example.test');
$url = new UrlGenerator($routes = new RouteCollection, $request);
$url->defaults(['locale' => 'fr', 'tenant' => 'site']);
$article = (new Article)->setRawAttributes(['id' => 42, 'slug' => 'title']);

$cases = [
    'path' => [static fn (): string => $url->to('posts/42'), 'https://example.test/posts/42'],
    'absolute' => [static fn (): string => $url->to('https://other.test/posts'), 'https://other.test/posts'],
    'asset' => [static fn (): string => $url->asset('css/app.css'), 'https://example.test/css/app.css'],
    'switch' => [static fn (): string => $url->to('posts', [$article, true], false), 'http://example.test/posts/42/1'],
];

foreach ([
    'static' => ['help', [], 'https://example.test/help'],
    'id' => ['posts/{id}', 42, 'https://example.test/posts/42'],
    'named' => ['named/{id}', ['id' => 42], 'https://example.test/named/42'],
    'model' => ['articles/{post}', $article, 'https://example.test/articles/42'],
    'bound' => ['news/{post:slug}', $article, 'https://example.test/news/title'],
    'optional' => ['story/{id}/{tab?}', 0, 'https://example.test/story/0'],
    'relative' => ['relative/{title}', ['title' => 'a?#%'], '/relative/a%3F%23%25'],
    'fragment' => ['guide#section', ['q' => 'a b'], 'https://example.test/guide?q=a%20b#section'],
    'domain' => ['{locale}/post/{post:slug}', [$article], 'https://site.example.test/fr/post/title'],
    'mixed' => [
        '{locale}/user/{user}/posts/{post:slug}/{tab?}',
        ['user' => 99, $article, 'details'],
        'https://example.test/fr/user/99/posts/title/details',
    ],
    'query' => [
        'docs/{section}/{page?}',
        ['section' => 'news', 'page' => 'updates', 'sort' => 'most recent'],
        'https://example.test/docs/news/updates?sort=most%20recent',
    ],
    'nested' => [
        'items',
        ['filter' => [Status::Open, 'next'], 'sort' => 'id', 'print'],
        'https://example.test/items?filter%5B0%5D=Open&filter%5B1%5D=next&sort=id&print',
    ],
] as $name => [$path, $parameters, $expected]) {
    $route = new Route('GET', $path, ['as' => $name]);
    if ($name === 'domain') {
        $route->domain('{tenant}.example.test');
    }

    $routes->add($route);
    $cases[$name] = [static fn (): string => $url->route($name, $parameters, $name !== 'relative'), $expected];
}

$scenarios = [];
foreach ($cases as $name => [$generate, $expected]) {
    if ($generate() !== $expected) {
        throw new RuntimeException("Unexpected URL for [{$name}].");
    }

    $scenarios[$name] = static function (int $operations) use ($generate, $request): void {
        RequestContext::set($request);

        for ($index = 0; $index < $operations; ++$index) {
            $generate();
        }
    };
}

MicroBenchmark::run($scenarios);
