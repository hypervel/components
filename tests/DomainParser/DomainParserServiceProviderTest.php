<?php

declare(strict_types=1);

namespace Hypervel\Tests\DomainParser;

use Hypervel\Console\Scheduling\Event;
use Hypervel\Console\Scheduling\Schedule;
use Hypervel\Container\Container;
use Hypervel\Contracts\Console\Kernel;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\DomainParser\Console\UpdateCommand;
use Hypervel\DomainParser\DomainParser;
use Hypervel\DomainParser\DomainParserServiceProvider;
use Hypervel\DomainParser\Resources\CurrentPublicSuffixList;
use Hypervel\DomainParser\Resources\CurrentTopLevelDomainList;
use Hypervel\DomainParser\Resources\DomainResources;
use Hypervel\Support\ProviderRegistrations;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Testbench\TestCase;
use InvalidArgumentException;
use Pdp\PublicSuffixList;
use Pdp\TopLevelDomainList;
use PHPUnit\Framework\Attributes\TestWith;

use function array_filter;
use function array_values;
use function dirname;
use function str_contains;

class DomainParserServiceProviderTest extends TestCase
{
    /**
     * Get package providers.
     */
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            DomainParserServiceProvider::class,
        ];
    }

    public function testANullableParameterReceivesTheParserOnlyWhenTheProviderIsRegistered(): void
    {
        $optional = static fn (?DomainParser $parser = null): ?DomainParser => $parser;

        $this->assertSame($this->app->make(DomainParser::class), $this->app->call($optional));
        $this->assertNull((new Container)->call($optional));
    }

    #[TestWith(['icannDomain', 'getICANNDomain', 'www.example.com.', 'com'])]
    #[TestWith(['privateDomain', 'getPrivateDomain', 'shop.blogspot.com.', 'blogspot.com'])]
    public function testStrictSectionLookupPreservesAbsoluteDomains(
        string $parserMethod,
        string $listMethod,
        string $hostname,
        string $suffix,
    ): void {
        // @TODO Re-enable these cases once the installed PHP Domain Parser includes this fix:
        // https://github.com/jeremykendall/php-domain-parser/pull/374
        $this->markTestSkipped('PHP Domain Parser 6.4.1 rejects the trailing root dot in ICANN and private lookups.');

        $parser = $this->app->make(DomainParser::class);
        $list = $this->app->make(PublicSuffixList::class);

        foreach ([$list->{$listMethod}($hostname), $parser->{$parserMethod}($hostname)] as $resolved) {
            $this->assertSame($hostname, $resolved->toString());
            $this->assertSame($suffix, $resolved->suffix()->toString());
        }
    }

    /**
     * Assert the provider merges its default configuration.
     */
    public function testProviderMergesDefaultConfiguration(): void
    {
        $config = $this->app->make('config');

        $this->assertSame(
            300,
            $config->integer('domain-parser.reload_check_seconds'),
        );
        $this->assertSame(
            '17 4 * * *',
            $config->string('domain-parser.updates.schedule'),
        );
    }

    /**
     * Assert the provider publishes its configuration.
     */
    public function testProviderPublishesConfiguration(): void
    {
        $paths = $this->app->make(ProviderRegistrations::class)->pathsToPublish(
            DomainParserServiceProvider::class,
            'domain-parser-config',
        );

        $this->assertSame(
            [
                dirname(__DIR__, 2)
                . '/src/domain-parser/config/domain-parser.php' => config_path('domain-parser.php'),
            ],
            $paths,
        );
    }

    /**
     * Assert the parser and the PDP interfaces resolve the same stable live delegators.
     */
    public function testParserAndPdpInterfacesResolveLiveDelegators(): void
    {
        $publicSuffixList = $this->app->make(PublicSuffixList::class);
        $topLevelDomainList = $this->app->make(TopLevelDomainList::class);

        $this->assertInstanceOf(
            CurrentPublicSuffixList::class,
            $publicSuffixList,
        );
        $this->assertInstanceOf(
            CurrentTopLevelDomainList::class,
            $topLevelDomainList,
        );
        $this->assertSame(
            $publicSuffixList,
            $this->app->make(PublicSuffixList::class),
        );
        $this->assertSame(
            $topLevelDomainList,
            $this->app->make(TopLevelDomainList::class),
        );

        $parser = $this->app->make(DomainParser::class);

        $this->assertSame($publicSuffixList, $parser->publicSuffixList());
        $this->assertSame($topLevelDomainList, $parser->topLevelDomainList());
        $this->assertSame('example.com', $parser->registrableDomain('www.example.com'));
    }

    /**
     * Assert the resource owner is one worker-lifetime singleton.
     */
    public function testResourceOwnerIsSingleton(): void
    {
        $this->assertSame(
            $this->app->make(DomainResources::class),
            $this->app->make(DomainResources::class),
        );
    }

    /**
     * Assert the updater command is registered for console applications.
     */
    public function testUpdateCommandIsRegistered(): void
    {
        $commands = $this->app->make(Kernel::class)->all();

        $this->assertInstanceOf(
            UpdateCommand::class,
            $commands['domain-parser:update'],
        );
    }

    /**
     * Assert one per-node update command uses the default cron expression.
     */
    public function testUpdateCommandIsScheduledWithoutMutexes(): void
    {
        $events = $this->domainParserEvents();

        $this->assertCount(1, $events);
        $this->assertSame('17 4 * * *', $events[0]->expression);
        $this->assertFalse($events[0]->onOneServer);
        $this->assertFalse($events[0]->withoutOverlapping);
        $this->assertTrue($events[0]->runInBackground);
    }

    /**
     * Assert schedule configuration controls the cron expression.
     */
    #[WithConfig('domain-parser.updates', ['enabled' => true, 'schedule' => '5 3 * * 2'])]
    public function testScheduleCronCanBeConfigured(): void
    {
        $this->assertSame(
            '5 3 * * 2',
            $this->domainParserEvents()[0]->expression,
        );
    }

    #[WithConfig('domain-parser.updates.enabled', false)]
    public function testUpdatesCanBeDisabled(): void
    {
        $this->assertSame([], $this->domainParserEvents());
    }

    /**
     * Assert invalid reload configuration fails through the typed getter.
     */
    #[WithConfig('domain-parser.reload_check_seconds', 'five')]
    public function testInvalidReloadConfigurationFailsLoudly(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->app->make(DomainResources::class);
    }

    /**
     * Get scheduled domain-parser events.
     *
     * @return list<Event>
     */
    protected function domainParserEvents(): array
    {
        return array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            fn (Event $event): bool => str_contains(
                (string) $event->command,
                'domain-parser:update',
            ),
        ));
    }
}
