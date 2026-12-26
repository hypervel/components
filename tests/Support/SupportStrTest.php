<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Countable;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use Generator;
use Hypervel\Container\Container;
use Hypervel\Support\Json;
use Hypervel\Support\Str;
use Hypervel\Tests\Support\Fixtures\StringableObjectStub;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine\CanceledException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;
use TypeError;
use ValueError;

use function base64_encode;
use function chr;
use function json_encode;
use function ltrim;
use function mb_convert_encoding;
use function mb_internal_encoding;
use function mb_strlen;
use function random_int;
use function rtrim;
use function str_repeat;
use function str_replace;
use function str_word_count;
use function strip_tags;
use function strlen;
use function strtoupper;
use function trim;

class SupportStrTest extends TestCase
{
    public function testTransReturnsStringable(): void
    {
        $originalContainer = Container::getInstance();
        Container::setInstance($container = new Container);
        $container->instance('translator', new class {
            public function get(string $key, array $replace = [], ?string $locale = null): string
            {
                return str_replace(':name', $replace['name'], $key) . ' ' . $locale;
            }
        });

        try {
            $string = Str::trans('Hello :name', ['name' => 'Taylor'], 'en');
        } finally {
            Container::setInstance($originalContainer);
        }

        $this->assertSame('hello taylor en', (string) $string->lower());
    }

    public function testStringCanBeLimitedByWords(): void
    {
        $this->assertSame('Taylor...', Str::words('Taylor Otwell', 1));
        $this->assertSame('Taylor___', Str::words('Taylor Otwell', 1, '___'));
        $this->assertSame('Taylor Otwell', Str::words('Taylor Otwell', 3));
        $this->assertSame('Taylor Otwell', Str::words('Taylor Otwell', -1, '...'));
        $this->assertSame('', Str::words('', 3, '...'));
    }

    public function testStringCanBeLimitedByWordsNonAscii(): void
    {
        $this->assertSame('这是...', Str::words('这是 段中文', 1));
        $this->assertSame('这是___', Str::words('这是 段中文', 1, '___'));
        $this->assertSame('这是-段中文', Str::words('这是-段中文', 3, '___'));
        $this->assertSame('这是___', Str::words('这是     段中文', 1, '___'));
    }

    public function testStringTrimmedOnlyWhereNecessary(): void
    {
        $this->assertSame(' Taylor Otwell ', Str::words(' Taylor Otwell ', 3));
        $this->assertSame(' Taylor...', Str::words(' Taylor Otwell ', 1));
    }

    public function testStringTitle(): void
    {
        $this->assertSame('Jefferson Costella', Str::title('jefferson costella'));
        $this->assertSame('Jefferson Costella', Str::title('jefFErson coSTella'));

        $this->assertSame('', Str::title(''));
        $this->assertSame('123 Hypervel', Str::title('123 hypervel'));
        $this->assertSame('❤Hypervel', Str::title('❤hypervel'));
        $this->assertSame('Hypervel ❤', Str::title('hypervel ❤'));
        $this->assertSame('Hypervel123', Str::title('hypervel123'));
        $this->assertSame('Hypervel123', Str::title('Hypervel123'));

        $longString = 'lorem ipsum ' . str_repeat('dolor sit amet ', 1000);
        $expectedResult = 'Lorem Ipsum Dolor Sit Amet ' . str_repeat('Dolor Sit Amet ', 999);
        $this->assertSame($expectedResult, Str::title($longString));
    }

    public function testStringHeadline(): void
    {
        $this->assertSame('Jefferson Costella', Str::headline('jefferson costella'));
        $this->assertSame('Jefferson Costella', Str::headline('jefFErson coSTella'));
        $this->assertSame('Jefferson Costella Uses Hypervel', Str::headline('jefferson_costella uses-_Hypervel'));
        $this->assertSame('Jefferson Costella Uses Hypervel', Str::headline('jefferson_costella uses__Hypervel'));

        $this->assertSame('Hypervel P H P Framework', Str::headline('hypervel_p_h_p_framework'));
        $this->assertSame('Hypervel P H P Framework', Str::headline('hypervel _p _h _p _framework'));
        $this->assertSame('Hypervel Php Framework', Str::headline('hypervel_php_framework'));
        $this->assertSame('Hypervel Ph P Framework', Str::headline('hypervel-phP-framework'));
        $this->assertSame('Hypervel Php Framework', Str::headline('hypervel  -_-  php   -_-   framework   '));

        $this->assertSame('Foo Bar', Str::headline('fooBar'));
        $this->assertSame('Foo Bar', Str::headline('foo_bar'));
        $this->assertSame('Foo Bar Baz', Str::headline('foo-barBaz'));
        $this->assertSame('Foo Bar Baz', Str::headline('foo-bar_baz'));

        $this->assertSame('Öffentliche Überraschungen', Str::headline('öffentliche-überraschungen'));
        $this->assertSame('Öffentliche Überraschungen', Str::headline('-_öffentliche_überraschungen_-'));
        $this->assertSame('Öffentliche Überraschungen', Str::headline('-öffentliche überraschungen'));

        $this->assertSame('Sind Öde Und So', Str::headline('sindÖdeUndSo'));

        $this->assertSame('Orwell 1984', Str::headline('orwell 1984'));
        $this->assertSame('Version 0', Str::headline('version_0'));
        $this->assertSame('Orwell 1984', Str::headline('orwell   1984'));
        $this->assertSame('Orwell 1984', Str::headline('-orwell-1984 -'));
        $this->assertSame('Orwell 1984', Str::headline(' orwell_- 1984 '));

        $this->assertSame('❤ Multi Byte ☆', Str::headline('❤_multiByte-☆'));

        $nbsp = chr(0xC2) . chr(0xA0);
        $this->assertSame('Hypervel Rocks!', Str::headline('hypervel' . $nbsp . 'rocks!'));

        $this->assertSame('Email Notification Sent', Str::headline(' EmailNotificationSent'));
        $this->assertSame('Email Notification Sent', Str::headline('EmailNotificationSent '));
        $this->assertSame('Email Notification Sent', Str::headline(' EmailNotificationSent '));
    }

    public function testHeadlineReportsMalformedUtf8(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Malformed UTF-8');

        Str::headline("bad\xfftext");
    }

    #[TestWith(['deduplicate'])]
    #[TestWith(['snake'])]
    #[TestWith(['squish'])]
    #[TestWith(['ucwords'])]
    public function testRegexMethodsReportMalformedUtf8(string $method): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Malformed UTF-8');

        Str::{$method}("Bad\xffText");
    }

    public function testStringInitials(): void
    {
        $this->assertSame('jb', Str::initials('james bond'));
        $this->assertSame('jb', Str::initials(' james bond'));
        $this->assertSame('jb', Str::initials('james  bond'));

        $this->assertSame('JB', Str::initials('James Bond'));

        $this->assertSame('JB', Str::initials('james bond', true));

        $this->assertSame('JBLH', Str::initials('james bond loves hypervel', true));

        $this->assertSame('❤M☆', Str::initials('❤ MULTIByte ☆'));

        $nbsp = chr(0xC2) . chr(0xA0);
        $this->assertSame('hr', Str::initials('hypervel' . $nbsp . 'rocks!'));
        $this->assertSame('HR', Str::initials('hypervel' . $nbsp . 'rocks!', true));
    }

    public function testStringApa(): void
    {
        $this->assertSame('Tom and Jerry', Str::apa('tom and jerry'));
        $this->assertSame('Tom and Jerry', Str::apa('TOM AND JERRY'));
        $this->assertSame('Tom and Jerry', Str::apa('Tom And Jerry'));

        $this->assertSame('Back to the Future', Str::apa('back to the future'));
        $this->assertSame('Back to the Future', Str::apa('BACK TO THE FUTURE'));
        $this->assertSame('Back to the Future', Str::apa('Back To The Future'));

        $this->assertSame('This, Then That', Str::apa('this, then that'));
        $this->assertSame('This, Then That', Str::apa('THIS, THEN THAT'));
        $this->assertSame('This, Then That', Str::apa('This, Then That'));

        $this->assertSame('Bond. James Bond.', Str::apa('bond. james bond.'));
        $this->assertSame('Bond. James Bond.', Str::apa('BOND. JAMES BOND.'));
        $this->assertSame('Bond. James Bond.', Str::apa('Bond. James Bond.'));

        $this->assertSame('Self-Report', Str::apa('self-report'));
        $this->assertSame('Self-Report', Str::apa('Self-report'));
        $this->assertSame('Self-Report', Str::apa('SELF-REPORT'));

        $this->assertSame('On-Call Work', Str::apa('on-call work'));
        $this->assertSame('A Guide: On-Call Work', Str::apa('a guide: on-call work'));
        $this->assertSame('A Guide to on-Call Work', Str::apa('a guide to on-call work'));

        $this->assertSame('As the World Turns, So Are the Days of Our Lives', Str::apa('as the world turns, so are the days of our lives'));
        $this->assertSame('As the World Turns, So Are the Days of Our Lives', Str::apa('AS THE WORLD TURNS, SO ARE THE DAYS OF OUR LIVES'));
        $this->assertSame('As the World Turns, So Are the Days of Our Lives', Str::apa('As The World Turns, So Are The Days Of Our Lives'));

        $this->assertSame('To Kill a Mockingbird', Str::apa('to kill a mockingbird'));
        $this->assertSame('To Kill a Mockingbird', Str::apa('TO KILL A MOCKINGBIRD'));
        $this->assertSame('To Kill a Mockingbird', Str::apa('To Kill A Mockingbird'));

        $this->assertSame('Être Écrivain Commence par Être un Lecteur.', Str::apa('Être écrivain commence par être un lecteur.'));
        $this->assertSame('Être Écrivain Commence par Être un Lecteur.', Str::apa('Être Écrivain Commence par Être un Lecteur.'));
        $this->assertSame('Être Écrivain Commence par Être un Lecteur.', Str::apa('ÊTRE ÉCRIVAIN COMMENCE PAR ÊTRE UN LECTEUR.'));

        $this->assertSame("C'est-à-Dire.", Str::apa("c'est-à-dire."));
        $this->assertSame("C'est-à-Dire.", Str::apa("C'est-à-Dire."));
        $this->assertSame("C'est-à-Dire.", Str::apa("C'EsT-À-DIRE."));

        $this->assertSame('Устное Слово – Не Воробей. Как Только Он Вылетит, Его Не Поймаешь.', Str::apa('устное слово – не воробей. как только он вылетит, его не поймаешь.'));
        $this->assertSame('Устное Слово – Не Воробей. Как Только Он Вылетит, Его Не Поймаешь.', Str::apa('Устное Слово – Не Воробей. Как Только Он Вылетит, Его Не Поймаешь.'));
        $this->assertSame('Устное Слово – Не Воробей. Как Только Он Вылетит, Его Не Поймаешь.', Str::apa('УСТНОЕ СЛОВО – НЕ ВОРОБЕЙ. КАК ТОЛЬКО ОН ВЫЛЕТИТ, ЕГО НЕ ПОЙМАЕШЬ.'));

        $this->assertSame('❤ Multibyte ☆', Str::apa('❤ MULTIByte ☆'));

        $nbsp = chr(0xC2) . chr(0xA0);
        $this->assertSame('Hypervel Rocks!', Str::apa('Hypervel' . $nbsp . 'Rocks!'));
        $this->assertSame('Hypervel Rocks!', Str::apa('Hypervel' . $nbsp . 'rocks!'));
        $this->assertSame('Hypervel Rocks!', Str::apa('HYPERVEL' . $nbsp . 'ROCKS!'));

        $this->assertSame('The Lord of the Rings', Str::apa(' the lord of the rings'));
        $this->assertSame('The Lord of the Rings', Str::apa('the lord of the rings '));
        $this->assertSame('The Lord of the Rings', Str::apa(' the lord of the rings '));

        $this->assertSame('', Str::apa(''));
        $this->assertSame('   ', Str::apa('   '));
    }

    public function testStringWithoutWordsDoesntProduceError(): void
    {
        $nbsp = chr(0xC2) . chr(0xA0);
        $this->assertSame(' ', Str::words(' '));
        $this->assertEquals($nbsp, Str::words($nbsp));
        $this->assertSame('   ', Str::words('   '));
        $this->assertSame("\t\t\t", Str::words("\t\t\t"));
    }

    public function testStringAscii(): void
    {
        $this->assertSame('@', Str::ascii('@'));
        $this->assertSame('u', Str::ascii('ü'));
        $this->assertSame('', Str::ascii(''));
        $this->assertSame('a!2e', Str::ascii('a!2ë'));
    }

    public function testStringAsciiWithSpecificLocale(): void
    {
        $this->assertSame('h H sht Sht a A ia yo', Str::ascii('х Х щ Щ ъ Ъ иа йо', 'bg'));
        $this->assertSame('ae oe ue Ae Oe Ue', Str::ascii('ä ö ü Ä Ö Ü', 'de'));
    }

    public function testStartsWith(): void
    {
        $this->assertTrue(Str::startsWith('jason', 'jas'));
        $this->assertTrue(Str::startsWith('jason', 'jason'));
        $this->assertTrue(Str::startsWith('jason', ['jas']));
        $this->assertTrue(Str::startsWith('jason', ['day', 'jas']));
        $this->assertTrue(Str::startsWith('jason', collect(['day', 'jas'])));
        $this->assertFalse(Str::startsWith('jason', 'day'));
        $this->assertFalse(Str::startsWith('jason', ['day']));
        $this->assertFalse(Str::startsWith('jason', null));
        $this->assertFalse(Str::startsWith('jason', [null]));
        $this->assertFalse(Str::startsWith('0123', [null]));
        $this->assertTrue(Str::startsWith('0123', 0));
        $this->assertFalse(Str::startsWith('jason', 'J'));
        $this->assertFalse(Str::startsWith('jason', ''));
        $this->assertFalse(Str::startsWith('', ''));
        $this->assertFalse(Str::startsWith('7', ' 7'));
        $this->assertTrue(Str::startsWith('7a', '7'));
        $this->assertTrue(Str::startsWith('7a', 7));
        $this->assertTrue(Str::startsWith('7.12a', 7.12));
        $this->assertFalse(Str::startsWith('7.12a', 7.13));
        $this->assertTrue(Str::startsWith(7.123, '7'));
        $this->assertTrue(Str::startsWith(7.123, '7.12'));
        $this->assertFalse(Str::startsWith(7.123, '7.13'));
        $this->assertFalse(Str::startsWith(null, 'Marc'));
        // Test for multibyte string support
        $this->assertTrue(Str::startsWith('Jönköping', 'Jö'));
        $this->assertTrue(Str::startsWith('Malmö', 'Malmö'));
        $this->assertFalse(Str::startsWith('Jönköping', 'Jonko'));
        $this->assertFalse(Str::startsWith('Malmö', 'Malmo'));
        $this->assertTrue(Str::startsWith('你好', '你'));
        $this->assertFalse(Str::startsWith('你好', '好'));
        $this->assertFalse(Str::startsWith('你好', 'a'));
    }

    public function testDoesntStartWith(): void
    {
        $this->assertFalse(Str::doesntStartWith('jason', 'jas'));
        $this->assertFalse(Str::doesntStartWith('jason', 'jason'));
        $this->assertFalse(Str::doesntStartWith('jason', ['jas']));
        $this->assertFalse(Str::doesntStartWith('jason', ['day', 'jas']));
        $this->assertFalse(Str::doesntStartWith('jason', collect(['day', 'jas'])));
        $this->assertTrue(Str::doesntStartWith('jason', 'day'));
        $this->assertTrue(Str::doesntStartWith('jason', ['day']));
        $this->assertTrue(Str::doesntStartWith('jason', null));
        $this->assertTrue(Str::doesntStartWith('jason', [null]));
        $this->assertTrue(Str::doesntStartWith('0123', [null]));
        $this->assertFalse(Str::doesntStartWith('0123', 0));
        $this->assertTrue(Str::doesntStartWith('jason', 'J'));
        $this->assertTrue(Str::doesntStartWith('jason', ''));
        $this->assertTrue(Str::doesntStartWith('', ''));
        $this->assertTrue(Str::doesntStartWith('7', ' 7'));
        $this->assertFalse(Str::doesntStartWith('7a', '7'));
        $this->assertFalse(Str::doesntStartWith('7a', 7));
        $this->assertFalse(Str::doesntStartWith('7.12a', 7.12));
        $this->assertTrue(Str::doesntStartWith('7.12a', 7.13));
        $this->assertFalse(Str::doesntStartWith(7.123, '7'));
        $this->assertFalse(Str::doesntStartWith(7.123, '7.12'));
        $this->assertTrue(Str::doesntStartWith(7.123, '7.13'));
        $this->assertTrue(Str::doesntStartWith(null, 'Marc'));
        // Test for multibyte string support
        $this->assertFalse(Str::doesntStartWith('Jönköping', 'Jö'));
        $this->assertFalse(Str::doesntStartWith('Malmö', 'Malmö'));
        $this->assertTrue(Str::doesntStartWith('Jönköping', 'Jonko'));
        $this->assertTrue(Str::doesntStartWith('Malmö', 'Malmo'));
        $this->assertFalse(Str::doesntStartWith('你好', '你'));
        $this->assertTrue(Str::doesntStartWith('你好', '好'));
        $this->assertTrue(Str::doesntStartWith('你好', 'a'));
    }

    public function testEndsWith(): void
    {
        $this->assertTrue(Str::endsWith('jason', 'on'));
        $this->assertTrue(Str::endsWith('jason', 'jason'));
        $this->assertTrue(Str::endsWith('jason', ['on']));
        $this->assertTrue(Str::endsWith('jason', ['no', 'on']));
        $this->assertTrue(Str::endsWith('jason', collect(['no', 'on'])));
        $this->assertFalse(Str::endsWith('jason', 'no'));
        $this->assertFalse(Str::endsWith('jason', ['no']));
        $this->assertFalse(Str::endsWith('jason', ''));
        $this->assertFalse(Str::endsWith('', ''));
        $this->assertFalse(Str::endsWith('jason', [null]));
        $this->assertFalse(Str::endsWith('jason', null));
        $this->assertFalse(Str::endsWith('jason', 'N'));
        $this->assertFalse(Str::endsWith('7', ' 7'));
        $this->assertTrue(Str::endsWith('a7', '7'));
        $this->assertTrue(Str::endsWith('a7', 7));
        $this->assertTrue(Str::endsWith('a7.12', 7.12));
        $this->assertFalse(Str::endsWith('a7.12', 7.13));
        $this->assertTrue(Str::endsWith(0.27, '7'));
        $this->assertTrue(Str::endsWith(0.27, '0.27'));
        $this->assertFalse(Str::endsWith(0.27, '8'));
        $this->assertFalse(Str::endsWith(null, 'Marc'));
        $this->assertTrue(Str::endsWith('foobar', new class {
            /**
             * Return the suffix.
             */
            public function __toString(): string
            {
                return 'bar';
            }
        }));
        // Test for multibyte string support
        $this->assertTrue(Str::endsWith('Jönköping', 'öping'));
        $this->assertTrue(Str::endsWith('Malmö', 'mö'));
        $this->assertFalse(Str::endsWith('Jönköping', 'oping'));
        $this->assertFalse(Str::endsWith('Malmö', 'mo'));
        $this->assertTrue(Str::endsWith('你好', '好'));
        $this->assertFalse(Str::endsWith('你好', '你'));
        $this->assertFalse(Str::endsWith('你好', 'a'));
    }

    public function testDoesntEndWith(): void
    {
        $this->assertFalse(Str::doesntEndWith('jason', 'on'));
        $this->assertFalse(Str::doesntEndWith('jason', 'jason'));
        $this->assertFalse(Str::doesntEndWith('jason', ['on']));
        $this->assertFalse(Str::doesntEndWith('jason', ['no', 'on']));
        $this->assertFalse(Str::doesntEndWith('jason', collect(['no', 'on'])));
        $this->assertTrue(Str::doesntEndWith('jason', 'no'));
        $this->assertTrue(Str::doesntEndWith('jason', ['no']));
        $this->assertTrue(Str::doesntEndWith('jason', ''));
        $this->assertTrue(Str::doesntEndWith('', ''));
        $this->assertTrue(Str::doesntEndWith('jason', [null]));
        $this->assertTrue(Str::doesntEndWith('jason', null));
        $this->assertTrue(Str::doesntEndWith('jason', 'N'));
        $this->assertTrue(Str::doesntEndWith('7', ' 7'));
        $this->assertFalse(Str::doesntEndWith('a7', '7'));
        $this->assertFalse(Str::doesntEndWith('a7', 7));
        $this->assertFalse(Str::doesntEndWith('a7.12', 7.12));
        $this->assertTrue(Str::doesntEndWith('a7.12', 7.13));
        $this->assertFalse(Str::doesntEndWith(0.27, '7'));
        $this->assertFalse(Str::doesntEndWith(0.27, '0.27'));
        $this->assertTrue(Str::doesntEndWith(0.27, '8'));
        $this->assertTrue(Str::doesntEndWith(null, 'Marc'));
        $this->assertFalse(Str::doesntEndWith('foobar', new class {
            /**
             * Return the suffix.
             */
            public function __toString(): string
            {
                return 'bar';
            }
        }));
        // Test for multibyte string support
        $this->assertFalse(Str::doesntEndWith('Jönköping', 'öping'));
        $this->assertFalse(Str::doesntEndWith('Malmö', 'mö'));
        $this->assertTrue(Str::doesntEndWith('Jönköping', 'oping'));
        $this->assertTrue(Str::doesntEndWith('Malmö', 'mo'));
        $this->assertFalse(Str::doesntEndWith('你好', '好'));
        $this->assertTrue(Str::doesntEndWith('你好', '你'));
        $this->assertTrue(Str::doesntEndWith('你好', 'a'));
    }

    public function testStrExcerpt(): void
    {
        $this->assertSame('...is a beautiful morn...', Str::excerpt('This is a beautiful morning', 'beautiful', ['radius' => 5]));
        $this->assertSame('This is a...', Str::excerpt('This is a beautiful morning', 'this', ['radius' => 5]));
        $this->assertSame('...iful morning', Str::excerpt('This is a beautiful morning', 'morning', ['radius' => 5]));
        $this->assertNull(Str::excerpt('This is a beautiful morning', 'day'));
        $this->assertSame('...is a beautiful! mor...', Str::excerpt('This is a beautiful! morning', 'Beautiful', ['radius' => 5]));
        $this->assertSame('...is a beautiful? mor...', Str::excerpt('This is a beautiful? morning', 'beautiful', ['radius' => 5]));
        $this->assertSame('', Str::excerpt('', '', ['radius' => 0]));
        $this->assertSame('a', Str::excerpt('a', 'a', ['radius' => 0]));
        $this->assertSame('...b...', Str::excerpt('abc', 'B', ['radius' => 0]));
        $this->assertSame('abc', Str::excerpt('abc', 'b', ['radius' => 1]));
        $this->assertSame('abc...', Str::excerpt('abcd', 'b', ['radius' => 1]));
        $this->assertSame('...abc', Str::excerpt('zabc', 'b', ['radius' => 1]));
        $this->assertSame('...abc...', Str::excerpt('zabcd', 'b', ['radius' => 1]));
        $this->assertSame('zabcd', Str::excerpt('zabcd', 'b', ['radius' => 2]));
        $this->assertSame('zabcd', Str::excerpt('  zabcd  ', 'b', ['radius' => 4]));
        $this->assertSame('...abc...', Str::excerpt('z  abc  d', 'b', ['radius' => 1]));
        $this->assertSame('[...]is a beautiful morn[...]', Str::excerpt('This is a beautiful morning', 'beautiful', ['omission' => '[...]', 'radius' => 5]));
        $this->assertSame(
            'This is the ultimate supercalifragilisticexpialidocious very looooooooooooooooooong looooooooooooong beautiful morning with amazing sunshine and awesome tempera[...]',
            Str::excerpt(
                'This is the ultimate supercalifragilisticexpialidocious very looooooooooooooooooong looooooooooooong beautiful morning with amazing sunshine and awesome temperatures. So what are you gonna do about it?',
                'very',
                ['omission' => '[...]'],
            )
        );

        $this->assertSame('...y...', Str::excerpt('taylor', 'y', ['radius' => 0]));
        $this->assertSame('...ayl...', Str::excerpt('taylor', 'Y', ['radius' => 1]));
        $this->assertSame('<div> The article description </div>', Str::excerpt('<div> The article description </div>', 'article'));
        $this->assertSame('...The article desc...', Str::excerpt('<div> The article description </div>', 'article', ['radius' => 5]));
        $this->assertSame('The article description', Str::excerpt(strip_tags('<div> The article description </div>'), 'article'));
        $this->assertSame('', Str::excerpt(null));
        $this->assertSame('', Str::excerpt(''));
        $this->assertSame('', Str::excerpt(null, ''));
        $this->assertSame('T...', Str::excerpt('The article description', null, ['radius' => 1]));
        $this->assertSame('The arti...', Str::excerpt('The article description', '', ['radius' => 8]));
        $this->assertSame('', Str::excerpt(' '));
        $this->assertSame('The arti...', Str::excerpt('The article description', ' ', ['radius' => 4]));
        $this->assertSame('...cle description', Str::excerpt('The article description', 'description', ['radius' => 4]));
        $this->assertSame('T...', Str::excerpt('The article description', 'T', ['radius' => 0]));
        $this->assertSame('What i?', Str::excerpt('What is the article?', 'What', ['radius' => 2, 'omission' => '?']));

        $this->assertSame('...ö - 二 sān 大åè...', Str::excerpt('åèö - 二 sān 大åèö', '二 sān', ['radius' => 4]));
        $this->assertSame('åèö - 二...', Str::excerpt('åèö - 二 sān 大åèö', 'åèö', ['radius' => 4]));
        $this->assertSame('åèö - 二 sān 大åèö', Str::excerpt('åèö - 二 sān 大åèö', 'åèö - 二 sān 大åèö', ['radius' => 4]));
        $this->assertSame('åèö - 二 sān 大åèö', Str::excerpt('åèö - 二 sān 大åèö', 'åèö - 二 sān 大åèö', ['radius' => 4]));
        $this->assertSame('...༼...', Str::excerpt('㏗༼㏗', '༼', ['radius' => 0]));
        $this->assertSame('...༼...', Str::excerpt('㏗༼㏗', '༼', ['radius' => 0]));
        $this->assertSame('...ocê e...', Str::excerpt('Como você está', 'ê', ['radius' => 2]));
        $this->assertSame('...ocê e...', Str::excerpt('Como você está', 'Ê', ['radius' => 2]));
        $this->assertSame('João...', Str::excerpt('João Antônio ', 'jo', ['radius' => 2]));
        $this->assertSame('João Antô...', Str::excerpt('João Antônio', 'JOÃO', ['radius' => 5]));
        $this->assertNull(Str::excerpt('', '/'));
    }

    public function testStrBefore(): void
    {
        $this->assertSame('han', Str::before('hannah', 'nah'));
        $this->assertSame('ha', Str::before('hannah', 'n'));
        $this->assertSame('ééé ', Str::before('ééé hannah', 'han'));
        $this->assertSame('hannah', Str::before('hannah', 'xxxx'));
        $this->assertSame('hannah', Str::before('hannah', ''));
        $this->assertSame('han', Str::before('han0nah', '0'));
        $this->assertSame('han', Str::before('han0nah', 0));
        $this->assertSame('han', Str::before('han2nah', 2));
        $this->assertSame('', Str::before('', ''));
        $this->assertSame('', Str::before('', 'a'));
        $this->assertSame('', Str::before('a', 'a'));
        $this->assertSame('foo', Str::before('foo@bar.com', '@'));
        $this->assertSame('foo', Str::before('foo@@bar.com', '@'));
        $this->assertSame('', Str::before('@foo@bar.com', '@'));
    }

    public function testStrBeforeLast(): void
    {
        $this->assertSame('yve', Str::beforeLast('yvette', 'tte'));
        $this->assertSame('yvet', Str::beforeLast('yvette', 't'));
        $this->assertSame('ééé ', Str::beforeLast('ééé yvette', 'yve'));
        $this->assertSame('', Str::beforeLast('yvette', 'yve'));
        $this->assertSame('yvette', Str::beforeLast('yvette', 'xxxx'));
        $this->assertSame('yvette', Str::beforeLast('yvette', ''));
        $this->assertSame('yv0et', Str::beforeLast('yv0et0te', '0'));
        $this->assertSame('yv0et', Str::beforeLast('yv0et0te', 0));
        $this->assertSame('yv2et', Str::beforeLast('yv2et2te', 2));
        $this->assertSame('', Str::beforeLast('', 'test'));
        $this->assertSame('', Str::beforeLast('yvette', 'yvette'));
        $this->assertSame('hypervel', Str::beforeLast('hypervel framework', ' '));
        $this->assertSame('yvette', Str::beforeLast("yvette\tyv0et0te", "\t"));
    }

    public function testStringBoundariesRespectInternalEncoding(): void
    {
        $encoding = mb_internal_encoding();

        try {
            mb_internal_encoding('SJIS');

            $subject = mb_convert_encoding('日本語と日本語', 'SJIS', 'UTF-8');
            $search = mb_convert_encoding('日本', 'SJIS', 'UTF-8');
            $wrapper = mb_convert_encoding('語', 'SJIS', 'UTF-8');
            $wrapped = mb_convert_encoding('語日本語', 'SJIS', 'UTF-8');

            $this->assertSame(mb_convert_encoding('日本語と', 'SJIS', 'UTF-8'), Str::beforeLast($subject, $search));
            $this->assertSame($wrapper, Str::afterLast($subject, $search));
            $this->assertSame($search, Str::unwrap($wrapped, $wrapper));

            // 表 ends with byte 0x5c in SJIS, but contains no backslash character.
            $leadingSubject = mb_convert_encoding('表計算', 'SJIS', 'UTF-8');
            $trailingSubject = mb_convert_encoding('計算表', 'SJIS', 'UTF-8');

            $this->assertSame($leadingSubject, Str::afterLast($leadingSubject, '\\'));
            $this->assertSame($trailingSubject, Str::chopEnd($trailingSubject, '\\'));
            $this->assertSame($trailingSubject, Str::unwrap($trailingSubject, '\\'));
            $this->assertSame($trailingSubject, Str::chopEnd($trailingSubject . '\\', '\\'));
            $this->assertSame($trailingSubject, Str::unwrap($trailingSubject . '\\', '\\'));
            $this->assertSame(
                mb_convert_encoding('計算', 'SJIS', 'UTF-8'),
                Str::chopEnd($trailingSubject, ['\\', mb_convert_encoding('表', 'SJIS', 'UTF-8')]),
            );
        } finally {
            mb_internal_encoding($encoding);
        }
    }

    public function testStrBetween(): void
    {
        $this->assertSame('abc', Str::between('abc', '', 'c'));
        $this->assertSame('abc', Str::between('abc', 'a', ''));
        $this->assertSame('abc', Str::between('abc', '', ''));
        $this->assertSame('b', Str::between('abc', 'a', 'c'));
        $this->assertSame('b', Str::between('dddabc', 'a', 'c'));
        $this->assertSame('b', Str::between('abcddd', 'a', 'c'));
        $this->assertSame('b', Str::between('dddabcddd', 'a', 'c'));
        $this->assertSame('nn', Str::between('hannah', 'ha', 'ah'));
        $this->assertSame('a]ab[b', Str::between('[a]ab[b]', '[', ']'));
        $this->assertSame('foo', Str::between('foofoobar', 'foo', 'bar'));
        $this->assertSame('bar', Str::between('foobarbar', 'foo', 'bar'));
        $this->assertSame('234', Str::between('12345', 1, 5));
        $this->assertSame('45', Str::between('123456789', '123', '6789'));
        $this->assertSame('nothing', Str::between('nothing', 'foo', 'bar'));
    }

    public function testStrBetweenFirst(): void
    {
        $this->assertSame('abc', Str::betweenFirst('abc', '', 'c'));
        $this->assertSame('abc', Str::betweenFirst('abc', 'a', ''));
        $this->assertSame('abc', Str::betweenFirst('abc', '', ''));
        $this->assertSame('b', Str::betweenFirst('abc', 'a', 'c'));
        $this->assertSame('b', Str::betweenFirst('dddabc', 'a', 'c'));
        $this->assertSame('b', Str::betweenFirst('abcddd', 'a', 'c'));
        $this->assertSame('b', Str::betweenFirst('dddabcddd', 'a', 'c'));
        $this->assertSame('nn', Str::betweenFirst('hannah', 'ha', 'ah'));
        $this->assertSame('a', Str::betweenFirst('[a]ab[b]', '[', ']'));
        $this->assertSame('foo', Str::betweenFirst('foofoobar', 'foo', 'bar'));
        $this->assertSame('', Str::betweenFirst('foobarbar', 'foo', 'bar'));
    }

    public function testStrAfter(): void
    {
        $this->assertSame('nah', Str::after('hannah', 'han'));
        $this->assertSame('nah', Str::after('hannah', 'n'));
        $this->assertSame('nah', Str::after('ééé hannah', 'han'));
        $this->assertSame('hannah', Str::after('hannah', 'xxxx'));
        $this->assertSame('hannah', Str::after('hannah', ''));
        $this->assertSame('nah', Str::after('han0nah', '0'));
        $this->assertSame('nah', Str::after('han0nah', 0));
        $this->assertSame('nah', Str::after('han2nah', 2));
    }

    public function testStrAfterLast(): void
    {
        $this->assertSame('tte', Str::afterLast('yvette', 'yve'));
        $this->assertSame('e', Str::afterLast('yvette', 't'));
        $this->assertSame('e', Str::afterLast('ééé yvette', 't'));
        $this->assertSame('', Str::afterLast('yvette', 'tte'));
        $this->assertSame('yvette', Str::afterLast('yvette', 'xxxx'));
        $this->assertSame('yvette', Str::afterLast('yvette', ''));
        $this->assertSame('te', Str::afterLast('yv0et0te', '0'));
        $this->assertSame('te', Str::afterLast('yv0et0te', 0));
        $this->assertSame('te', Str::afterLast('yv2et2te', 2));
        $this->assertSame('foo', Str::afterLast('----foo', '---'));
        // Test with multibyte characters in search string
        $this->assertSame('', Str::afterLast('café au café', 'café'));
        $this->assertSame('', Str::afterLast('こんにちは世界こんにちは', 'こんにちは'));
    }

    #[DataProvider('strContainsProvider')]
    public function testStrContains(string $haystack, string|iterable $needles, bool $expected, bool $ignoreCase = false): void
    {
        $this->assertEquals($expected, Str::contains($haystack, $needles, $ignoreCase));
    }

    public static function strContainsProvider(): array
    {
        return [
            ['Taylor', 'ylo', true, true],
            ['Taylor', 'ylo', true, false],
            ['Taylor', 'taylor', true, true],
            ['Taylor', 'taylor', false, false],
            ['Taylor', ['ylo'], true, true],
            ['Taylor', ['ylo'], true, false],
            ['Taylor', ['xxx', 'ylo'], true, true],
            ['Taylor', collect(['xxx', 'ylo']), true, true],
            ['Taylor', ['xxx', 'ylo'], true, false],
            ['Taylor', 'xxx', false],
            ['Taylor', ['xxx'], false],
            ['Taylor', '', false],
            ['', '', false],
        ];
    }

    #[DataProvider('strContainsAllProvider')]
    public function testStrContainsAll(string $haystack, iterable $needles, bool $expected, bool $ignoreCase = false): void
    {
        $this->assertEquals($expected, Str::containsAll($haystack, $needles, $ignoreCase));
    }

    /**
     * Provide strings and needles for complete substring matching.
     */
    public static function strContainsAllProvider(): array
    {
        return [
            ['Taylor Otwell', ['taylor', 'otwell'], false, false],
            ['Taylor Otwell', ['taylor', 'otwell'], true, true],
            ['Taylor Otwell', ['taylor'], false, false],
            ['Taylor Otwell', ['taylor'], true, true],
            ['Taylor Otwell', ['taylor', 'xxx'], false, false],
            ['Taylor Otwell', ['taylor', 'xxx'], false, true],
            ['Taylor Otwell', [], false, false],
        ];
    }

    #[DataProvider('strDoesntContainProvider')]
    public function testStrDoesntContain(string $haystack, string|iterable $needles, bool $expected, bool $ignoreCase = false): void
    {
        $this->assertEquals($expected, Str::doesntContain($haystack, $needles, $ignoreCase));
    }

    public static function strDoesntContainProvider(): array
    {
        return [
            ['Tar', 'ylo', true, true],
        ];
    }

    public function testConvertCase(): void
    {
        // Upper Case Conversion
        $this->assertSame('HELLO', Str::convertCase('hello', MB_CASE_UPPER));
        $this->assertSame('WORLD', Str::convertCase('WORLD', MB_CASE_UPPER));

        // Lower Case Conversion
        $this->assertSame('hello', Str::convertCase('HELLO', MB_CASE_LOWER));
        $this->assertSame('world', Str::convertCase('WORLD', MB_CASE_LOWER));

        // Case Folding
        $this->assertSame('hello', Str::convertCase('HeLLo', MB_CASE_FOLD));
        $this->assertSame('world', Str::convertCase('WoRLD', MB_CASE_FOLD));

        // Multi-byte String
        $this->assertSame('ÜÖÄ', Str::convertCase('üöä', MB_CASE_UPPER, 'UTF-8'));
        $this->assertSame('üöä', Str::convertCase('ÜÖÄ', MB_CASE_LOWER, 'UTF-8'));

        // Unsupported Mode
        $this->expectException(ValueError::class);
        Str::convertCase('Hello', -1);
    }

    public function testDedup(): void
    {
        $this->assertSame(' hypervel php framework ', Str::deduplicate(' hypervel   php  framework '));
        $this->assertSame('what', Str::deduplicate('whaaat', 'a'));
        $this->assertSame('/some/odd/path/', Str::deduplicate('/some//odd//path/', '/'));
        $this->assertSame('ムだム', Str::deduplicate('ムだだム', 'だ'));
        $this->assertSame(' hypervel forever ', Str::deduplicate(' hypervell    foreverrr  ', [' ', 'l', 'r']));
    }

    public function testParseCallback(): void
    {
        $this->assertEquals(['Class', 'method'], Str::parseCallback('Class@method'));
        $this->assertEquals(['Class', 'method'], Str::parseCallback('Class@method', 'foo'));
        $this->assertEquals(['Class', 'foo'], Str::parseCallback('Class', 'foo'));
        $this->assertEquals(['Class', null], Str::parseCallback('Class'));

        $this->assertEquals(["Class@anonymous\0/hypervel/382.php:8$2ec", 'method'], Str::parseCallback("Class@anonymous\0/hypervel/382.php:8$2ec@method"));
        $this->assertEquals(["Class@anonymous\0/hypervel/382.php:8$2ec", 'method'], Str::parseCallback("Class@anonymous\0/hypervel/382.php:8$2ec@method", 'foo'));
        $this->assertEquals(["Class@anonymous\0/hypervel/382.php:8$2ec", 'foo'], Str::parseCallback("Class@anonymous\0/hypervel/382.php:8$2ec", 'foo'));
        $this->assertEquals(["Class@anonymous\0/hypervel/382.php:8$2ec", null], Str::parseCallback("Class@anonymous\0/hypervel/382.php:8$2ec"));
    }

    public function testSlug(): void
    {
        $this->assertSame('hello-world', Str::slug('hello world'));
        $this->assertSame('hello-world', Str::slug('hello-world'));
        $this->assertSame('hello-world', Str::slug('hello_world'));
        $this->assertSame('hello_world', Str::slug('hello_world', '_'));
        $this->assertSame('user-at-host', Str::slug('user@host'));
        $this->assertSame('سلام-دنیا', Str::slug('سلام دنیا', '-', null));
        $this->assertSame('sometext', Str::slug('some text', ''));
        $this->assertSame('', Str::slug('', ''));
        $this->assertSame('', Str::slug(''));
        $this->assertSame('bsm-allah', Str::slug('بسم الله', '-', 'en', ['allh' => 'allah']));
        $this->assertSame('500-dollar-bill', Str::slug('500$ bill', '-', 'en', ['$' => 'dollar']));
        $this->assertSame('500-dollar-bill', Str::slug('500--$----bill', '-', 'en', ['$' => 'dollar']));
        $this->assertSame('500-dollar-bill', Str::slug('500-$-bill', '-', 'en', ['$' => 'dollar']));
        $this->assertSame('500-dollar-bill', Str::slug('500$--bill', '-', 'en', ['$' => 'dollar']));
        $this->assertSame('500-dollar-bill', Str::slug('500-$--bill', '-', 'en', ['$' => 'dollar']));
        $this->assertSame('أحمد-في-المدرسة', Str::slug('أحمد@المدرسة', '-', null, ['@' => 'في']));
    }

    public function testStrStart(): void
    {
        $this->assertSame('/test/string', Str::start('test/string', '/'));
        $this->assertSame('/test/string', Str::start('/test/string', '/'));
        $this->assertSame('/test/string', Str::start('//test/string', '/'));
        $this->assertSame('test/string', Str::start('test/string', ''));
        $this->assertSame('', Str::start('', ''));
    }

    public function testFlushCache(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Str::flushCache() is not implemented in Hypervel because Str casing caches are intentionally not used. Use StrCache for persistent casing caching.');

        Str::flushCache();
    }

    public function testFinish(): void
    {
        $this->assertSame('abbc', Str::finish('ab', 'bc'));
        $this->assertSame('abbc', Str::finish('abbcbc', 'bc'));
        $this->assertSame('abcbbc', Str::finish('abcbbcbc', 'bc'));
        $this->assertSame('test/string/', Str::finish('test/string', '/'));
        $this->assertSame('test/string/', Str::finish('test/string/', '/'));
        $this->assertSame('test/string/', Str::finish('test/string//', '/'));
        $this->assertSame('test/string', Str::finish('test/string', ''));
        $this->assertSame('', Str::finish('', ''));
    }

    public function testWrap(): void
    {
        $this->assertSame('"value"', Str::wrap('value', '"'));
        $this->assertSame('foo-bar-baz', Str::wrap('-bar-', 'foo', 'baz'));
    }

    public function testWrapEdgeCases(): void
    {
        $this->assertSame('[]mid[]', Str::wrap('mid', '[]'));
        $this->assertSame('(mid', Str::wrap('mid', '(', ''));
        $this->assertSame('<mid<', Str::wrap('mid', '<'));
        $this->assertSame('value', Str::wrap('value', ''));
        $this->assertSame('[][]', Str::wrap('', '[]'));
        $this->assertSame('«値»', Str::wrap('値', '«', '»'));
        $this->assertSame('🧪X🧪', Str::wrap('X', '🧪'));
    }

    public function testUnwrap(): void
    {
        $this->assertSame('value', Str::unwrap('"value"', '"'));
        $this->assertSame('value', Str::unwrap('"value', '"'));
        $this->assertSame('value', Str::unwrap('value"', '"'));
        $this->assertSame('bar', Str::unwrap('foo-bar-baz', 'foo-', '-baz'));
        $this->assertSame('some: "json"', Str::unwrap('{some: "json"}', '{', '}'));
    }

    public function testIs(): void
    {
        $this->assertTrue(Str::is('/', '/'));
        $this->assertFalse(Str::is('/', ' /'));
        $this->assertFalse(Str::is('/', '/a'));
        $this->assertTrue(Str::is('foo/*', 'foo/bar/baz'));

        $this->assertTrue(Str::is('*@*', 'App\Class@method'));
        $this->assertTrue(Str::is('*@*', 'app\Class@'));
        $this->assertTrue(Str::is('*@*', '@method'));

        // is case sensitive
        $this->assertFalse(Str::is('*BAZ*', 'foo/bar/baz'));
        $this->assertFalse(Str::is('*FOO*', 'foo/bar/baz'));
        $this->assertFalse(Str::is('A', 'a'));

        // is not case sensitive
        $this->assertTrue(Str::is('A', 'a', true));
        $this->assertTrue(Str::is('*BAZ*', 'foo/bar/baz', true));
        $this->assertTrue(Str::is(['A*', 'B*'], 'a/', true));
        $this->assertFalse(Str::is(['A*', 'B*'], 'f/', true));
        $this->assertTrue(Str::is('FOO', 'foo', true));
        $this->assertTrue(Str::is('*FOO*', 'foo/bar/baz', true));
        $this->assertTrue(Str::is('foo/*', 'FOO/bar', true));
        $this->assertTrue(Str::is('Σ', 'ς', true));

        // Accepts array of patterns
        $this->assertTrue(Str::is(['a*', 'b*'], 'a/'));
        $this->assertTrue(Str::is(['a*', 'b*'], 'b/'));
        $this->assertFalse(Str::is(['a*', 'b*'], 'f/'));

        // numeric values and patterns
        $this->assertFalse(Str::is(['a*', 'b*'], 123));
        $this->assertTrue(Str::is(['*2*', 'b*'], 11211));

        $this->assertTrue(Str::is('*/foo', 'blah/baz/foo'));

        $valueObject = new StringableObjectStub('foo/bar/baz');
        $patternObject = new StringableObjectStub('foo/*');

        $this->assertTrue(Str::is('foo/bar/baz', $valueObject));
        $this->assertTrue(Str::is($patternObject, $valueObject));

        // empty patterns
        $this->assertFalse(Str::is([], 'test'));

        $this->assertFalse(Str::is('', 0));
        $this->assertFalse(Str::is([null], 0));
        $this->assertTrue(Str::is([null], null));
    }

    public function testIsWithMultilineStrings(): void
    {
        $this->assertFalse(Str::is('/', "/\n"));
        $this->assertTrue(Str::is('/*', "/\n"));
        $this->assertTrue(Str::is('*/*', "/\n"));
        $this->assertTrue(Str::is('*/*', "\n/\n"));

        $this->assertTrue(Str::is('*', "\n"));
        $this->assertTrue(Str::is('*', "\n\n"));
        $this->assertFalse(Str::is('', "\n"));
        $this->assertFalse(Str::is('', "\n\n"));

        $multilineValue = <<<'VALUE'
        <?php

        namespace Illuminate\Tests\Support;

        use Exception;
        VALUE;

        $this->assertTrue(Str::is($multilineValue, $multilineValue));
        $this->assertTrue(Str::is('*', $multilineValue));
        $this->assertTrue(Str::is('*namespace Illuminate\Tests\*', $multilineValue));
        $this->assertFalse(Str::is('namespace Illuminate\Tests\*', $multilineValue));
        $this->assertFalse(Str::is('*namespace Illuminate\Tests', $multilineValue));
        $this->assertTrue(Str::is('<?php*', $multilineValue));
        $this->assertTrue(Str::is('<?php*namespace Illuminate\Tests\*', $multilineValue));
        $this->assertFalse(Str::is('use Exception;', $multilineValue));
        $this->assertFalse(Str::is('use Exception;*', $multilineValue));
        $this->assertTrue(Str::is('*use Exception;', $multilineValue));

        $this->assertTrue(Str::is("<?php\n\nnamespace Illuminate\\Tests\\*", $multilineValue));

        $this->assertTrue(Str::is(<<<'PATTERN'
        <?php
        *
        namespace Illuminate\Tests\*
        PATTERN, $multilineValue));

        $this->assertTrue(Str::is(<<<'PATTERN'
        <?php

        namespace Illuminate\Tests\*
        PATTERN, $multilineValue));
    }

    public function testIsUrl(): void
    {
        $this->assertTrue(Str::isUrl('https://hypervel.org'));
        $this->assertTrue(Str::isUrl('HTTPS://hypervel.org'));
        $this->assertTrue(Str::isUrl('http://localhost'));
        $this->assertTrue(Str::isUrl('http://l'));
        $this->assertTrue(Str::isUrl('http://l:8000'));
        $this->assertTrue(Str::isUrl('http://l:8000/path'));
        $this->assertTrue(Str::isUrl('http://a.b'));
        $this->assertTrue(Str::isUrl('http://sub.domain.com'));
        $this->assertTrue(Str::isUrl('http://my-site.com'));
        $this->assertTrue(Str::isUrl('https://example.com:8080/path?q=1#frag'));
        $this->assertTrue(Str::isUrl('https://xn--e1afmkfd.xn--p1ai'));
        $this->assertTrue(Str::isUrl('https://xn--e1afmkfd.xn--e1afmkfd.xn--p1ai'));
        $this->assertTrue(Str::isUrl('https://1.xn--e1afmkfd.xn--p1ai'));
        $this->assertTrue(Str::isUrl('coap+tcp://example.com'));
        $this->assertFalse(Str::isUrl('iris-beep://example.com'));
        $this->assertFalse(Str::isUrl("http\u{017F}://example.com"));
        $this->assertFalse(Str::isUrl('invalid url'));
        $this->assertFalse(Str::isUrl('http://.'));
        $this->assertFalse(Str::isUrl('http://...'));
        $this->assertFalse(Str::isUrl('http:///path'));
    }

    public function testIsUrlWithProtocolsThatContainRegexCharacters(): void
    {
        $this->assertTrue(Str::isUrl('git+https://github.com/hypervel/components.git', ['git+https']));
        $this->assertTrue(Str::isUrl('git+HTTPS://github.com/hypervel/components.git', ['git+https']));
        $this->assertFalse(Str::isUrl('gitttthttps://github.com/hypervel/components.git', ['git+https']));
        $this->assertFalse(Str::isUrl("git+http\u{017F}://github.com/hypervel/components.git", ['git+https']));
        $this->assertFalse(Str::isUrl("http\u{017F}://example.com", ['http', 'https']));
        $this->assertTrue(Str::isUrl('iris.beep://example.com', ['iris.beep']));
        $this->assertFalse(Str::isUrl('iris-beep://example.com', ['iris.beep']));
    }

    #[DataProvider('validUuidList')]
    public function testIsUuidWithValidUuid(string $uuid): void
    {
        $this->assertTrue(Str::isUuid($uuid));
    }

    public static function validUuidList(): array
    {
        return [
            ['a0a2a2d2-0b87-4a18-83f2-2529882be2de'],
            ['145a1e72-d11d-11e8-a8d5-f2801f1b9fd1'],
            ['00000000-0000-0000-0000-000000000000'],
            ['e60d3f48-95d7-4d8d-aad0-856f29a27da2'],
            ['ff6f8cb0-c57d-11e1-9b21-0800200c9a66'],
            ['ff6f8cb0-c57d-21e1-9b21-0800200c9a66'],
            ['ff6f8cb0-c57d-31e1-9b21-0800200c9a66'],
            ['ff6f8cb0-c57d-41e1-9b21-0800200c9a66'],
            ['ff6f8cb0-c57d-51e1-9b21-0800200c9a66'],
            ['FF6F8CB0-C57D-11E1-9B21-0800200C9A66'],
        ];
    }

    #[DataProvider('invalidUuidList')]
    public function testIsUuidWithInvalidUuid(string $uuid): void
    {
        $this->assertFalse(Str::isUuid($uuid));
    }

    public static function invalidUuidList(): array
    {
        return [
            ['not a valid uuid so we can test this'],
            ['zf6f8cb0-c57d-11e1-9b21-0800200c9a66'],
            ['145a1e72-d11d-11e8-a8d5-f2801f1b9fd1' . PHP_EOL],
            ['145a1e72-d11d-11e8-a8d5-f2801f1b9fd1 '],
            [' 145a1e72-d11d-11e8-a8d5-f2801f1b9fd1'],
            ['145a1e72-d11d-11e8-a8d5-f2z01f1b9fd1'],
            ['3f6f8cb0-c57d-11e1-9b21-0800200c9a6'],
            ['af6f8cb-c57d-11e1-9b21-0800200c9a66'],
            ['af6f8cb0c57d11e19b210800200c9a66'],
            ['ff6f8cb0-c57da-51e1-9b21-0800200c9a66'],
        ];
    }

    #[DataProvider('uuidVersionList')]
    public function testIsUuidWithVersion(string $uuid, int|string|null $version, bool $passes): void
    {
        $this->assertSame(Str::isUuid($uuid, $version), $passes);
    }

    public static function uuidVersionList(): array
    {
        return [
            ['00000000-0000-0000-0000-000000000000', null, true],
            ['00000000-0000-0000-0000-000000000000', 0, true],
            ['00000000-0000-0000-0000-000000000000', 1, false],
            ['00000000-0000-0000-0000-000000000000', 42, false],
            ['145a1e72-d11d-11e8-a8d5-f2801f1b9fd1', null, true],
            ['145a1e72-d11d-11e8-a8d5-f2801f1b9fd1', 1, true],
            ['145a1e72-d11d-11e8-a8d5-f2801f1b9fd1', 4, false],
            ['145a1e72-d11d-11e8-a8d5-f2801f1b9fd1', 42, false],
            ['ff6f8cb0-c57d-21e1-9b21-0800200c9a66', null, true],
            ['ff6f8cb0-c57d-21e1-9b21-0800200c9a66', 1, false],
            ['ff6f8cb0-c57d-21e1-9b21-0800200c9a66', 2, true],
            ['ff6f8cb0-c57d-21e1-9b21-0800200c9a66', 42, false],
            ['76a4ba72-cc4e-3e1d-b52d-856382f408c3', null, true],
            ['76a4ba72-cc4e-3e1d-b52d-856382f408c3', 1, false],
            ['76a4ba72-cc4e-3e1d-b52d-856382f408c3', 3, true],
            ['76a4ba72-cc4e-3e1d-b52d-856382f408c3', 42, false],
            ['a0a2a2d2-0b87-4a18-83f2-2529882be2de', null, true],
            ['a0a2a2d2-0b87-4a18-83f2-2529882be2de', 1, false],
            ['a0a2a2d2-0b87-4a18-83f2-2529882be2de', 4, true],
            ['a0a2a2d2-0b87-4a18-83f2-2529882be2de', 42, false],
            ['a0a2a2d2-0b87-4a18-03f2-2529882be2de', null, true],
            ['a0a2a2d2-0b87-4a18-03f2-2529882be2de', 4, false],
            ['A0A2A2D2-0B87-4A18-B3F2-2529882BE2DE', 4, true],
            ['d3b2b5a9-d433-5c58-b038-4fa13696e357', null, true],
            ['d3b2b5a9-d433-5c58-b038-4fa13696e357', 1, false],
            ['d3b2b5a9-d433-5c58-b038-4fa13696e357', 5, true],
            ['d3b2b5a9-d433-5c58-b038-4fa13696e357', 42, false],
            ['1ef97d97-b5ab-67d8-9f12-5600051f1387', null, true],
            ['1ef97d97-b5ab-67d8-9f12-5600051f1387', 1, false],
            ['1ef97d97-b5ab-67d8-9f12-5600051f1387', 6, true],
            ['1ef97d97-b5ab-67d8-9f12-5600051f1387', 42, false],
            ['0192e4b9-92eb-7aec-8707-1becfb1e3eb7', null, true],
            ['0192e4b9-92eb-7aec-8707-1becfb1e3eb7', 1, false],
            ['0192e4b9-92eb-7aec-8707-1becfb1e3eb7', 7, true],
            ['0192e4b9-92eb-7aec-8707-1becfb1e3eb7', 42, false],
            ['07e80a1f-1629-831f-811f-c595103c91b5', null, true],
            ['07e80a1f-1629-831f-811f-c595103c91b5', 1, false],
            ['07e80a1f-1629-831f-811f-c595103c91b5', 8, true],
            ['07e80a1f-1629-831f-811f-c595103c91b5', 42, false],
            ['FFFFFFFF-FFFF-FFFF-FFFF-FFFFFFFFFFFF', null, true],
            ['FFFFFFFF-FFFF-FFFF-FFFF-FFFFFFFFFFFF', 1, false],
            ['FFFFFFFF-FFFF-FFFF-FFFF-FFFFFFFFFFFF', 42, false],
            ['FFFFFFFF-FFFF-FFFF-FFFF-FFFFFFFFFFFF', 'max', true],
            ['a0a2a2d2-0b87-4a18-83f2-2529882be2de', null, true],
            ['a0a2a2d2-0b87-4a18-83f2-2529882be2de', 1, false],
            ['a0a2a2d2-0b87-4a18-83f2-2529882be2de', 4, true],
            ['a0a2a2d2-0b87-4a18-83f2-2529882be2de', 42, false],
            ['zf6f8cb0-c57d-11e1-9b21-0800200c9a66', null, false],
            ['zf6f8cb0-c57d-11e1-9b21-0800200c9a66', 1, false],
            ['zf6f8cb0-c57d-11e1-9b21-0800200c9a66', 4, false],
            ['zf6f8cb0-c57d-11e1-9b21-0800200c9a66', 42, false],
            ['{a0a2a2d2-0b87-4a18-83f2-2529882be2de}', null, false],
            ['{a0a2a2d2-0b87-4a18-83f2-2529882be2de}', 4, false],
            ['urn:uuid:a0a2a2d2-0b87-4a18-83f2-2529882be2de', 4, false],
            ['a0a2a2d20b874a1883f22529882be2de', 4, false],
            ['{00000000-0000-0000-0000-000000000000}', 0, false],
            ['{FFFFFFFF-FFFF-FFFF-FFFF-FFFFFFFFFFFF}', 'max', false],
        ];
    }

    public function testIsUlid(): void
    {
        $this->assertTrue(Str::isUlid((string) Str::ulid()));
        $this->assertTrue(Str::isUlid('01ARZ3NDEKTSV4RRFFQ69G5FAV'));

        $this->assertFalse(Str::isUlid('not-a-ulid'));
        $this->assertFalse(Str::isUlid('01ARZ3NDEKTSV4RRFFQ69G5FA'));
        $this->assertFalse(Str::isUlid(null));
        $this->assertFalse(Str::isUlid(['not', 'a', 'ulid']));
    }

    public function testIsJson(): void
    {
        $this->assertTrue(Str::isJson('1'));
        $this->assertTrue(Str::isJson('[1,2,3]'));
        $this->assertTrue(Str::isJson('[1,   2,   3]'));
        $this->assertTrue(Str::isJson('{"first": "John", "last": "Doe"}'));
        $this->assertTrue(Str::isJson('[{"first": "John", "last": "Doe"}, {"first": "Jane", "last": "Doe"}]'));

        $this->assertFalse(Str::isJson('1,'));
        $this->assertFalse(Str::isJson('[1,2,3'));
        $this->assertFalse(Str::isJson('[1,   2   3]'));
        $this->assertFalse(Str::isJson('{first: "John"}'));
        $this->assertFalse(Str::isJson('[{first: "John"}, {first: "Jane"}]'));
        $this->assertFalse(Str::isJson(''));
        $this->assertFalse(Str::isJson(null));
        $this->assertFalse(Str::isJson([]));

        $value = 'leaf';

        for ($index = 0; $index < Json::MAXIMUM_NESTING_DEPTH; ++$index) {
            $value = ['value' => $value];
        }

        $this->assertTrue(Str::isJson(Json::encode($value)));

        $value = ['value' => $value];

        $this->assertFalse(Str::isJson(json_encode($value, JSON_THROW_ON_ERROR, Json::MAXIMUM_NESTING_DEPTH + 1)));
    }

    public function testIsMatch(): void
    {
        $this->assertTrue(Str::isMatch('/.*,.*!/', 'Hello, Hypervel!'));
        $this->assertTrue(Str::isMatch('/^.*$(.*)/', 'Hello, Hypervel!'));
        $this->assertTrue(Str::isMatch('/hypervel/i', 'Hello, Hypervel!'));
        $this->assertTrue(Str::isMatch('/^(.*(.*(.*)))/', 'Hello, Hypervel!'));

        $this->assertFalse(Str::isMatch('/H.o/', 'Hello, Hypervel!'));
        $this->assertFalse(Str::isMatch('/^hypervel!/i', 'Hello, Hypervel!'));
        $this->assertFalse(Str::isMatch('/hypervel!(.*)/', 'Hello, Hypervel!'));
        $this->assertFalse(Str::isMatch('/^[a-zA-Z,!]+$/', 'Hello, Hypervel!'));

        $this->assertTrue(Str::isMatch(['/.*,.*!/', '/H.o/'], 'Hello, Hypervel!'));
        $this->assertTrue(Str::isMatch(['/^hypervel!/i', '/^.*$(.*)/'], 'Hello, Hypervel!'));
        $this->assertTrue(Str::isMatch(['/hypervel/i', '/hypervel!(.*)/'], 'Hello, Hypervel!'));
        $this->assertTrue(Str::isMatch(['/^[a-zA-Z,!]+$/', '/^(.*(.*(.*)))/'], 'Hello, Hypervel!'));
    }

    public function testKebab(): void
    {
        $this->assertSame('hypervel-php-framework', Str::kebab('HypervelPhpFramework'));
        $this->assertSame('hypervel-php-framework', Str::kebab('Hypervel Php Framework'));
        $this->assertSame('hypervel❤-php-framework', Str::kebab('Hypervel ❤ Php Framework'));
        $this->assertSame('', Str::kebab(''));
    }

    public function testLower(): void
    {
        $this->assertSame('foo bar baz', Str::lower('FOO BAR BAZ'));
        $this->assertSame('foo bar baz', Str::lower('fOo Bar bAz'));
    }

    public function testUpper(): void
    {
        $this->assertSame('FOO BAR BAZ', Str::upper('foo bar baz'));
        $this->assertSame('FOO BAR BAZ', Str::upper('foO bAr BaZ'));
    }

    public function testLimit(): void
    {
        $this->assertSame('Hypervel i...', Str::limit('Hypervel is a free, open source PHP web application framework.', 10));
        $this->assertSame('这是一...', Str::limit('这是一段中文', 6));
        $this->assertSame('Hypervel is a...', Str::limit('Hypervel is a free, open source PHP web application framework.', 15, preserveWords: true));

        $string = 'The PHP framework for high-performance apps.';
        $this->assertSame('The PHP...', Str::limit($string, 7));
        $this->assertSame('The PHP...', Str::limit($string, 10, preserveWords: true));
        $this->assertSame('The PHP', Str::limit($string, 7, ''));
        $this->assertSame('The PHP', Str::limit($string, 10, '', true));
        $this->assertSame('The PHP framework for high-performance apps.', Str::limit($string, 100));
        $this->assertSame('The PHP framework for high-performance apps.', Str::limit($string, 100, preserveWords: true));
        $this->assertSame('The PHP framework...', Str::limit($string, 20, preserveWords: true));

        $nonAsciiString = '这是一段中文';
        $this->assertSame('这是一...', Str::limit($nonAsciiString, 6));
        $this->assertSame('这是一...', Str::limit($nonAsciiString, 6, preserveWords: true));
        $this->assertSame('这是一', Str::limit($nonAsciiString, 6, ''));
        $this->assertSame('这是一', Str::limit($nonAsciiString, 6, '', true));
    }

    public function testLength(): void
    {
        $this->assertEquals(11, Str::length('foo bar baz'));
        $this->assertEquals(11, Str::length('foo bar baz', 'UTF-8'));
    }

    public function testNumbers(): void
    {
        $this->assertSame('5551234567', Str::numbers('(555) 123-4567'));
        $this->assertSame('833', Str::numbers('H8p3rv3l!'));
        $this->assertSame('', Str::numbers('Hypervel!'));

        $arrayValue = ['(555) 123-4567', 'H8p3rv3l', 'Hypervel!'];
        $arrayExpected = ['5551234567', '833', ''];
        $this->assertSame($arrayExpected, Str::numbers($arrayValue));
    }

    public function testRandom(): void
    {
        $this->assertEquals(16, strlen(Str::random()));
        $randomInteger = random_int(1, 100);
        $this->assertEquals($randomInteger, strlen(Str::random($randomInteger)));
        $this->assertIsString(Str::random());
    }

    public function testWhetherTheNumberOfGeneratedCharactersIsEquallyDistributed(): void
    {
        $results = [];

        // Take 620,000 samples, because there are 62 different characters.
        for ($i = 0; $i < 620_000; ++$i) {
            $random = Str::random(1);
            $results[$random] = ($results[$random] ?? 0) + 1;
        }

        $this->assertCount(62, $results);

        // Each character should occur close to 10_000 times. The expected count is
        // binomially distributed with a standard deviation of ~100, so allow a
        // generous margin to avoid flaky failures from ordinary sampling noise.
        foreach ($results as $result) {
            $this->assertEqualsWithDelta(10_000, $result, 800);
        }
    }

    public function testRandomStringFactoryCanBeSet(): void
    {
        Str::createRandomStringsUsing(fn ($length) => 'length:' . $length);

        $this->assertSame('length:7', Str::random(7));
        $this->assertSame('length:7', Str::random(7));

        Str::createRandomStringsNormally();

        $this->assertNotSame('length:7', Str::random());
    }

    public function testItCanSpecifyASequenceOfRandomStringsToUtilise(): void
    {
        Str::createRandomStringsUsingSequence([
            0 => 'x',
            // 1 => just generate a random one here...
            2 => 'y',
            3 => 'z',
            // ... => continue to generate random strings...
        ]);

        $this->assertSame('x', Str::random());
        $this->assertSame(16, mb_strlen(Str::random()));
        $this->assertSame('y', Str::random());
        $this->assertSame('z', Str::random());
        $this->assertSame(16, mb_strlen(Str::random()));
        $this->assertSame(16, mb_strlen(Str::random()));

        Str::createRandomStringsNormally();
    }

    public function testItCanSpecifyAFallbackForARandomStringSequence(): void
    {
        Str::createRandomStringsUsingSequence([Str::random(), Str::random()], fn (): never => throw new Exception('Out of random strings.'));
        Str::random();
        Str::random();

        try {
            $this->expectExceptionObject(new Exception('Out of random strings.'));
            Str::random();
            $this->fail();
        } finally {
            Str::createRandomStringsNormally();
        }
    }

    public function testRandomSequenceIsRestoredWhenNormalGenerationThrows(): void
    {
        ThrowingSequenceStr::failNextRandomString();
        ThrowingSequenceStr::createRandomStringsUsingSequence([1 => 'sequence']);

        try {
            ThrowingSequenceStr::random();
            $this->fail('Expected random string generation to fail.');
        } catch (Exception $exception) {
            $this->assertSame('Random string generation failed.', $exception->getMessage());
        }

        $this->assertSame(16, strlen(ThrowingSequenceStr::random()));
        $this->assertSame('sequence', ThrowingSequenceStr::random());

        ThrowingSequenceStr::createRandomStringsNormally();
    }

    public function testReplace(): void
    {
        $this->assertSame('foo bar hypervel', Str::replace('baz', 'hypervel', 'foo bar baz'));
        $this->assertSame('foo bar hypervel', Str::replace('baz', 'hypervel', 'foo bar Baz', false));
        $this->assertSame('foo bar baz 8.x', Str::replace('?', '8.x', 'foo bar baz ?'));
        $this->assertSame('foo bar baz 8.x', Str::replace('x', '8.x', 'foo bar baz X', false));
        $this->assertSame('foo/bar/baz', Str::replace(' ', '/', 'foo bar baz'));
        $this->assertSame('foo bar baz', Str::replace(['?1', '?2', '?3'], ['foo', 'bar', 'baz'], '?1 ?2 ?3'));
        $this->assertSame(['foo', 'bar', 'baz'], Str::replace(collect(['?1', '?2', '?3']), collect(['foo', 'bar', 'baz']), collect(['?1', '?2', '?3'])));

        $this->assertSame('Xltý kôň', Str::replace('ž', 'X', 'Žltý kôň', false));
        $this->assertSame('žltý pes', Str::replace('KÔŇ', 'pes', 'žltý kôň', false));
        $this->assertSame('Xltý pes', Str::replace(['ž', 'KÔŇ'], ['X', 'pes'], 'Žltý kôň', false));
        $this->assertSame(['Xltý', 'kôň'], Str::replace('ž', 'X', ['Žltý', 'kôň'], false));
        $this->assertSame('ſ Yito X', Str::replace(['s', 'ž'], ['X', 'Y'], 'ſ žito s', false));
        $this->assertSame("caf\xC3 X", Str::replace('ž', 'X', "caf\xC3 ž", false));
        $this->assertSame('É', Str::replace(["\xFF", 'é'], ['X', 'Y'], 'É', false));
        $this->assertSame("\xFFÉ", Str::replace(['ž', 'é'], ["\xFF", 'x'], 'žÉ', false));
        $this->assertSame('$1\X', Str::replace('ž.+?', '$1\X', 'Ž.+?', false));
        $this->assertSame(['label' => 'Xltý pes'], Str::replace(['first' => 'ž', 'second' => 'KÔŇ'], [10 => 'X', 20 => 'pes'], ['label' => 'Žltý kôň'], false));
        $this->assertSame('Xltý kň', Str::replace(['ž', 'ô'], ['X'], 'Žltý kôň', false));
    }

    public function testSequentialReplacementsKeepRepeatedIteratorKeys(): void
    {
        $terms = static function (string $first, string $second): Generator {
            yield from [$first];
            yield from [$second];
        };

        $this->assertSame('a/b', Str::replaceArray('?', $terms('a', 'b'), '?/?'));
        $this->assertSame('xy', Str::replace($terms('a', 'b'), $terms('x', 'y'), 'ab'));
        $this->assertSame('c', Str::remove($terms('a', 'b'), 'abc'));
    }

    public function testReplaceThrowsForScalarSearchAndArrayReplacement(): void
    {
        $this->expectException(TypeError::class);

        Str::replace('ž', ['X'], 'Ž', false);
    }

    public function testReplaceArray(): void
    {
        $this->assertSame('foo/bar/baz', Str::replaceArray('?', ['foo', 'bar', 'baz'], '?/?/?'));
        $this->assertSame('foo/bar/baz/?', Str::replaceArray('?', ['foo', 'bar', 'baz'], '?/?/?/?'));
        $this->assertSame('foo/bar', Str::replaceArray('?', ['foo', 'bar', 'baz'], '?/?'));
        $this->assertSame('?/?/?', Str::replaceArray('x', ['foo', 'bar', 'baz'], '?/?/?'));
        // Ensure recursive replacements are avoided
        $this->assertSame('foo?/bar/baz', Str::replaceArray('?', ['foo?', 'bar', 'baz'], '?/?/?'));
        // Test for associative array support
        $this->assertSame('foo/bar', Str::replaceArray('?', [1 => 'foo', 2 => 'bar'], '?/?'));
        $this->assertSame('foo/bar', Str::replaceArray('?', ['x' => 'foo', 'y' => 'bar'], '?/?'));
        // Test does not crash on bad input
        $this->assertSame('?', Str::replaceArray('?', [(object) ['foo' => 'bar']], '?'));
    }

    #[TestWith([false], 'direct cancellation')]
    #[TestWith([true], 'cleanup wraps cancellation')]
    public function testReplaceArrayPreservesCancellationDuringStringConversion(bool $wrapped): void
    {
        $cancellation = new CanceledException('canceled');

        if ($wrapped) {
            $cancellation = new RuntimeException('String conversion cleanup failed.', previous: $cancellation);
        }

        $replacement = new class($cancellation) {
            public function __construct(private Throwable $cancellation)
            {
            }

            public function __toString(): string
            {
                throw $this->cancellation;
            }
        };

        try {
            Str::replaceArray('?', [$replacement], '?');

            $this->fail('The cancellation was not preserved.');
        } catch (Throwable $exception) {
            $this->assertSame($cancellation, $exception);
        }
    }

    public function testReplaceFirst(): void
    {
        $this->assertSame('fooqux foobar', Str::replaceFirst('bar', 'qux', 'foobar foobar'));
        $this->assertSame('foo/qux? foo/bar?', Str::replaceFirst('bar?', 'qux?', 'foo/bar? foo/bar?'));
        $this->assertSame('foo foobar', Str::replaceFirst('bar', '', 'foobar foobar'));
        $this->assertSame('foobar foobar', Str::replaceFirst('xxx', 'yyy', 'foobar foobar'));
        $this->assertSame('foobar foobar', Str::replaceFirst('', 'yyy', 'foobar foobar'));
        $this->assertSame('1', Str::replaceFirst(0, '1', '0'));
        // Test for multibyte string support
        $this->assertSame('Jxxxnköping Malmö', Str::replaceFirst('ö', 'xxx', 'Jönköping Malmö'));
        $this->assertSame('Jönköping Malmö', Str::replaceFirst('', 'yyy', 'Jönköping Malmö'));
    }

    public function testReplaceStart(): void
    {
        $this->assertSame('foobar foobar', Str::replaceStart('bar', 'qux', 'foobar foobar'));
        $this->assertSame('foo/bar? foo/bar?', Str::replaceStart('bar?', 'qux?', 'foo/bar? foo/bar?'));
        $this->assertSame('quxbar foobar', Str::replaceStart('foo', 'qux', 'foobar foobar'));
        $this->assertSame('qux? foo/bar?', Str::replaceStart('foo/bar?', 'qux?', 'foo/bar? foo/bar?'));
        $this->assertSame('bar foobar', Str::replaceStart('foo', '', 'foobar foobar'));
        $this->assertSame('1', Str::replaceStart(0, '1', '0'));
        // Test for multibyte string support
        $this->assertSame('xxxnköping Malmö', Str::replaceStart('Jö', 'xxx', 'Jönköping Malmö'));
        $this->assertSame('Jönköping Malmö', Str::replaceStart('', 'yyy', 'Jönköping Malmö'));
    }

    public function testReplaceLast(): void
    {
        $this->assertSame('foobar fooqux', Str::replaceLast('bar', 'qux', 'foobar foobar'));
        $this->assertSame('foo/bar? foo/qux?', Str::replaceLast('bar?', 'qux?', 'foo/bar? foo/bar?'));
        $this->assertSame('foobar foo', Str::replaceLast('bar', '', 'foobar foobar'));
        $this->assertSame('foobar foobar', Str::replaceLast('xxx', 'yyy', 'foobar foobar'));
        $this->assertSame('foobar foobar', Str::replaceLast('', 'yyy', 'foobar foobar'));
        // Test for multibyte string support
        $this->assertSame('Malmö Jönkxxxping', Str::replaceLast('ö', 'xxx', 'Malmö Jönköping'));
        $this->assertSame('Malmö Jönköping', Str::replaceLast('', 'yyy', 'Malmö Jönköping'));
    }

    public function testReplaceEnd(): void
    {
        $this->assertSame('foobar fooqux', Str::replaceEnd('bar', 'qux', 'foobar foobar'));
        $this->assertSame('foo/bar? foo/qux?', Str::replaceEnd('bar?', 'qux?', 'foo/bar? foo/bar?'));
        $this->assertSame('foobar foo', Str::replaceEnd('bar', '', 'foobar foobar'));
        $this->assertSame('foobar foobar', Str::replaceEnd('xxx', 'yyy', 'foobar foobar'));
        $this->assertSame('foobar foobar', Str::replaceEnd('', 'yyy', 'foobar foobar'));
        $this->assertSame('fooxxx foobar', Str::replaceEnd('xxx', 'yyy', 'fooxxx foobar'));

        // // Test for multibyte string support
        $this->assertSame('Malmö Jönköping', Str::replaceEnd('ö', 'xxx', 'Malmö Jönköping'));
        $this->assertSame('Malmö Jönkyyy', Str::replaceEnd('öping', 'yyy', 'Malmö Jönköping'));
    }

    public function testRemove(): void
    {
        $this->assertSame('Fbar', Str::remove('o', 'Foobar'));
        $this->assertSame('Foo', Str::remove('bar', 'Foobar'));
        $this->assertSame('oobar', Str::remove('F', 'Foobar'));
        $this->assertSame('Foobar', Str::remove('f', 'Foobar'));
        $this->assertSame('oobar', Str::remove('f', 'Foobar', false));

        $this->assertSame('Fbr', Str::remove(['o', 'a'], 'Foobar'));
        $this->assertSame('Fooar', Str::remove(['f', 'b'], 'Foobar'));
        $this->assertSame('ooar', Str::remove(['f', 'b'], 'Foobar', false));
        $this->assertSame('Foobar', Str::remove(['f', '|'], 'Foo|bar'));

        $this->assertSame('ltý', Str::remove('ž', 'Žltý', false));
        $this->assertSame('žltý ', Str::remove('KÔŇ', 'žltý kôň', false));

        $this->assertSame(['Fbar', 'Bar'], Str::remove('o', ['Foobar', 'Boar']));
        $this->assertSame(['Fbar', 'Bar'], Str::remove('o', collect(['Foobar', 'Boar'])));
        $this->assertSame(['Fbr', 'Br'], Str::remove(collect(['o', 'a']), collect(['Foobar', 'Boar'])));
        $this->assertSame(['Fooar', 'oar'], Str::remove('b', collect(['Foobar', 'Boar']), false));
        $this->assertSame(['ltý', 'ito'], Str::remove('ž', collect(['Žltý', 'žito']), false));
    }

    public function testReverse(): void
    {
        $this->assertSame('FooBar', Str::reverse('raBooF'));
        $this->assertSame('Teniszütő', Str::reverse('őtüzsineT'));
        $this->assertSame('❤MultiByte☆', Str::reverse('☆etyBitluM❤'));
    }

    public function testSnake(): void
    {
        $this->assertSame('hypervel_p_h_p_framework', Str::snake('HypervelPHPFramework'));
        $this->assertSame('hypervel_php_framework', Str::snake('HypervelPhpFramework'));
        $this->assertSame('hypervel php framework', Str::snake('HypervelPhpFramework', ' '));
        $this->assertSame('hypervel_php_framework', Str::snake('Hypervel Php Framework'));
        $this->assertSame('hypervel_php_framework', Str::snake('Hypervel    Php      Framework   '));
        // ensure cache keys don't overlap
        $this->assertSame('hypervel__php__framework', Str::snake('HypervelPhpFramework', '__'));
        $this->assertSame('hypervel_php_framework_', Str::snake('HypervelPhpFramework_', '_'));
        $this->assertSame('hypervel_php_framework', Str::snake('hypervel php Framework'));
        $this->assertSame('hypervel_php_frame_work', Str::snake('hypervel php FrameWork'));
        // prevent breaking changes
        $this->assertSame('foo-bar', Str::snake('foo-bar'));
        $this->assertSame('foo-_bar', Str::snake('Foo-Bar'));
        $this->assertSame('foo__bar', Str::snake('Foo_Bar'));
        $this->assertSame('żółtałódka', Str::snake('ŻółtaŁódka'));
    }

    public function testTrim(): void
    {
        $this->assertSame('foo bar', Str::trim('   foo bar   '));
        $this->assertSame('foo bar', Str::trim('foo bar   '));
        $this->assertSame('foo bar', Str::trim('   foo bar'));
        $this->assertSame('foo bar', Str::trim('foo bar'));
        $this->assertSame(' foo bar ', Str::trim(' foo bar ', ''));
        $this->assertSame('foo bar', Str::trim(' foo bar ', ' '));
        $this->assertSame('foo  bar', Str::trim('-foo  bar_', '-_'));

        $this->assertSame('foo    bar', Str::trim(' foo    bar '));

        $this->assertSame('123', Str::trim('   123    '));
        $this->assertSame('だ', Str::trim('だ'));
        $this->assertSame('ム', Str::trim('ム'));
        $this->assertSame('だ', Str::trim('   だ    '));
        $this->assertSame('ム', Str::trim('   ム    '));
        $this->assertSame('foo', Str::trim("\f foo \f"));
        $this->assertSame('foo', Str::trim("\u{200B}foo\u{200B}"));
        $this->assertSame('foo', Str::trim("\u{3000}foo\u{3000}"));

        $this->assertSame(
            'foo bar',
            Str::trim('
                foo bar
            ')
        );
        $this->assertSame(
            'foo
                bar',
            Str::trim('
                foo
                bar
            ')
        );

        $this->assertSame("\xE9", Str::trim(" \xE9 "));
        $this->assertSame("foo\xE9bar", Str::trim(" foo\xE9bar "));
        $this->assertSame("\xE9foo", Str::trim(" \xE9foo "));
        $this->assertSame("foo\xE9", Str::trim(" foo\xE9 "));

        $trimDefaultChars = [' ', "\n", "\r", "\t", "\v", "\0"];

        foreach ($trimDefaultChars as $char) {
            $this->assertSame('', Str::trim(" {$char} "));
            $this->assertSame(trim(" {$char} "), Str::trim(" {$char} "));

            $this->assertSame('foo bar', Str::trim("{$char} foo bar {$char}"));
            $this->assertSame(trim("{$char} foo bar {$char}"), Str::trim("{$char} foo bar {$char}"));
        }
    }

    public function testLtrim(): void
    {
        $this->assertSame('foo    bar ', Str::ltrim(' foo    bar '));

        $this->assertSame('123    ', Str::ltrim('   123    '));
        $this->assertSame('だ', Str::ltrim('だ'));
        $this->assertSame('ム', Str::ltrim('ム'));
        $this->assertSame('だ    ', Str::ltrim('   だ    '));
        $this->assertSame('ム    ', Str::ltrim('   ム    '));

        $this->assertSame(
            'foo bar
            ',
            Str::ltrim('
                foo bar
            ')
        );
        $this->assertSame("\xE9 ", Str::ltrim(" \xE9 "));

        $ltrimDefaultChars = [' ', "\n", "\r", "\t", "\v", "\0"];

        foreach ($ltrimDefaultChars as $char) {
            $this->assertSame('', Str::ltrim(" {$char} "));
            $this->assertSame(ltrim(" {$char} "), Str::ltrim(" {$char} "));

            $this->assertSame("foo bar {$char}", Str::ltrim("{$char} foo bar {$char}"));
            $this->assertSame(ltrim("{$char} foo bar {$char}"), Str::ltrim("{$char} foo bar {$char}"));
        }
    }

    public function testRtrim(): void
    {
        $this->assertSame(' foo    bar', Str::rtrim(' foo    bar '));

        $this->assertSame('   123', Str::rtrim('   123    '));
        $this->assertSame('だ', Str::rtrim('だ'));
        $this->assertSame('ム', Str::rtrim('ム'));
        $this->assertSame('   だ', Str::rtrim('   だ    '));
        $this->assertSame('   ム', Str::rtrim('   ム    '));

        $this->assertSame(
            '
                foo bar',
            Str::rtrim('
                foo bar
            ')
        );

        $this->assertSame(" \xE9", Str::rtrim(" \xE9 "));

        $rtrimDefaultChars = [' ', "\n", "\r", "\t", "\v", "\0"];

        foreach ($rtrimDefaultChars as $char) {
            $this->assertSame('', Str::rtrim(" {$char} "));
            $this->assertSame(rtrim(" {$char} "), Str::rtrim(" {$char} "));

            $this->assertSame("{$char} foo bar", Str::rtrim("{$char} foo bar {$char}"));
            $this->assertSame(rtrim("{$char} foo bar {$char}"), Str::rtrim("{$char} foo bar {$char}"));
        }
    }

    public function testTrimAndRtrimHandleLongInteriorWhitespaceRuns(): void
    {
        $run = str_repeat(" \u{200B}\t", 20000);

        $this->assertSame("[{$run}x", Str::trim("{$run}[{$run}x{$run}"));
        $this->assertSame("{$run}[{$run}x", Str::rtrim("{$run}[{$run}x{$run}"));
        $this->assertSame('', Str::trim($run));
        $this->assertSame('', Str::rtrim($run));
        $this->assertSame('a b c', Str::trim(" a b c\u{00A0}\u{FEFF}\n"));
        $this->assertSame(' a  b', Str::rtrim(" a  b \u{3000}\r\n"));
    }

    public function testSquish(): void
    {
        $this->assertSame('hypervel php framework', Str::squish(' hypervel   php  framework '));
        $this->assertSame('hypervel php framework', Str::squish("hypervel\t\tphp\n\nframework"));
        $this->assertSame('hypervel php framework', Str::squish('
            hypervel
            php
            framework
        '));
        $this->assertSame('hypervel php framework', Str::squish('   hypervel   php   framework   '));
        $this->assertSame('123', Str::squish('   123    '));
        $this->assertSame('だ', Str::squish('だ'));
        $this->assertSame('ム', Str::squish('ム'));
        $this->assertSame('だ', Str::squish('   だ    '));
        $this->assertSame('ム', Str::squish('   ム    '));
        $this->assertSame('hypervel php framework', Str::squish('hypervelㅤㅤㅤphpㅤframework'));
        $this->assertSame('hypervel php framework', Str::squish('hypervelᅠᅠᅠᅠᅠᅠᅠᅠᅠᅠphpᅠᅠframework'));
    }

    public function testStudly(): void
    {
        $this->assertSame('HypervelPHPFramework', Str::studly('hypervel_p_h_p_framework'));
        $this->assertSame('HypervelPhpFramework', Str::studly('hypervel_php_framework'));
        $this->assertSame('HypervelPhPFramework', Str::studly('hypervel-phP-framework'));
        $this->assertSame('HypervelPhpFramework', Str::studly('hypervel  -_-  php   -_-   framework   '));
        $this->assertSame('ABCDEFG', Str::studly("a\tb\rc\nd\fe\vf-_ g"));

        $this->assertSame('FooBar', Str::studly('fooBar'));
        $this->assertSame('FooBar', Str::studly('foo_bar'));
        $this->assertSame('FooBarBaz', Str::studly('foo-barBaz'));
        $this->assertSame('FooBarBaz', Str::studly('foo-bar_baz'));

        $this->assertSame('ÖffentlicheÜberraschungen', Str::studly('öffentliche-überraschungen'));

        $this->assertSame('❤MultiByte☆', Str::studly('❤ multi-byte☆'));

        $nbsp = chr(0xC2) . chr(0xA0);
        $this->assertSame('HypervelRocks!', Str::studly('hypervel' . $nbsp . 'rocks!'));

        $this->assertSame('Cbor', Str::studly('CBOR', normalize: true));
        $this->assertSame('Fmls', Str::studly('FMLS', normalize: true));
        $this->assertSame('AllCaps', Str::studly('ALL_CAPS', normalize: true));
        $this->assertSame('AllJersey', Str::studly('AllJersey', normalize: true));
        $this->assertSame('AllJersey', Str::studly('all_jersey', normalize: true));
        $this->assertSame('FooBar', Str::studly('foo_bar', normalize: true));
    }

    public function testPascal(): void
    {
        $this->assertSame('HypervelPhpFramework', Str::pascal('hypervel_php_framework'));
        $this->assertSame('HypervelPhpFramework', Str::pascal('hypervel-php-framework'));
        $this->assertSame('HypervelPhpFramework', Str::pascal('hypervel  -_-  php   -_-   framework   '));

        $this->assertSame('FooBar', Str::pascal('fooBar'));
        $this->assertSame('FooBar', Str::pascal('foo_bar'));
        $this->assertSame('FooBarBaz', Str::pascal('foo-barBaz'));
        $this->assertSame('FooBarBaz', Str::pascal('foo-bar_baz'));

        $this->assertSame('ÖffentlicheÜberraschungen', Str::pascal('öffentliche-überraschungen'));

        $this->assertSame('Cbor', Str::pascal('CBOR', normalize: true));
        $this->assertSame('AllCaps', Str::pascal('ALL_CAPS', normalize: true));
    }

    public function testMask(): void
    {
        $this->assertSame('tay*************', Str::mask('taylor@email.com', '*', 3));
        $this->assertSame('******@email.com', Str::mask('taylor@email.com', '*', 0, 6));
        $this->assertSame('tay*************', Str::mask('taylor@email.com', '*', -13));
        $this->assertSame('tay***@email.com', Str::mask('taylor@email.com', '*', -13, 3));

        $this->assertSame('****************', Str::mask('taylor@email.com', '*', -17));
        $this->assertSame('*****r@email.com', Str::mask('taylor@email.com', '*', -99, 5));

        $this->assertSame('taylor@email.com', Str::mask('taylor@email.com', '*', 16));
        $this->assertSame('taylor@email.com', Str::mask('taylor@email.com', '*', 16, 99));

        $this->assertSame('taylor@email.com', Str::mask('taylor@email.com', '', 3));

        $this->assertSame('taysssssssssssss', Str::mask('taylor@email.com', 'something', 3));
        $this->assertSame('taysssssssssssss', Str::mask('taylor@email.com', Str::of('something'), 3));

        $this->assertSame('这是一***', Str::mask('这是一段中文', '*', 3));
        $this->assertSame('**一段中文', Str::mask('这是一段中文', '*', 0, 2));

        $this->assertSame('ma*n@email.com', Str::mask('maan@email.com', '*', 2, 1));
        $this->assertSame('ma***email.com', Str::mask('maan@email.com', '*', 2, 3));
        $this->assertSame('ma************', Str::mask('maan@email.com', '*', 2));

        $this->assertSame('mari*@email.com', Str::mask('maria@email.com', '*', 4, 1));
        $this->assertSame('tamar*@email.com', Str::mask('tamara@email.com', '*', 5, 1));

        $this->assertSame('*aria@email.com', Str::mask('maria@email.com', '*', 0, 1));
        $this->assertSame('maria@email.co*', Str::mask('maria@email.com', '*', -1, 1));
        $this->assertSame('maria@email.co*', Str::mask('maria@email.com', '*', -1));
        $this->assertSame('***************', Str::mask('maria@email.com', '*', -15));
        $this->assertSame('***************', Str::mask('maria@email.com', '*', 0));

        // the trailing portion of the string must respect a non-default encoding
        $latin1 = mb_convert_encoding('José Pérez García', 'ISO-8859-1', 'UTF-8');
        $expected = mb_convert_encoding('José ***** García', 'ISO-8859-1', 'UTF-8');
        $this->assertSame($expected, Str::mask($latin1, '*', 5, 5, 'ISO-8859-1'));
        $this->assertSame($expected, Str::mask($latin1, '*', -12, 5, 'ISO-8859-1'));
    }

    public function testMatch(): void
    {
        $this->assertSame('bar', Str::match('/bar/', 'foo bar'));
        $this->assertSame('bar', Str::match('/foo (.*)/', 'foo bar'));
        $this->assertEmpty(Str::match('/nothing/', 'foo bar'));

        $this->assertEquals(['bar', 'bar'], Str::matchAll('/bar/', 'bar foo bar')->all());

        $this->assertEquals(['un', 'ly'], Str::matchAll('/f(\w*)/', 'bar fun bar fly')->all());
        $this->assertEmpty(Str::matchAll('/nothing/', 'bar fun bar fly'));

        $this->assertEmpty(Str::match('/pattern/', ''));
        $this->assertEmpty(Str::matchAll('/pattern/', ''));
    }

    public function testCamel(): void
    {
        $this->assertSame('hypervelPHPFramework', Str::camel('Hypervel_p_h_p_framework'));
        $this->assertSame('hypervelPhpFramework', Str::camel('Hypervel_php_framework'));
        $this->assertSame('hypervelPhPFramework', Str::camel('Hypervel-phP-framework'));
        $this->assertSame('hypervelPhpFramework', Str::camel('Hypervel  -_-  php   -_-   framework   '));

        $this->assertSame('fooBar', Str::camel('FooBar'));
        $this->assertSame('fooBar', Str::camel('foo_bar'));
        $this->assertSame('fooBarBaz', Str::camel('Foo-barBaz'));
        $this->assertSame('fooBarBaz', Str::camel('foo-bar_baz'));

        $this->assertSame('', Str::camel(''));
        $this->assertSame('hYPERVELPHPFRAMEWORK', Str::camel('HYPERVEL_PHP_FRAMEWORK'));
        $this->assertSame('hypervelPhpFramework', Str::camel('   hypervel   php   framework   '));

        $this->assertSame('foo1Bar', Str::camel('foo1_bar'));
        $this->assertSame('1FooBar', Str::camel('1 foo bar'));

        $this->assertSame('überUns', Str::camel('Über uns'));
        $this->assertSame('émileZola', Str::camel('émile_zola'));
        $this->assertSame('élanVital', Str::camel('Élan-vital'));
    }

    public function testCamelUsesTheSubclassWordConversions(): void
    {
        $str = new class extends Str {
            public static function studly(string $value, bool $normalize = false): string
            {
                return 'Get' . parent::studly($value, $normalize);
            }

            public static function ucfirst(string $string): string
            {
                return $string === 'id' ? 'ID' : parent::ucfirst($string);
            }
        };

        $this->assertSame('getOrderID', $str::camel('order_id'));
    }

    public function testCharAt(): void
    {
        $this->assertSame('р', Str::charAt('Привет, мир!', 1));
        $this->assertSame('ち', Str::charAt('「こんにちは世界」', 4));
        $this->assertSame('w', Str::charAt('Привет, world!', 8));
        $this->assertSame('界', Str::charAt('「こんにちは世界」', -2));
        $this->assertFalse(Str::charAt('「こんにちは世界」', -200));
        $this->assertFalse(Str::charAt('Привет, мир!', 100));
    }

    public function testSubstr(): void
    {
        $this->assertSame('Ё', Str::substr('БГДЖИЛЁ', -1));
        $this->assertSame('ЛЁ', Str::substr('БГДЖИЛЁ', -2));
        $this->assertSame('И', Str::substr('БГДЖИЛЁ', -3, 1));
        $this->assertSame('ДЖИЛ', Str::substr('БГДЖИЛЁ', 2, -1));
        $this->assertEmpty(Str::substr('БГДЖИЛЁ', 4, -4));
        $this->assertSame('ИЛ', Str::substr('БГДЖИЛЁ', -3, -1));
        $this->assertSame('ГДЖИЛЁ', Str::substr('БГДЖИЛЁ', 1));
        $this->assertSame('ГДЖ', Str::substr('БГДЖИЛЁ', 1, 3));
        $this->assertSame('БГДЖ', Str::substr('БГДЖИЛЁ', 0, 4));
        $this->assertSame('Ё', Str::substr('БГДЖИЛЁ', -1, 1));
        $this->assertEmpty(Str::substr('Б', 2));
    }

    public function testSubstrCount(): void
    {
        $this->assertSame(1, Str::substrCount('hypervelPHPFramework', 'a'));
        $this->assertSame(0, Str::substrCount('hypervelPHPFramework', 'z'));
        $this->assertSame(1, Str::substrCount('hypervelPHPFramework', 'l', 2));
        $this->assertSame(0, Str::substrCount('hypervelPHPFramework', 'z', 2));
        $this->assertSame(1, Str::substrCount('hypervelPHPFramework', 'k', -1));
        $this->assertSame(1, Str::substrCount('hypervelPHPFramework', 'k', -1));
        $this->assertSame(0, Str::substrCount('hypervelPHPFramework', 'a', 1, 2));
        $this->assertSame(0, Str::substrCount('hypervelPHPFramework', 'a', 1, 2));
        $this->assertSame(1, Str::substrCount('hypervelPHPFramework', 'a', 1, -2));
        $this->assertSame(1, Str::substrCount('hypervelPHPFramework', 'a', -10, -3));

        $this->assertSame(3, Str::substrCount('سلام سلام سلام', 'سلام'));
        $this->assertSame(2, Str::substrCount('سلام سلام سلام', 'سلام', 5));
        $this->assertSame(3, Str::substrCount('سلام سلام سلام', 'سلام', 0, 14));
        $this->assertSame(1, Str::substrCount('سلام سلام سلام', 'سلام', 5, 4));
        $this->assertSame(1, Str::substrCount('سلام سلام سلام', 'سلام', -4));
        $this->assertSame(2, Str::substrCount('ab🙂cd🙂ef', '🙂', 0, 6));
        $this->assertSame(1, Str::substrCount('ab🙂cd🙂ef', '🙂', 3));
        $this->assertSame(2, Str::substrCount('ab🙂cd🙂ef', '🙂', 1, -1));
    }

    public function testPosition(): void
    {
        $this->assertSame(7, Str::position('Hello, World!', 'W'));
        $this->assertSame(10, Str::position('This is a test string.', 'test'));
        $this->assertSame(23, Str::position('This is a test string, test again.', 'test', 15));
        $this->assertSame(0, Str::position('Hello, World!', 'Hello'));
        $this->assertSame(7, Str::position('Hello, World!', 'World!'));
        $this->assertSame(10, Str::position('This is a tEsT string.', 'tEsT', 0, 'UTF-8'));
        $this->assertSame(7, Str::position('Hello, World!', 'W', -6));
        $this->assertSame(18, Str::position('Äpfel, Birnen und Kirschen', 'Kirschen', -10, 'UTF-8'));
        $this->assertSame(9, Str::position('@%€/=!"][$', '$', 0, 'UTF-8'));
        $this->assertFalse(Str::position('Hello, World!', 'w', 0, 'UTF-8'));
        $this->assertFalse(Str::position('Hello, World!', 'X', 0, 'UTF-8'));
        $this->assertFalse(Str::position('', 'test'));
        $this->assertFalse(Str::position('Hello, World!', 'X'));
        $this->assertSame(0, Str::position('Taylor', ''));
        $this->assertSame(3, Str::position('Taylor', '', 3));
        $this->assertSame(0, Str::position('', ''));
    }

    public function testSubstrReplace(): void
    {
        $this->assertSame('12:00', Str::substrReplace('1200', ':', 2, 0));
        $this->assertSame('The Hypervel Framework', Str::substrReplace('The Framework', 'Hypervel ', 4, 0));
        $this->assertSame('Hypervel – The PHP Framework for High-Performance Apps', Str::substrReplace('Hypervel Framework', '– The PHP Framework for High-Performance Apps', 9));
        $this->assertSame('1567', Str::substrReplace('1234', '567', -3, 3));
        $this->assertSame('125674', Str::substrReplace('1234', '567', 2, -1));
        $this->assertSame('125674', Str::substrReplace('1234', '567', -2, -1));
        $this->assertSame('HeXo', Str::substrReplace('Hello', 'X', 2, -1));
    }

    public function testSubstrReplaceWithMultibyte(): void
    {
        $this->assertSame('kengä', Str::substrReplace('kenkä', 'ng', -3, 2));
        $this->assertSame('kenga', Str::substrReplace('kenka', 'ng', -3, 2));
    }

    public function testSubstrReplaceWithArrays(): void
    {
        $this->assertSame(
            ['INV-****', 'INV-****'],
            Str::substrReplace(['INV-1234', 'INV-5678'], ['****', '****'], [4, 4], [4, 4])
        );

        $this->assertSame(
            ['first' => 'aXc', 'second' => 'Yef', 'third' => ''],
            Str::substrReplace(
                ['first' => 'abc', 'second' => 'def', 'third' => 'ghi'],
                ['X', 'Y'],
                [1],
                [1, 1]
            )
        );

        $this->assertSame('kengä', Str::substrReplace('kenkä', ['ng'], -3, 2));
        $this->assertSame('ac', Str::substrReplace('abc', [], 1, 1));
        $this->assertSame(
            ['kengä', 'БXДЖ'],
            Str::substrReplace(['kenkä', 'БГДЖ'], ['ng', 'X'], [-3, 1], [2, 1])
        );
        $this->assertSame(
            ['kXnkä', 'БXДЖ'],
            Str::substrReplace(['kenkä', 'БГДЖ'], 'X', 1, 1)
        );
        $this->assertSame(
            ['keX', 'БГX'],
            Str::substrReplace(['kenkä', 'БГДЖ'], 'X', 2)
        );
        $this->assertSame(
            ['first' => 'aXc', 'second' => 'deY'],
            Str::substrReplace(
                ['first' => 'abc', 'second' => 'def'],
                ['second' => 'X', 'first' => 'Y'],
                [10 => 1, 20 => 2],
                [30 => 1, 40 => 1]
            )
        );
    }

    public function testSubstrReplaceWithArrayOffsetRequiresArraySubject(): void
    {
        $this->expectException(TypeError::class);

        Str::substrReplace('abc', 'X', [1], 1);
    }

    public function testSubstrReplaceWithArrayLengthRequiresArraySubject(): void
    {
        $this->expectException(TypeError::class);

        Str::substrReplace('abc', 'X', 1, [1]);
    }

    public function testTake(): void
    {
        $this->assertSame('ab', Str::take('abcdef', 2));
        $this->assertSame('ef', Str::take('abcdef', -2));
        $this->assertSame('', Str::take('abcdef', 0));
        $this->assertSame('', Str::take('', 2));
        $this->assertSame('abcdef', Str::take('abcdef', 10));
        $this->assertSame('abcdef', Str::take('abcdef', 6));
        $this->assertSame('ü', Str::take('üöä', 1));
    }

    public function testLcfirst(): void
    {
        $this->assertSame('hypervel', Str::lcfirst('Hypervel'));
        $this->assertSame('hypervel framework', Str::lcfirst('Hypervel framework'));
        $this->assertSame('мама', Str::lcfirst('Мама'));
        $this->assertSame('мама мыла раму', Str::lcfirst('Мама мыла раму'));
    }

    public function testUcfirst(): void
    {
        $this->assertSame('Hypervel', Str::ucfirst('hypervel'));
        $this->assertSame('Hypervel framework', Str::ucfirst('hypervel framework'));
        $this->assertSame('Мама', Str::ucfirst('мама'));
        $this->assertSame('Мама мыла раму', Str::ucfirst('мама мыла раму'));
        $this->assertSame('ǅungla', Str::ucfirst('ǆungla'));
        $this->assertSame('Sseta', Str::ucfirst('ßeta'));
    }

    public function testUcwords(): void
    {
        $this->assertSame('Hypervel', Str::ucwords('hypervel'));
        $this->assertSame('Hypervel Framework', Str::ucwords('hypervel framework'));
        $this->assertSame('Hypervel-Framework', Str::ucwords('hypervel-framework', '-'));
        $this->assertSame('Мама', Str::ucwords('мама'));
        $this->assertSame('Мама Мыла Раму', Str::ucwords('мама мыла раму'));
        $this->assertSame('JJ Watt', Str::ucwords('JJ watt'));
        $this->assertSame('Мама мыла раму', Str::ucwords('мама мыла раму', ''));
        $this->assertSame('', Str::ucwords('', ''));
    }

    public function testUcsplit(): void
    {
        $this->assertSame(['Hypervel_p_h_p_framework'], Str::ucsplit('Hypervel_p_h_p_framework'));
        $this->assertSame(['Hypervel_', 'P_h_p_framework'], Str::ucsplit('Hypervel_P_h_p_framework'));
        $this->assertSame(['hypervel', 'P', 'H', 'P', 'Framework'], Str::ucsplit('hypervelPHPFramework'));
        $this->assertSame(['Hypervel-ph', 'P-framework'], Str::ucsplit('Hypervel-phP-framework'));

        $this->assertSame(['Żółta', 'Łódka'], Str::ucsplit('ŻółtaŁódka'));
        $this->assertSame(['sind', 'Öde', 'Und', 'So'], Str::ucsplit('sindÖdeUndSo'));
        $this->assertSame(['Öffentliche', 'Überraschungen'], Str::ucsplit('ÖffentlicheÜberraschungen'));
    }

    public function testUuid(): void
    {
        $this->assertInstanceOf(Uuid::class, Str::uuid());
        $this->assertInstanceOf(Uuid::class, Str::orderedUuid());
        $this->assertInstanceOf(Uuid::class, Str::uuid7());
    }

    public function testUuidProducesVersion4(): void
    {
        $uuid = (string) Str::uuid();

        $this->assertSame('4', $uuid[14]);
    }

    public function testOrderedUuidProducesVersion7(): void
    {
        $uuid = (string) Str::orderedUuid();

        $this->assertSame('7', $uuid[14]);
    }

    public function testUuid7WithTimeParameter(): void
    {
        $time = new DateTimeImmutable('2023-05-12 03:21:18.117');
        $uuid = Str::uuid7($time);

        $this->assertInstanceOf(Uuid::class, $uuid);
        $this->assertSame('7', ((string) $uuid)[14]);

        // Verify the timestamp is embedded correctly by round-tripping
        $parsed = Uuid::fromString((string) $uuid);
        $extracted = $parsed->getDateTime();
        $this->assertSame('2023-05-12', $extracted->format('Y-m-d'));
        $this->assertSame('03', $extracted->format('H'));
    }

    public function testAsciiNull(): void
    {
        $this->assertSame('', Str::ascii(null));
        $this->assertTrue(Str::isAscii(null));
        $this->assertSame('', Str::slug(null));
    }

    public function testPadBoth(): void
    {
        $this->assertSame('__Alien___', Str::padBoth('Alien', 10, '_'));
        $this->assertSame('  Alien   ', Str::padBoth('Alien', 10));
        $this->assertSame('  ❤MultiByte☆   ', Str::padBoth('❤MultiByte☆', 16));
        $this->assertSame('❤☆❤MultiByte☆❤☆❤', Str::padBoth('❤MultiByte☆', 16, '❤☆'));
    }

    public function testPadLeft(): void
    {
        $this->assertSame('-=-=-Alien', Str::padLeft('Alien', 10, '-='));
        $this->assertSame('     Alien', Str::padLeft('Alien', 10));
        $this->assertSame('     ❤MultiByte☆', Str::padLeft('❤MultiByte☆', 16));
        $this->assertSame('❤☆❤☆❤❤MultiByte☆', Str::padLeft('❤MultiByte☆', 16, '❤☆'));
    }

    public function testPadRight(): void
    {
        $this->assertSame('Alien-=-=-', Str::padRight('Alien', 10, '-='));
        $this->assertSame('Alien     ', Str::padRight('Alien', 10));
        $this->assertSame('❤MultiByte☆     ', Str::padRight('❤MultiByte☆', 16));
        $this->assertSame('❤MultiByte☆❤☆❤☆❤', Str::padRight('❤MultiByte☆', 16, '❤☆'));
    }

    public function testSwapKeywords(): void
    {
        $this->assertSame(
            'PHP 8 is fantastic',
            Str::swap([
                'PHP' => 'PHP 8',
                'awesome' => 'fantastic',
            ], 'PHP is awesome')
        );

        $this->assertSame(
            'foo bar baz',
            Str::swap([
                'ⓐⓑ' => 'baz',
            ], 'foo bar ⓐⓑ')
        );
    }

    public function testWordCount(): void
    {
        $this->assertEquals(2, Str::wordCount('Hello, world!'));
        $this->assertEquals(10, Str::wordCount('Hi, this is my first contribution to the Hypervel framework.'));

        // str_word_count() without $characters does not reliably handle multibyte
        // strings — results depend on the system locale's isalpha() behavior
        // (e.g. macOS 15+ changed LC_CTYPE defaults). See php/php-src#19828.
        $this->assertEquals(str_word_count('мама'), Str::wordCount('мама'));
        $this->assertEquals(str_word_count('мама мыла раму'), Str::wordCount('мама мыла раму'));

        $this->assertEquals(1, Str::wordCount('мама', 'абвгдеёжзийклмнопрстуфхцчшщъыьэюяАБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ'));
        $this->assertEquals(3, Str::wordCount('мама мыла раму', 'абвгдеёжзийклмнопрстуфхцчшщъыьэюяАБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ'));

        $this->assertEquals(1, Str::wordCount('МАМА', 'абвгдеёжзийклмнопрстуфхцчшщъыьэюяАБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ'));
        $this->assertEquals(3, Str::wordCount('МАМА МЫЛА РАМУ', 'абвгдеёжзийклмнопрстуфхцчшщъыьэюяАБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ'));
    }

    public function testWordWrap(): void
    {
        $this->assertSame('Hello<br />World', Str::wordWrap('Hello World', 3, '<br />'));
        $this->assertSame('Hel<br />lo<br />Wor<br />ld', Str::wordWrap('Hello World', 3, '<br />', true));

        $this->assertSame('❤Multi<br />Byte☆❤☆❤☆❤', Str::wordWrap('❤Multi Byte☆❤☆❤☆❤', 3, '<br />'));

        $this->assertSame('žltý kôň', Str::wordWrap('žltý kôň', 8, "\n"));
        $this->assertSame("žltý\nkôň", Str::wordWrap('žltý kôň', 4, "\n", true));
        $this->assertSame("žl\ntý", Str::wordWrap('žltý', 2, "\n", true));
        $this->assertSame("😀😀\n😀😀", Str::wordWrap('😀😀😀😀', 2, "\n", true));
        $this->assertSame("éA\x1ABé", Str::wordWrap('é é', 1, "A\x1AB"));
        $this->assertSame('❤Mu<br />lti<br />Byt<br />e☆❤<br />☆❤☆<br />❤', Str::wordWrap('❤Multi Byte☆❤☆❤☆❤', 3, '<br />', true));

        $this->assertSame("éé\néé éé", Str::wordWrap("éé\néé éé", 5, "\n"));
        $this->assertSame('éé<br />éé éé', Str::wordWrap('éé<br />éé éé', 5, '<br />', true));
        $this->assertSame('éé☆éé éé', Str::wordWrap('éé☆éé éé', 5, '☆'));
        $this->assertSame("é\0\n\x1Aé", Str::wordWrap("é\0\x1Aé", 2, "\n", true));
    }

    public function testMarkdown(): void
    {
        $this->assertSame("<p><em>hello world</em></p>\n", Str::markdown('*hello world*'));
        $this->assertSame("<h1>hello world</h1>\n", Str::markdown('# hello world'));
        $this->assertSame('', Str::markdown(null));
    }

    public function testInlineMarkdown(): void
    {
        $this->assertSame("<em>hello world</em>\n", Str::inlineMarkdown('*hello world*'));
        $this->assertSame("<a href=\"https://hypervel.org\"><strong>Hypervel</strong></a>\n", Str::inlineMarkdown('[**Hypervel**](https://hypervel.org)'));
        $this->assertSame('', Str::inlineMarkdown(null));
    }

    public function testRepeat(): void
    {
        $this->assertSame('', Str::repeat('Hello', 0));
        $this->assertSame('Hello', Str::repeat('Hello', 1));
        $this->assertSame('aaaaa', Str::repeat('a', 5));
        $this->assertSame('', Str::repeat('', 5));
    }

    public function testRepeatWhenTimesIsNegative(): void
    {
        $this->expectException(ValueError::class);
        Str::repeat('Hello', -2);
    }

    #[DataProvider('specialCharacterProvider')]
    public function testTransliterate(string $value, string $expected): void
    {
        $this->assertSame($expected, Str::transliterate($value));
    }

    public static function specialCharacterProvider(): array
    {
        return [
            ['ⓐⓑⓒⓓⓔⓕⓖⓗⓘⓙⓚⓛⓜⓝⓞⓟⓠⓡⓢⓣⓤⓥⓦⓧⓨⓩ', 'abcdefghijklmnopqrstuvwxyz'],
            ['⓪①②③④⑤⑥⑦⑧⑨⑩⑪⑫⑬⑭⑮⑯⑰⑱⑲⑳', '01234567891011121314151617181920'],
            ['⓵⓶⓷⓸⓹⓺⓻⓼⓽⓾', '12345678910'],
            ['⓿⓫⓬⓭⓮⓯⓰⓱⓲⓳⓴', '011121314151617181920'],
            ['ⓣⓔⓢⓣ@ⓗⓨⓟⓔⓡⓥⓔⓛ.ⓞⓡⓖ', 'test@hypervel.org'],
            ['🎂', '?'],
            ['abcdefghijklmnopqrstuvwxyz', 'abcdefghijklmnopqrstuvwxyz'],
            ['0123456789', '0123456789'],
        ];
    }

    public function testTransliterateOverrideUnknown(): void
    {
        $this->assertSame('HHH', Str::transliterate('🎂🚧🏆', 'H'));
        $this->assertSame('Hello', Str::transliterate('🎂', 'Hello'));
        $this->assertSame('', Str::transliterate(null));
    }

    #[DataProvider('specialCharacterProvider')]
    public function testTransliterateStrict(string $value, string $expected): void
    {
        $this->assertSame($expected, Str::transliterate($value, '?', true));
    }

    public function testItCanFreezeUuids(): void
    {
        $this->assertNotSame((string) Str::uuid(), (string) Str::uuid());
        $this->assertNotSame(Str::uuid(), Str::uuid());

        $uuid = Str::freezeUuids();

        $this->assertSame($uuid, Str::uuid());
        $this->assertSame(Str::uuid(), Str::uuid());
        $this->assertSame((string) $uuid, (string) Str::uuid());
        $this->assertSame((string) Str::uuid(), (string) Str::uuid());

        Str::createUuidsNormally();

        $this->assertNotSame(Str::uuid(), Str::uuid());
        $this->assertNotSame((string) Str::uuid(), (string) Str::uuid());
    }

    public function testItCanFreezeUuidsInAClosure(): void
    {
        $uuids = [];

        $uuid = Str::freezeUuids(function ($uuid) use (&$uuids) {
            $uuids[] = $uuid;
            $uuids[] = Str::uuid();
            $uuids[] = Str::uuid();
        });

        $this->assertSame($uuid, $uuids[0]);
        $this->assertSame((string) $uuid, (string) $uuids[0]);
        $this->assertSame((string) $uuids[0], (string) $uuids[1]);
        $this->assertSame($uuids[0], $uuids[1]);
        $this->assertSame((string) $uuids[0], (string) $uuids[1]);
        $this->assertSame($uuids[1], $uuids[2]);
        $this->assertSame((string) $uuids[1], (string) $uuids[2]);
        $this->assertNotSame(Str::uuid(), Str::uuid());
        $this->assertNotSame((string) Str::uuid(), (string) Str::uuid());

        Str::createUuidsNormally();
    }

    public function testItCreatesUuidsNormallyAfterFailureWithinFreezeMethod(): void
    {
        $frozenUuid = Uuid::fromString('00000000-0000-0000-0000-000000000123');
        $expectedException = new Exception('Something failed.');
        $uuidInsideCallback = null;
        $caughtException = null;

        try {
            Str::freezeUuids(function () use ($expectedException, $frozenUuid, &$uuidInsideCallback): never {
                Str::createUuidsUsing(fn () => $frozenUuid);
                $uuidInsideCallback = Str::uuid()->toString();

                throw $expectedException;
            });
        } catch (Exception $exception) {
            $caughtException = $exception;
        }

        $this->assertSame($expectedException, $caughtException);
        $this->assertSame($frozenUuid->toString(), $uuidInsideCallback);
        $this->assertNotSame($frozenUuid->toString(), Str::uuid()->toString());
    }

    public function testItCanSpecifyASequenceOfUuidsToUtilise(): void
    {
        Str::createUuidsUsingSequence([
            0 => ($zeroth = Str::uuid()),
            1 => ($first = Str::uuid7()),
            // just generate a random one here...
            3 => ($third = Str::uuid()),
            // continue to generate random uuids...
        ]);

        $retrieved = Str::uuid();
        $this->assertSame($zeroth, $retrieved);
        $this->assertSame((string) $zeroth, (string) $retrieved);

        $retrieved = Str::uuid();
        $this->assertSame($first, $retrieved);
        $this->assertSame((string) $first, (string) $retrieved);

        $retrieved = Str::uuid();
        $this->assertNotContains($retrieved, [$zeroth, $first, $third]);
        $this->assertNotContains((string) $retrieved, [(string) $zeroth, (string) $first, (string) $third]);

        $retrieved = Str::uuid();
        $this->assertSame($third, $retrieved);
        $this->assertSame((string) $third, (string) $retrieved);

        $retrieved = Str::uuid();
        $this->assertNotContains($retrieved, [$zeroth, $first, $third]);
        $this->assertNotContains((string) $retrieved, [(string) $zeroth, (string) $first, (string) $third]);

        Str::createUuidsNormally();
    }

    public function testItCanSpecifyAFallbackForASequence(): void
    {
        Str::createUuidsUsingSequence([Str::uuid(), Str::uuid()], fn (): never => throw new Exception('Out of Uuids.'));
        Str::uuid();
        Str::uuid();

        try {
            $this->expectExceptionObject(new Exception('Out of Uuids.'));
            Str::uuid();
            $this->fail();
        } finally {
            Str::createUuidsNormally();
        }
    }

    public function testUuidSequenceIsRestoredWhenNormalGenerationThrows(): void
    {
        $sequenceUuid = Str::uuid();
        ThrowingSequenceStr::failNextUuid();
        ThrowingSequenceStr::createUuidsUsingSequence([1 => $sequenceUuid]);

        try {
            ThrowingSequenceStr::uuid();
            $this->fail('Expected UUID generation to fail.');
        } catch (Exception $exception) {
            $this->assertSame('UUID generation failed.', $exception->getMessage());
        }

        $this->assertNotSame($sequenceUuid, ThrowingSequenceStr::uuid());
        $this->assertSame($sequenceUuid, ThrowingSequenceStr::uuid());

        ThrowingSequenceStr::createUuidsNormally();
    }

    public function testItCanFreezeUlids(): void
    {
        $this->assertNotSame((string) Str::ulid(), (string) Str::ulid());
        $this->assertNotSame(Str::ulid(), Str::ulid());

        $ulid = Str::freezeUlids();

        $this->assertSame($ulid, Str::ulid());
        $this->assertSame(Str::ulid(), Str::ulid());
        $this->assertSame((string) $ulid, (string) Str::ulid());
        $this->assertSame((string) Str::ulid(), (string) Str::ulid());

        Str::createUlidsNormally();

        $this->assertNotSame(Str::ulid(), Str::ulid());
        $this->assertNotSame((string) Str::ulid(), (string) Str::ulid());
    }

    public function testItCanFreezeUlidsInAClosure(): void
    {
        $ulids = [];

        $ulid = Str::freezeUlids(function ($ulid) use (&$ulids) {
            $ulids[] = $ulid;
            $ulids[] = Str::ulid();
            $ulids[] = Str::ulid();
        });

        $this->assertSame($ulid, $ulids[0]);
        $this->assertSame((string) $ulid, (string) $ulids[0]);
        $this->assertSame((string) $ulids[0], (string) $ulids[1]);
        $this->assertSame($ulids[0], $ulids[1]);
        $this->assertSame((string) $ulids[0], (string) $ulids[1]);
        $this->assertSame($ulids[1], $ulids[2]);
        $this->assertSame((string) $ulids[1], (string) $ulids[2]);
        $this->assertNotSame(Str::ulid(), Str::ulid());
        $this->assertNotSame((string) Str::ulid(), (string) Str::ulid());

        Str::createUlidsNormally();
    }

    public function testItCreatesUlidsNormallyAfterFailureWithinFreezeMethod(): void
    {
        $frozenUlid = new Ulid('01HGJ9Y6P4RT2R4PQJ4M0N9N8C');
        $expectedException = new Exception('Something failed');
        $ulidInsideCallback = null;
        $caughtException = null;

        try {
            Str::freezeUlids(function () use ($expectedException, $frozenUlid, &$ulidInsideCallback): never {
                Str::createUlidsUsing(fn () => $frozenUlid);
                $ulidInsideCallback = (string) Str::ulid();

                throw $expectedException;
            });
        } catch (Exception $exception) {
            $caughtException = $exception;
        }

        $this->assertSame($expectedException, $caughtException);
        $this->assertSame((string) $frozenUlid, $ulidInsideCallback);
        $this->assertNotSame((string) $frozenUlid, (string) Str::ulid());
    }

    public function testItCanSpecifyASequenceOfUlidsToUtilise(): void
    {
        Str::createUlidsUsingSequence([
            0 => ($zeroth = Str::ulid()),
            1 => ($first = Str::ulid()),
            // just generate a random one here...
            3 => ($third = Str::ulid()),
            // continue to generate random ulids...
        ]);

        $retrieved = Str::ulid();
        $this->assertSame($zeroth, $retrieved);
        $this->assertSame((string) $zeroth, (string) $retrieved);

        $retrieved = Str::ulid();
        $this->assertSame($first, $retrieved);
        $this->assertSame((string) $first, (string) $retrieved);

        $retrieved = Str::ulid();
        $this->assertNotContains($retrieved, [$zeroth, $first, $third]);
        $this->assertNotContains((string) $retrieved, [(string) $zeroth, (string) $first, (string) $third]);

        $retrieved = Str::ulid();
        $this->assertSame($third, $retrieved);
        $this->assertSame((string) $third, (string) $retrieved);

        $retrieved = Str::ulid();
        $this->assertNotContains($retrieved, [$zeroth, $first, $third]);
        $this->assertNotContains((string) $retrieved, [(string) $zeroth, (string) $first, (string) $third]);

        Str::createUlidsNormally();
    }

    public function testItCanSpecifyAFallbackForAUlidSequence(): void
    {
        Str::createUlidsUsingSequence(
            [Str::ulid(), Str::ulid()],
            fn (): never => throw new Exception('Out of Ulids'),
        );
        Str::ulid();
        Str::ulid();

        try {
            $this->expectExceptionObject(new Exception('Out of Ulids'));
            Str::ulid();
            $this->fail();
        } finally {
            Str::createUlidsNormally();
        }
    }

    public function testUlidSequenceIsRestoredWhenNormalGenerationThrows(): void
    {
        $sequenceUlid = Str::ulid();
        ThrowingSequenceStr::failNextUlid();
        ThrowingSequenceStr::createUlidsUsingSequence([1 => $sequenceUlid]);

        try {
            ThrowingSequenceStr::ulid();
            $this->fail('Expected ULID generation to fail.');
        } catch (Exception $exception) {
            $this->assertSame('ULID generation failed.', $exception->getMessage());
        }

        $this->assertNotSame($sequenceUlid, ThrowingSequenceStr::ulid());
        $this->assertSame($sequenceUlid, ThrowingSequenceStr::ulid());

        ThrowingSequenceStr::createUlidsNormally();
    }

    public function testFactoriesAcceptNonClosureCallables(): void
    {
        $factory = new class {
            /**
             * Return a fixed UUID.
             */
            public function uuid(): Uuid
            {
                return Uuid::fromString('00000000-0000-0000-0000-000000000000');
            }

            /**
             * Return a fixed ULID.
             */
            public function ulid(): Ulid
            {
                return new Ulid('01ARZ3NDEKTSV4RRFFQ69G5FAV');
            }
        };

        Str::createRandomStringsUsing('strval');
        Str::createUuidsUsing([$factory, 'uuid']);
        Str::createUlidsUsing([$factory, 'ulid']);

        $this->assertSame('7', Str::random(7));
        $this->assertSame('00000000-0000-0000-0000-000000000000', (string) Str::uuid());
        $this->assertSame('01ARZ3NDEKTSV4RRFFQ69G5FAV', (string) Str::ulid());

        Str::createRandomStringsUsing();
        Str::createUuidsUsing();
        Str::createUlidsUsing();

        $this->assertSame(7, strlen(Str::random(7)));
        $this->assertNotSame('00000000-0000-0000-0000-000000000000', (string) Str::uuid());
        $this->assertNotSame('01ARZ3NDEKTSV4RRFFQ69G5FAV', (string) Str::ulid());
    }

    public function testResetFactoryState(): void
    {
        $uuid = Uuid::fromString('00000000-0000-0000-0000-000000000000');
        $ulid = new Ulid('01ARZ3NDEKTSV4RRFFQ69G5FAV');

        Str::macro('factoryResetMacro', fn (): bool => true);
        Str::createRandomStringsUsing(fn (int $length): string => 'random:' . $length);
        Str::createUuidsUsing(fn (): Uuid => $uuid);
        Str::createUlidsUsing(fn (): Ulid => $ulid);

        $this->assertSame('random:7', Str::random(7));
        $this->assertSame((string) $uuid, (string) Str::uuid());
        $this->assertSame((string) $ulid, (string) Str::ulid());

        Str::resetFactoryState();

        $this->assertNotSame('random:7', Str::random(7));
        $this->assertNotSame((string) $uuid, (string) Str::uuid());
        $this->assertNotSame((string) $ulid, (string) Str::ulid());
        $this->assertTrue(Str::hasMacro('factoryResetMacro'));
    }

    public function testPasswordCreation(): void
    {
        $this->assertSame(32, strlen(Str::password()));

        $this->assertStringNotContainsString(' ', Str::password());
        $this->assertStringContainsString(' ', Str::password(spaces: true));

        $this->assertTrue(
            Str::of(Str::password())->contains(['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'])
        );
    }

    public function testPasswordReturnsExactLengthWhenBelowPoolCount(): void
    {
        $this->assertSame(1, strlen(Str::password(1)));
        $this->assertSame(2, strlen(Str::password(2)));
        $this->assertSame(3, strlen(Str::password(3)));
    }

    public function testPasswordWithZeroOrNegativeLengthReturnsEmptyString(): void
    {
        $this->assertSame('', Str::password(0));
        $this->assertSame('', Str::password(-2));
    }

    public function testPasswordThrowsWhenNoPoolsEnabled(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Str::password(32, false, false, false, false);
    }

    public function testToBase64(): void
    {
        $this->assertSame(base64_encode('foo'), Str::toBase64('foo'));
        $this->assertSame(base64_encode('foobar'), Str::toBase64('foobar'));
    }

    public function testFromBase64(): void
    {
        $this->assertSame('foo', Str::fromBase64(base64_encode('foo')));
        $this->assertSame('foobar', Str::fromBase64(base64_encode('foobar'), true));
    }

    #[DataProvider('dataProviderChopStart')]
    public function testChopStart(string $subject, string|array $needle, string $expected): void
    {
        $this->assertSame($expected, Str::chopStart($subject, $needle));
    }

    /**
     * Provide prefixes to remove from strings.
     */
    public static function dataProviderChopStart(): Generator
    {
        yield 'empty subject and needle' => ['', '', ''];
        yield 'empty needle leaves subject' => ['Hypervel', '', 'Hypervel'];
        yield 'first matching needle from array is removed' => ['Ship it', ['', 'Ship '], 'it'];
        yield 'standard http prefix removed' => ['http://hypervel.org', 'http://', 'hypervel.org'];
        yield 'prefix only removed once at start' => ['http://-http://', 'http://', '-http://'];
        yield 'non-matching partial prefix is ignored' => ['http://hypervel.org', 'htp:/', 'http://hypervel.org'];
        yield 'different non-matching prefix is ignored' => ['http://hypervel.org', 'http://www.', 'http://hypervel.org'];
        yield 'prefix not at start is ignored' => ['http://hypervel.org', '-http://', 'http://hypervel.org'];
        yield 'matching prefix selected from array' => ['http://hypervel.org', ['https://', 'http://'], 'hypervel.org'];
        yield 'first matching prefix in ordered array used' => ['http://www.hypervel.org', ['http://', 'www.'], 'www.hypervel.org'];
        yield 'http removed from complex host' => ['http://http-is-fun.test', 'http://', 'http-is-fun.test'];
        yield 'emoji prefix removed' => ['🌊✋', '🌊', '✋'];
        yield 'emoji needle without prefix match is ignored' => ['🌊✋', '✋', '🌊✋'];
        yield 'first emoji removed from emoji sequence' => ['🚀🌟💫', '🚀', '🌟💫'];
        yield 'multibyte emoji sequence prefix removed' => ['🚀🌟💫', '🚀🌟', '💫'];
        yield 'japanese prefix removed' => ['こんにちは世界', 'こんにちは', '世界'];
        yield 'chinese prefix removed' => ['你好世界', '你好', '世界'];
        yield 'arabic prefix removed' => ['مرحبا بك', 'مرحبا ', 'بك'];
        yield 'mixed emoji and ascii prefix removed' => ['🎉Hypervel', '🎉', 'Hypervel'];
        yield 'mixed ascii and emoji prefix removed' => ['Hello🌍World', 'Hello🌍', 'World'];
        yield 'multibyte prefix selected from array' => ['🌊✋🎉', ['🚀', '🌊'], '✋🎉'];
        yield 'multibyte prefix selected from mixed array' => ['こんにちは世界', ['Hello', 'こんにちは'], '世界'];
    }

    #[DataProvider('dataProviderChopEnd')]
    public function testChopEnd(string $subject, string|array $needle, string $expected): void
    {
        $this->assertSame($expected, Str::chopEnd($subject, $needle));
    }

    /**
     * Provide suffixes to remove from strings.
     */
    public static function dataProviderChopEnd(): Generator
    {
        yield 'empty string with empty needle' => ['', '', ''];
        yield 'empty needle leaves subject unchanged' => ['Hypervel', '', 'Hypervel'];
        yield 'matching needle selected from array' => ['Ship it', ['', ' it'], 'Ship'];
        yield 'file extension removed' => ['path/to/file.php', '.php', 'path/to/file'];
        yield 'suffix removed from repeated extension segment' => ['.php-.php', '.php', '.php-'];
        yield 'partial non-matching suffix is ignored' => ['path/to/file.php', '.ph', 'path/to/file.php'];
        yield 'different non-matching suffix is ignored' => ['path/to/file.php', 'foo.php', 'path/to/file.php'];
        yield 'near-matching suffix is ignored' => ['path/to/file.php', '.php-', 'path/to/file.php'];
        yield 'matching suffix selected from array' => ['path/to/file.php', ['.html', '.php'], 'path/to/file'];
        yield 'first matching suffix in ordered array used' => ['path/to/file.php', ['.php', 'file'], 'path/to/file'];
        yield 'suffix removed from complex path' => ['path/to/php.php', '.php', 'path/to/php'];
        yield 'emoji suffix removed' => ['✋🌊', '🌊', '✋'];
        yield 'emoji needle without suffix match is ignored' => ['✋🌊', '✋', '✋🌊'];
        yield 'last emoji removed from emoji sequence' => ['🌟💫🚀', '🚀', '🌟💫'];
        yield 'multibyte emoji sequence suffix removed' => ['🌟💫🚀', '💫🚀', '🌟'];
        yield 'japanese suffix removed' => ['世界こんにちは', 'こんにちは', '世界'];
        yield 'chinese suffix removed' => ['世界你好', '你好', '世界'];
        yield 'arabic suffix removed' => ['بك مرحبا', ' مرحبا', 'بك'];
        yield 'mixed ascii and emoji suffix removed' => ['Hypervel🎉', '🎉', 'Hypervel'];
        yield 'mixed emoji and ascii suffix removed' => ['Hello🌍World', 'World', 'Hello🌍'];
        yield 'multibyte suffix selected from array' => ['🎉✋🌊', ['🚀', '🌊'], '🎉✋'];
        yield 'multibyte suffix selected from mixed array' => ['世界こんにちは', ['Hello', 'こんにちは'], '世界'];
    }

    public function testReplaceMatches(): void
    {
        // Test basic string replacement
        $this->assertSame('foo bar bar', Str::replaceMatches('/baz/', 'bar', 'foo baz bar'));
        $this->assertSame('foo baz baz', Str::replaceMatches('/404/', 'found', 'foo baz baz'));

        // Test with array of patterns
        $this->assertSame('foo XXX YYY', Str::replaceMatches(['/bar/', '/baz/'], ['XXX', 'YYY'], 'foo bar baz'));

        // Test with callback
        $result = Str::replaceMatches('/ba(.)/', function ($match) {
            return 'ba' . strtoupper($match[1]);
        }, 'foo baz bar');

        $this->assertSame('foo baZ baR', $result);

        $result = Str::replaceMatches('/(\d+)/', function ($match) {
            return $match[1] * 2;
        }, 'foo 123 bar 456');

        $this->assertSame('foo 246 bar 912', $result);

        // Test with limit parameter
        $this->assertSame('foo baz baz', Str::replaceMatches('/ba(.)/', 'ba$1', 'foo baz baz', 1));

        $result = Str::replaceMatches('/ba(.)/', function ($match) {
            return 'ba' . strtoupper($match[1]);
        }, 'foo baz baz bar', 1);

        $this->assertSame('foo baZ baz bar', $result);
    }

    #[RequiresPhpExtension('intl')]
    public function testCounted(): void
    {
        $this->assertSame('1 order', Str::counted('order', 1));
        $this->assertSame('2 orders', Str::counted('order', 2));
        $this->assertSame('0 orders', Str::counted('order', 0));
        $this->assertSame('1 child', Str::counted('child', 1));
        $this->assertSame('3 children', Str::counted('child', 3));
        $this->assertSame('1,000 orders', Str::counted('order', 1000));
        $this->assertSame('1 order', Str::counted('order', ['a']));
        $this->assertSame('2 orders', Str::counted('order', ['a', 'b']));
    }

    #[RequiresPhpExtension('intl')]
    public function testPlural(): void
    {
        $this->assertSame('Laracon', Str::plural('Laracon', 1));
        $this->assertSame('Laracon', Str::plural('Laracon', [2025]));

        $this->assertSame('Laracons', Str::plural('Laracon', 3));
        $this->assertSame('Laracons', Str::plural('Laracon', [2024, 2025]));

        $this->assertSame('1 Laracon', Str::plural('Laracon', 1, prependCount: true));
        $this->assertSame('1 Laracon', Str::plural('Laracon', [2025], prependCount: true));

        $this->assertSame('1,000 Laracons', Str::plural('Laracon', 1000, prependCount: true));
        $this->assertSame('2 Laracons', Str::plural('Laracon', [2024, 2025], prependCount: true));
    }

    public function testPluralPascal(): void
    {
        // Test basic functionality with default count
        $this->assertSame('UserGroups', Str::pluralPascal('UserGroup'));
        $this->assertSame('ProductCategories', Str::pluralPascal('ProductCategory'));

        // Test with different count values and array
        $this->assertSame('UserGroups', Str::pluralPascal('UserGroup', 0)); // plural
        $this->assertSame('UserGroup', Str::pluralPascal('UserGroup', 1));  // singular
        $this->assertSame('UserGroups', Str::pluralPascal('UserGroup', 2)); // plural
        $this->assertSame('UserGroups', Str::pluralPascal('UserGroup', []));   // plural (empty array count is 0)

        // Test with Countable
        $countable = new class implements Countable {
            public function count(): int
            {
                return 3;
            }
        };

        $this->assertSame('UserGroups', Str::pluralPascal('UserGroup', $countable));
    }

    public function testPluralStudly(): void
    {
        $this->assertSame('VerifiedHumans', Str::pluralStudly('VerifiedHuman'));
        $this->assertSame('UserFeedback', Str::pluralStudly('UserFeedback'));
        $this->assertSame('VerifiedHuman', Str::pluralStudly('VerifiedHuman', 1));
        $this->assertSame('VerifiedHumans', Str::pluralStudly('VerifiedHuman', 2));
    }

    public function testSingular(): void
    {
        $this->assertSame('child', Str::singular('children'));
        $this->assertSame('mouse', Str::singular('mice'));
        $this->assertSame('Laracon', Str::singular('Laracons'));
    }
}

class ThrowingSequenceStr extends Str
{
    protected static bool $failNextRandomString = false;

    protected static bool $failNextUuid = false;

    protected static bool $failNextUlid = false;

    public static function failNextRandomString(): void
    {
        static::$failNextRandomString = true;
    }

    public static function failNextUuid(): void
    {
        static::$failNextUuid = true;
    }

    public static function failNextUlid(): void
    {
        static::$failNextUlid = true;
    }

    public static function random(int $length = 16): string
    {
        if (static::$randomStringFactory === null && static::$failNextRandomString) {
            static::$failNextRandomString = false;

            throw new Exception('Random string generation failed.');
        }

        return parent::random($length);
    }

    public static function uuid(): Uuid
    {
        if (static::$uuidFactory === null && static::$failNextUuid) {
            static::$failNextUuid = false;

            throw new Exception('UUID generation failed.');
        }

        return parent::uuid();
    }

    public static function ulid(?DateTimeInterface $time = null): Ulid
    {
        if (static::$ulidFactory === null && static::$failNextUlid) {
            static::$failNextUlid = false;

            throw new Exception('ULID generation failed.');
        }

        return parent::ulid($time);
    }
}
