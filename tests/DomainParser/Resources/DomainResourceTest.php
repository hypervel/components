<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser\Resources;

use Hypervel\DomainParser\Resources\DomainResource;
use Hypervel\Tests\TestCase;
use Pdp\ResourceUri;
use Pdp\Rules;
use Pdp\TopLevelDomains;
use Pdp\UnableToLoadPublicSuffixList;
use Pdp\UnableToLoadTopLevelDomainList;
use PHPUnit\Framework\Attributes\DataProvider;
use UnexpectedValueException;

use function dirname;
use function rtrim;
use function str_replace;

class DomainResourceTest extends TestCase
{
    /**
     * Assert each resource exposes its official metadata.
     */
    public function testResourceMetadata(): void
    {
        $this->assertSame(
            ResourceUri::PUBLIC_SUFFIX_LIST_URI,
            DomainResource::PublicSuffixList->sourceUrl(),
        );
        $this->assertSame(
            'public_suffix_list.dat',
            DomainResource::PublicSuffixList->filename(),
        );
        $this->assertSame(
            'Public Suffix List',
            DomainResource::PublicSuffixList->displayName(),
        );
        $this->assertSame(
            ResourceUri::TOP_LEVEL_DOMAIN_LIST_URI,
            DomainResource::TopLevelDomainList->sourceUrl(),
        );
        $this->assertSame(
            'tlds-alpha-by-domain.txt',
            DomainResource::TopLevelDomainList->filename(),
        );
        $this->assertSame(
            'IANA top-level-domain list',
            DomainResource::TopLevelDomainList->displayName(),
        );
    }

    /**
     * Assert versions are extracted from the official headers.
     */
    public function testResourceVersions(): void
    {
        $this->assertSame(
            '2026-07-22_12-00-00_UTC',
            DomainResource::PublicSuffixList->version(
                $this->fixture('public_suffix_list.dat'),
            ),
        );
        $this->assertSame(
            '2026072200',
            DomainResource::TopLevelDomainList->version(
                $this->fixture('tlds-alpha-by-domain.txt'),
            ),
        );
    }

    /**
     * Assert missing and malformed version headers are rejected.
     */
    #[DataProvider('invalidVersionProvider')]
    public function testInvalidVersionHeadersAreRejected(
        DomainResource $resource,
        string $contents,
    ): void {
        $this->expectException(UnexpectedValueException::class);

        $resource->version($contents);
    }

    /**
     * Provide invalid resource version headers.
     *
     * @return iterable<string, array{DomainResource, string}>
     */
    public static function invalidVersionProvider(): iterable
    {
        yield 'missing PSL header' => [
            DomainResource::PublicSuffixList,
            '// no version',
        ];
        yield 'malformed PSL timestamp' => [
            DomainResource::PublicSuffixList,
            '// VERSION: 2026-7-22_12-00-00_UTC',
        ];
        yield 'missing IANA header' => [
            DomainResource::TopLevelDomainList,
            'COM',
        ];
        yield 'malformed IANA serial' => [
            DomainResource::TopLevelDomainList,
            '# Version 20260722, Last Updated Wed Jul 22 07:07:01 2026 UTC',
        ];
    }

    /**
     * Assert resource versions compare lexically within their own format.
     */
    #[DataProvider('resourceVersionProvider')]
    public function testResourceVersionComparison(
        DomainResource $resource,
        string $older,
        string $current,
        string $newer,
    ): void {
        $this->assertTrue($resource->isNewer($newer, $current));
        $this->assertFalse($resource->isNewer($current, $current));
        $this->assertFalse($resource->isNewer($older, $current));
    }

    /**
     * Provide ordered versions in each official format.
     *
     * @return iterable<string, array{DomainResource, string, string, string}>
     */
    public static function resourceVersionProvider(): iterable
    {
        yield 'Public Suffix List' => [
            DomainResource::PublicSuffixList,
            '2026-07-21_12-00-00_UTC',
            '2026-07-22_12-00-00_UTC',
            '2026-07-23_12-00-00_UTC',
        ];
        yield 'IANA top-level-domain list' => [
            DomainResource::TopLevelDomainList,
            '2026072100',
            '2026072200',
            '2026072300',
        ];
    }

    /**
     * Assert a complete Public Suffix List is parsed.
     */
    public function testPublicSuffixListIsParsed(): void
    {
        $rules = DomainResource::PublicSuffixList->parse(
            $this->fixture('public_suffix_list.dat'),
        );

        $this->assertInstanceOf(Rules::class, $rules);
        $this->assertTrue(
            $rules->getICANNDomain('www.example.co.uk')->suffix()->isICANN(),
        );
        $this->assertTrue(
            $rules->getPrivateDomain('shop.blogspot.com')->suffix()->isPrivate(),
        );
    }

    /**
     * Assert a complete IANA list is parsed.
     */
    public function testTopLevelDomainListIsParsed(): void
    {
        $domains = DomainResource::TopLevelDomainList->parse(
            $this->fixture('tlds-alpha-by-domain.txt'),
        );

        $this->assertInstanceOf(TopLevelDomains::class, $domains);
        $this->assertSame('2026072200', $domains->version());
        $this->assertSame(5, $domains->count());
        $this->assertTrue(
            $domains->getIANADomain('example.com')->suffix()->isIANA(),
        );
    }

    /**
     * Assert incomplete Public Suffix List framing is rejected.
     */
    #[DataProvider('incompletePublicSuffixListProvider')]
    public function testIncompletePublicSuffixListIsRejected(string $contents): void
    {
        $this->expectException(UnexpectedValueException::class);

        DomainResource::PublicSuffixList->parse($contents);
    }

    /**
     * Provide incomplete Public Suffix List bodies.
     *
     * @return iterable<string, array{string}>
     */
    public static function incompletePublicSuffixListProvider(): iterable
    {
        yield 'header only' => [
            "// VERSION: 2026-07-22_12-00-00_UTC\n",
        ];
        yield 'missing private section' => [
            <<<'PSL'
// ===BEGIN ICANN DOMAINS===
com
// ===END ICANN DOMAINS===
PSL,
        ];
        yield 'sections reordered' => [
            <<<'PSL'
// ===BEGIN PRIVATE DOMAINS===
blogspot.com
// ===END PRIVATE DOMAINS===
// ===BEGIN ICANN DOMAINS===
com
// ===END ICANN DOMAINS===
PSL,
        ];
        yield 'empty ICANN section' => [
            <<<'PSL'
// ===BEGIN ICANN DOMAINS===
// comment
// ===END ICANN DOMAINS===
// ===BEGIN PRIVATE DOMAINS===
blogspot.com
// ===END PRIVATE DOMAINS===
PSL,
        ];
        yield 'empty private section' => [
            <<<'PSL'
// ===BEGIN ICANN DOMAINS===
com
// ===END ICANN DOMAINS===
// ===BEGIN PRIVATE DOMAINS===
// comment
// ===END PRIVATE DOMAINS===
PSL,
        ];
    }

    /**
     * Assert Public Suffix List rules with invalid IDNA input are rejected.
     */
    public function testInvalidIdnaPublicSuffixListRuleIsRejected(): void
    {
        $this->expectException(UnableToLoadPublicSuffixList::class);

        DomainResource::PublicSuffixList->parse(
            str_replace(
                "\ncom\n",
                "\n\xFF\n",
                $this->fixture('public_suffix_list.dat'),
            ),
        );
    }

    /**
     * Assert an empty IANA list is rejected.
     */
    public function testEmptyTopLevelDomainListIsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);

        DomainResource::TopLevelDomainList->parse(
            "# Version 2026072200, Last Updated Wed Jul 22 07:07:01 2026 UTC\n",
        );
    }

    /**
     * Assert a missing IANA trailing newline is rejected.
     */
    public function testTopLevelDomainListWithoutTrailingNewlineIsRejected(): void
    {
        $this->expectException(UnexpectedValueException::class);

        DomainResource::TopLevelDomainList->parse(
            rtrim($this->fixture('tlds-alpha-by-domain.txt'), "\n"),
        );
    }

    /**
     * Assert malformed IANA records are rejected by PDP.
     */
    public function testMalformedTopLevelDomainRecordIsRejected(): void
    {
        $this->expectException(UnableToLoadTopLevelDomainList::class);

        DomainResource::TopLevelDomainList->parse(
            "# Version 2026072200, Last Updated Wed Jul 22 07:07:01 2026 UTC\nBAD LABEL\n",
        );
    }

    /**
     * Read a domain-resource fixture.
     */
    protected function fixture(string $filename): string
    {
        return (string) file_get_contents(
            dirname(__DIR__) . '/Fixtures/' . $filename,
        );
    }
}
