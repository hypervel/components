<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser;

use Hypervel\DomainParser\DomainParser;
use Hypervel\Tests\TestCase;
use Pdp\CannotProcessHost;
use Pdp\Domain;
use Pdp\Rules;
use Pdp\TopLevelDomains;
use PHPUnit\Framework\Attributes\DataProvider;
use Stringable;
use TypeError;

use function array_fill;
use function implode;
use function str_repeat;

class DomainParserTest extends TestCase
{
    /**
     * Assert the underlying resolvers are available.
     */
    public function testEngineAccessors(): void
    {
        [$parser, $rules, $domains] = $this->parserAndEngines();

        $this->assertSame($rules, $parser->publicSuffixList());
        $this->assertSame($domains, $parser->topLevelDomainList());
    }

    /**
     * Assert lenient resolution handles valid, unknown, and invalid domains.
     */
    public function testLenientResolution(): void
    {
        $parser = $this->parser();

        $this->assertSame(
            'www.example.co.uk',
            $parser->resolve('www.example.co.uk')->toString(),
        );
        $this->assertFalse(
            $parser->resolve('app.internal')->suffix()->isKnown(),
        );
        $this->assertNull($parser->resolve('bad..label')->value());
        $this->assertNull($parser->resolve('')->value());
    }

    /**
     * Assert strict resolvers return the requested domain classifications.
     */
    public function testStrictDomainResolvers(): void
    {
        $parser = $this->parser();

        $this->assertSame(
            'www.example.com',
            $parser->cookieDomain('www.example.com')->toString(),
        );
        $this->assertSame(
            'myapp.test',
            $parser->cookieDomain('myapp.test')->toString(),
        );
        $this->assertTrue(
            $parser->icannDomain('www.example.com')->suffix()->isICANN(),
        );
        $this->assertTrue(
            $parser
                ->privateDomain('shop.blogspot.com')
                ->suffix()
                ->isPrivate(),
        );
        $this->assertTrue(
            $parser->ianaDomain('www.example.com')->suffix()->isIANA(),
        );
    }

    /**
     * Assert strict resolution failures remain PDP exceptions.
     */
    #[DataProvider('strictFailureProvider')]
    public function testStrictResolutionFailures(string $method, string $domain): void
    {
        $this->expectException(CannotProcessHost::class);

        $this->parser()->{$method}($domain);
    }

    /**
     * Provide strict resolver failures.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function strictFailureProvider(): iterable
    {
        yield 'cookie bare suffix' => ['cookieDomain', 'com'];
        yield 'ICANN unknown suffix' => [
            'icannDomain',
            'example.internal',
        ];
        yield 'private ICANN-only requirement' => [
            'privateDomain',
            'example.com',
        ];
        yield 'IANA unknown suffix' => ['ianaDomain', 'example.internal'];
    }

    /**
     * Assert strict hostname resolution validates and canonicalizes.
     */
    public function testStrictHostnameResolution(): void
    {
        $parser = $this->parser();
        $resolved = $parser->resolveHostname('Shop.Bücher.CO.UK.');

        $this->assertSame(
            'shop.xn--bcher-kva.co.uk',
            $resolved->toString(),
        );
        $this->assertSame(
            'xn--bcher-kva.co.uk',
            $resolved->registrableDomain()->toString(),
        );
        $this->assertSame(
            'www.ck',
            $parser
                ->resolveHostname('www.ck')
                ->registrableDomain()
                ->toString(),
        );
        $this->assertSame(
            'shop.stores.ck',
            $parser
                ->resolveHostname('shop.stores.ck')
                ->registrableDomain()
                ->toString(),
        );
        $this->assertSame(
            'example.internal',
            $parser
                ->resolveHostname('example.internal')
                ->registrableDomain()
                ->toString(),
        );
    }

    /**
     * Assert strict hostname resolution requires a registrable domain.
     */
    public function testHostnameResolutionRequiresRegistrableDomain(): void
    {
        $this->expectException(CannotProcessHost::class);

        $this->parser()->resolveHostname('localhost');
    }

    /**
     * Assert strict hostname methods reject non-host domain names.
     */
    #[DataProvider('strictHostnameFailureProvider')]
    public function testStrictHostnameFailures(
        string $method,
        string $domain,
    ): void {
        $this->expectException(CannotProcessHost::class);

        $this->parser()->{$method}($domain);
    }

    /**
     * Provide strict hostname failures.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function strictHostnameFailureProvider(): iterable
    {
        foreach (['hostname', 'resolveHostname'] as $method) {
            foreach (self::invalidHostnameValues() as $name => $domain) {
                yield "{$method}: {$name}" => [$method, $domain];
            }
        }
    }

    /**
     * Assert strict component helpers return their exact components.
     */
    public function testDomainComponentHelpers(): void
    {
        $parser = $this->parser();

        $this->assertSame(
            'example.co.uk',
            $parser->registrableDomain('www.shop.example.co.uk'),
        );
        $this->assertSame(
            'example',
            $parser->secondLevelDomain('www.shop.example.co.uk'),
        );
        $this->assertSame(
            'www.shop',
            $parser->subdomain('www.shop.example.co.uk'),
        );
        $this->assertSame('co.uk', $parser->suffix('www.shop.example.co.uk'));
        $this->assertNull($parser->subdomain('example.com'));
        $this->assertSame(
            'example.com',
            $parser->registrableDomain('www.example.com.'),
        );
        $this->assertSame('stores.ck', $parser->suffix('shop.stores.ck'));
        $this->assertSame(
            'shop.stores.ck',
            $parser->registrableDomain('shop.stores.ck'),
        );
        $this->assertSame('ck', $parser->suffix('www.ck'));
        $this->assertSame(
            'www.ck',
            $parser->registrableDomain('www.ck'),
        );
    }

    /**
     * Assert IDN conversion uses IDNA 2008.
     */
    public function testIdnConversion(): void
    {
        $parser = $this->parser();

        $this->assertSame(
            'www.xn--bcher-kva.de',
            $parser->toAscii('www.bücher.de'),
        );
        $this->assertSame(
            'www.bücher.de',
            $parser->toUnicode('www.xn--bcher-kva.de'),
        );
    }

    /**
     * Assert strict hostname conversion returns canonical ASCII.
     */
    public function testHostnameConversion(): void
    {
        $parser = $this->parser();
        $stringable = new class implements Stringable {
            public function __toString(): string
            {
                return 'WWW.Bücher.DE.';
            }
        };

        $this->assertSame('example.com', $parser->hostname('Example.COM.'));
        $this->assertSame(
            'www.xn--bcher-kva.de',
            $parser->hostname($stringable),
        );
    }

    /**
     * Assert broad registered-name syntax remains distinct from hostnames.
     */
    #[DataProvider('domainNameProvider')]
    public function testDomainNamePredicate(string $domain, bool $expected): void
    {
        $this->assertSame($expected, $this->parser()->isDomainName($domain));
    }

    /**
     * Provide syntactic domain-name cases.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function domainNameProvider(): iterable
    {
        $prefix = str_repeat(str_repeat('a', 63) . '.', 3);
        $maximum = $prefix . str_repeat('b', 61);
        yield 'maximum length' => [$maximum, true];
        yield 'maximum length with root' => [$maximum . '.', true];
        yield 'over maximum length' => [$maximum . 'b', false];
        yield 'over maximum length with root' => [$maximum . 'b.', false];
        yield 'unicode name within the ASCII byte limit' => [implode('.', array_fill(0, 4, str_repeat('é', 34))), true];
        yield 'normal domain' => ['example.com', true];
        yield 'single label' => ['localhost', true];
        yield 'absolute domain' => ['example.com.', true];
        yield 'wildcard domain name' => ['*.example.com', true];
        yield 'underscored domain name' => ['_service.example.com', true];
        yield 'short IPv4 form as a registered name' => ['127.1', true];
        yield 'decimal IPv4 form as a registered name' => ['2130706433', true];
        yield 'hex IPv4 form as a registered name' => ['0x7f000001', true];
        yield 'octal IPv4 form as a registered name' => ['0177.0.0.1', true];
        yield 'too many numeric labels as a registered name' => [
            '1.2.3.4.5',
            true,
        ];
        yield 'numeric final label as a registered name' => [
            'example.123',
            true,
        ];
        yield 'empty hex number as a registered name' => ['0x', true];
        yield 'empty hex final label as a registered name' => [
            'example.0x',
            true,
        ];
        yield 'empty' => ['', false];
        yield 'root only' => ['.', false];
        yield 'malformed' => ['bad..label', false];
        yield 'IPv4' => ['127.0.0.1', false];
        yield 'IPv6' => ['2001:db8::1', false];
    }

    /**
     * Assert hostname checks enforce HTTP host grammar.
     */
    #[DataProvider('hostnameProvider')]
    public function testHostnamePredicate(string $domain, bool $expected): void
    {
        $this->assertSame($expected, $this->parser()->isHostname($domain));
    }

    /**
     * Provide hostname cases.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function hostnameProvider(): iterable
    {
        yield 'normal hostname' => ['example.com', true];
        yield 'single label' => ['localhost', true];
        yield 'absolute hostname' => ['example.com.', true];
        yield 'Unicode hostname' => ['www.bücher.de', true];
        yield 'unknown suffix' => ['example.internal', true];
        yield 'numeric non-final labels' => [
            '1.2.3.4.example.com',
            true,
        ];
        yield 'non-number hex-like suffix' => ['example.0xg', true];
        yield 'maximum label length' => [
            str_repeat('a', 63) . '.com',
            true,
        ];
        yield 'maximum length' => [
            str_repeat('a.', 126) . 'a',
            true,
        ];

        foreach (self::invalidHostnameValues() as $name => $domain) {
            yield $name => [$domain, false];
        }
    }

    /**
     * Provide invalid hostname values.
     *
     * @return iterable<string, string>
     */
    protected static function invalidHostnameValues(): iterable
    {
        yield 'empty' => '';
        yield 'root only' => '.';
        yield 'wildcard' => '*.example.com';
        yield 'underscore' => '_service.example.com';
        yield 'leading hyphen' => '-bad.example.com';
        yield 'trailing hyphen' => 'bad-.example.com';
        yield 'IPv4' => '127.0.0.1';
        yield 'IPv6' => '2001:db8::1';
        yield 'short IPv4 form' => '127.1';
        yield 'decimal IPv4 form' => '2130706433';
        yield 'hex IPv4 form' => '0x7f000001';
        yield 'octal IPv4 form' => '0177.0.0.1';
        yield 'too many numeric labels' => '1.2.3.4.5';
        yield 'numeric final label' => 'example.123';
        yield 'empty hex number' => '0x';
        yield 'empty hex final label' => 'example.0x';
        yield 'uppercase hex final label' => 'example.0X7F';
        yield 'scheme and path' => 'https://example.com/path';
        yield 'path' => 'example.com/path';
        yield 'malformed separator' => 'bad..label';
        yield 'overlong label' => str_repeat('a', 64) . '.com';
        yield 'overlong hostname' => str_repeat('a.', 127) . 'a';
    }

    /**
     * Assert PSL and IANA suffix predicates remain distinct.
     */
    public function testSuffixPredicates(): void
    {
        $parser = $this->parser();

        $this->assertTrue($parser->hasKnownSuffix('example.com'));
        $this->assertTrue($parser->hasIcannSuffix('example.com'));
        $this->assertFalse($parser->hasPrivateSuffix('example.com'));
        $this->assertTrue($parser->hasPrivateSuffix('shop.blogspot.com'));
        $this->assertTrue($parser->hasKnownSuffix('shop.blogspot.com'));
        $this->assertTrue($parser->hasIanaSuffix('shop.blogspot.com'));
        $this->assertFalse($parser->hasKnownSuffix('example.internal'));
        $this->assertFalse($parser->hasIanaSuffix('example.internal'));
        $this->assertFalse($parser->hasIanaSuffix('com'));
        $this->assertFalse($parser->hasKnownSuffix('bad..label'));
    }

    /**
     * Assert exact IANA top-level-domain checks.
     */
    #[DataProvider('topLevelDomainProvider')]
    public function testTopLevelDomainPredicate(
        string $domain,
        bool $expected,
    ): void {
        $this->assertSame(
            $expected,
            $this->parser()->isTopLevelDomain($domain),
        );
    }

    /**
     * Provide top-level-domain cases.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function topLevelDomainProvider(): iterable
    {
        yield 'ASCII' => ['com', true];
        yield 'absolute ASCII' => ['com.', true];
        yield 'Unicode IDN' => ['рф', true];
        yield 'ASCII IDN' => ['xn--p1ai', true];
        yield 'unknown' => ['internal', false];
        yield 'empty' => ['', false];
        yield 'multiple labels' => ['co.uk', false];
    }

    /**
     * Assert useful PDP and Stringable inputs are accepted.
     */
    public function testSupportedObjectInputs(): void
    {
        $parser = $this->parser();
        $host = Domain::fromIDNA2008('www.example.com');
        $provider = $parser->resolve('www.example.com');
        $stringable = new class implements Stringable {
            public function __toString(): string
            {
                return 'www.example.com';
            }
        };

        $this->assertSame(
            'www.example.com',
            $parser->resolve($host)->toString(),
        );
        $this->assertSame(
            'www.example.com',
            $parser->resolve($provider)->toString(),
        );
        $this->assertSame(
            'www.example.com',
            $parser->resolve($stringable)->toString(),
        );
        $this->assertSame(
            'www.example.com',
            $parser->resolveHostname($host)->toString(),
        );
        $this->assertSame(
            'www.example.com',
            $parser->resolveHostname($provider)->toString(),
        );
    }

    /**
     * Assert permissive PDP scalar inputs are not exposed by the package.
     */
    #[DataProvider('unsupportedInputProvider')]
    public function testUnsupportedScalarInputsThrowTypeError(mixed $value): void
    {
        $this->expectException(TypeError::class);

        $this->parser()->resolve($value);
    }

    /**
     * Provide unsupported package inputs.
     *
     * @return iterable<string, array{mixed}>
     */
    public static function unsupportedInputProvider(): iterable
    {
        yield 'integer' => [123];
        yield 'null' => [null];
    }

    /**
     * Create a domain parser.
     */
    protected function parser(): DomainParser
    {
        return $this->parserAndEngines()[0];
    }

    /**
     * Create a parser and its engines.
     *
     * @return array{DomainParser, Rules, TopLevelDomains}
     */
    protected function parserAndEngines(): array
    {
        $rules = Rules::fromString(
            $this->fixture('public_suffix_list.dat'),
        );
        $domains = TopLevelDomains::fromString(
            $this->fixture('tlds-alpha-by-domain.txt'),
        );

        return [new DomainParser($rules, $domains), $rules, $domains];
    }

    /**
     * Read a domain-resource fixture.
     */
    protected function fixture(string $filename): string
    {
        return (string) file_get_contents(
            __DIR__ . '/Fixtures/' . $filename,
        );
    }
}
