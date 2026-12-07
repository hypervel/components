<?php

declare(strict_types=1);

use Hypervel\Contracts\Cookie\QueueingFactory;
use Hypervel\Cookie\CookieJar;
use Hypervel\Support\Facades\Cookie as CookieFacade;

use function PHPStan\Testing\assertType;

function testCookieContractTypes(QueueingFactory $cookies, CookieJar $jar): void
{
    assertType('array<mixed>|string|null', $cookies->get('theme'));
    assertType('array<mixed>|string', $cookies->get('theme', 'dark'));

    assertType('array<mixed>|string|null', $jar->get('theme'));
    assertType('array<mixed>|string', $jar->get('theme', 'dark'));

    assertType('Symfony\Component\HttpFoundation\Cookie|null', $cookies->queued('theme'));
    assertType("'dark'|Symfony\\Component\\HttpFoundation\\Cookie", $cookies->queued('theme', 'dark'));
    assertType("'dark'|Symfony\\Component\\HttpFoundation\\Cookie", $cookies->queued('theme', fn (): string => 'dark'));

    assertType('list<Symfony\Component\HttpFoundation\Cookie>', $cookies->getQueuedCookies());
    assertType('list<Symfony\Component\HttpFoundation\Cookie>', $jar->getQueuedCookies());

    assertType('array<mixed>|string|null', CookieFacade::get('theme'));
    assertType('mixed', CookieFacade::get('theme', 'dark'));
    assertType('list<Symfony\Component\HttpFoundation\Cookie>', CookieFacade::getQueuedCookies());
}
