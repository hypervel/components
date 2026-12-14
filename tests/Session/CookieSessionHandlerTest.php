<?php

declare(strict_types=1);

namespace Hypervel\Tests\Session;

use Hypervel\Contracts\Cookie\QueueingFactory;
use Hypervel\Cookie\CookieJar;
use Hypervel\Http\Request;
use Hypervel\Session\CookieSessionHandler;
use Hypervel\Support\Facades\Date;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use stdClass;

use function serialize;
use function time;

class CookieSessionHandlerTest extends TestCase
{
    use VerifiesDoubles;

    public function testBinarySessionPayloadRoundTripsThroughCookieEnvelope(): void
    {
        Date::setTestNow('2026-01-01 12:00:00');

        $jar = new CookieJar;
        $handler = new CookieSessionHandler($jar, 120);
        $payload = serialize(['binary' => "\x00\xff\x10"]);

        $this->assertTrue($handler->write('session-id', $payload));
        $cookie = $jar->queued('session-id');
        $this->assertSame(Date::now()->addHours(2)->unix(), $cookie->getExpiresTime());
        $cookieValue = $cookie->getValue();
        $this->assertIsString($cookieValue);

        $handler->setRequest(Request::create('/', cookies: ['session-id' => $cookieValue]));

        $this->assertSame($payload, $handler->read('session-id'));
    }

    public function testInvalidCookieEnvelopesReturnEmptyString(): void
    {
        $handler = new CookieSessionHandler(Double::for(QueueingFactory::class)->strict(), 120);

        foreach ([
            'garbage' => 'not serialized data',
            'top-level object' => serialize(new stdClass),
            'missing data' => serialize(['expires' => time() + 60]),
            'non-string data' => serialize(['data' => ['payload'], 'expires' => time() + 60]),
            'non-integer expiry' => serialize(['data' => 'payload', 'expires' => (string) (time() + 60)]),
            'expired' => serialize(['data' => 'payload', 'expires' => time() - 1]),
        ] as $description => $cookieValue) {
            $handler->setRequest(Request::create('/', cookies: ['session-id' => $cookieValue]));

            $this->assertSame('', $handler->read('session-id'), $description);
        }
    }
}
