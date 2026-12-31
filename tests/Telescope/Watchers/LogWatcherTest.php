<?php

declare(strict_types=1);

namespace Hypervel\Tests\Telescope\Watchers;

use Hypervel\Log\Context\Repository as ContextRepository;
use Hypervel\Support\CarbonImmutable;
use Hypervel\Telescope\EntryType;
use Hypervel\Telescope\Watchers\LogWatcher;
use Hypervel\Testbench\Attributes\WithConfig;
use Hypervel\Tests\Telescope\FeatureTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use stdClass;

use function compact;
use function in_array;

#[WithConfig('logging.default', 'null')]
class LogWatcherTest extends FeatureTestCase
{
    #[DataProvider('logLevelProvider')]
    #[WithConfig('telescope.watchers', [
        LogWatcher::class => true,
    ])]
    public function testLogWatcherRegistersEntryForAnyLevelByDefault(string $level): void
    {
        $logger = $this->app->make(LoggerInterface::class);

        $logger->{$level}("Logging Level [{$level}].", [
            'user' => 'Claire Redfield',
            'role' => 'Zombie Hunter',
        ]);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::LOG, $entry->type);
        $this->assertSame($level, $entry->content['level']);
        $this->assertSame("Logging Level [{$level}].", $entry->content['message']);
        $this->assertSame('Claire Redfield', $entry->content['context']['user']);
        $this->assertSame('Zombie Hunter', $entry->content['context']['role']);
    }

    #[DataProvider('logLevelProvider')]
    #[WithConfig('telescope.watchers', [
        LogWatcher::class => [
            'enabled' => true,
            'level' => 'error',
        ],
    ])]
    public function testLogWatcherOnlyRegistersEntriesForTheSpecifiedErrorLevelPriority(string $level): void
    {
        $logger = $this->app->make(LoggerInterface::class);

        $logger->{$level}("Logging Level [{$level}].", [
            'user' => 'Claire Redfield',
            'role' => 'Zombie Hunter',
        ]);

        $entry = $this->loadTelescopeEntries()->first();

        if (in_array($level, [LogLevel::EMERGENCY, LogLevel::ALERT, LogLevel::CRITICAL, LogLevel::ERROR])) {
            $this->assertSame(EntryType::LOG, $entry->type);
            $this->assertSame($level, $entry->content['level']);
            $this->assertSame("Logging Level [{$level}].", $entry->content['message']);
            $this->assertSame('Claire Redfield', $entry->content['context']['user']);
            $this->assertSame('Zombie Hunter', $entry->content['context']['role']);
        } else {
            $this->assertNull($entry);
        }
    }

    #[DataProvider('logLevelProvider')]
    #[WithConfig('telescope.watchers', [
        LogWatcher::class => [
            'level' => 'debug',
        ],
    ])]
    public function testLogWatcherOnlyRegistersEntriesForTheSpecifiedDebugLevelPriority(string $level): void
    {
        $logger = $this->app->make(LoggerInterface::class);

        $logger->{$level}("Logging Level [{$level}].", [
            'user' => 'Claire Redfield',
            'role' => 'Zombie Hunter',
        ]);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::LOG, $entry->type);
        $this->assertSame($level, $entry->content['level']);
        $this->assertSame("Logging Level [{$level}].", $entry->content['message']);
        $this->assertSame('Claire Redfield', $entry->content['context']['user']);
        $this->assertSame('Zombie Hunter', $entry->content['context']['role']);
    }

    #[DataProvider('logLevelProvider')]
    #[WithConfig('telescope.watchers', [
        LogWatcher::class => false,
    ])]
    public function testLogWatcherDoNotRegistersEntryWhenDisabledOnTheBooleanFormat(string $level): void
    {
        $logger = $this->app->make(LoggerInterface::class);

        $logger->{$level}("Logging Level [{$level}].", [
            'user' => 'Claire Redfield',
            'role' => 'Zombie Hunter',
        ]);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertNull($entry);
    }

    #[DataProvider('logLevelProvider')]
    #[WithConfig('telescope.watchers', [
        LogWatcher::class => [
            'enabled' => false,
            'level' => 'error',
        ],
    ])]
    public function testLogWatcherDoNotRegistersEntryWhenDisabledOnTheArrayFormat(string $level): void
    {
        $logger = $this->app->make(LoggerInterface::class);

        $logger->{$level}("Logging Level [{$level}].", [
            'user' => 'Claire Redfield',
            'role' => 'Zombie Hunter',
        ]);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertNull($entry);
    }

    public static function logLevelProvider()
    {
        return [
            [LogLevel::EMERGENCY],
            [LogLevel::ALERT],
            [LogLevel::CRITICAL],
            [LogLevel::ERROR],
            [LogLevel::WARNING],
            [LogLevel::NOTICE],
            [LogLevel::INFO],
            [LogLevel::DEBUG],
        ];
    }

    #[WithConfig('telescope.watchers', [
        LogWatcher::class => true,
    ])]
    public function testLogWatcherRegistersEntryWithExceptionKey(): void
    {
        $logger = $this->app->make(LoggerInterface::class);

        $logger->error('Some message', [
            'exception' => 'Some error message',
        ]);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::LOG, $entry->type);
        $this->assertSame('error', $entry->content['level']);
        $this->assertSame('Some message', $entry->content['message']);
        $this->assertSame('Some error message', $entry->content['context']['exception']);
    }

    #[DataProvider('interpolationProvider')]
    #[WithConfig('telescope.watchers', [
        LogWatcher::class => [
            'enabled' => true,
            'level' => 'info',
        ],
    ])]
    public function testLogWatcherInterpolatesMessage(string $message, array $context, string $expectedMessage): void
    {
        $logger = $this->app->make(LoggerInterface::class);

        $logger->info($message, $context);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame(EntryType::LOG, $entry->type);
        $this->assertSame('info', $entry->content['level']);
        $this->assertSame($expectedMessage, $entry->content['message']);
    }

    public static function interpolationProvider()
    {
        $stringableObject = new class {
            public function __toString(): string
            {
                return 'private';
            }
        };

        return [
            'all placeholders replaced' => [
                'User {id} created: {name}.',
                ['id' => 123, 'name' => 'Jill Valentine'],
                'User 123 created: Jill Valentine.',
            ],
            'some placeholders not replaced' => [
                'User {id} created: {name}.',
                ['id' => 456],
                'User 456 created: {name}.',
            ],
            'non-stringable object value' => [
                'Data: {data}, User: {user_id}.',
                ['data' => new stdClass, 'user_id' => 789],
                'Data: {data}, User: 789.',
            ],
            'array value' => [
                'Request data: {payload}.',
                ['payload' => ['a' => 1, 'b' => 2]],
                'Request data: {payload}.',
            ],
            'stringable object value' => [
                'Object: {obj}.',
                ['obj' => $stringableObject],
                'Object: ' . $stringableObject::class . '.',
            ],
            'date includes its offset' => [
                'Expires at {at}',
                ['at' => new CarbonImmutable('2026-12-30 12:00:00', 'UTC')],
                'Expires at 2026-12-30T12:00:00.000000+00:00',
            ],
            'no placeholders present in context' => [
                'Message with {unprovided} placeholder.',
                ['some_other_key' => 'value'],
                'Message with {unprovided} placeholder.',
            ],
            'null value' => [
                'Value is {value}.',
                ['value' => null],
                'Value is {value}.',
            ],
        ];
    }

    #[WithConfig('telescope.watchers', [
        LogWatcher::class => true,
    ])]
    public function testLogContextCapturesMaskedObjectsBeforeTheyChange(): void
    {
        $profile = (object) ['name' => 'Alex'];
        $credentials = new class {
            public string $password = 'private';

            public function __toString(): string
            {
                return $this->password;
            }
        };
        $url = '/reset?token=private';
        $clean = ['name' => 'Sam'];
        $this->app->make(LoggerInterface::class)->info('User {credentials} at {url}', compact('profile', 'credentials', 'url') + ['row' => &$clean]);
        $profile->name = 'changed';
        $clean['password'] = 'private';

        $content = $this->loadTelescopeEntries()->sole()->content;
        $this->assertSame('Alex', $content['context']['profile']['name']);
        $this->assertSame(['name' => 'Sam'], $content['context']['row']);
        $this->assertSame('REDACTED', $content['context']['credentials']);
        $this->assertSame('/reset?token=REDACTED', $content['context']['url']);
        $this->assertSame('User REDACTED at /reset?token=REDACTED', $content['message']);
    }

    #[WithConfig('telescope.watchers', [LogWatcher::class => true])]
    public function testLogWatcherStoresExtraWhenContextFacadeUsed(): void
    {
        ContextRepository::getInstance()->add('trace_id', 'abc-123');
        ContextRepository::getInstance()->add('token', 'sensitive');

        $logger = $this->app->make(LoggerInterface::class);
        $logger->error('Rejected {password}', ['password' => 'sensitive']);

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertSame('Rejected REDACTED', $entry->content['message']);
        $this->assertSame('REDACTED', $entry->content['context']['password']);
        $this->assertSame('REDACTED', $entry->content['extra']['token']);
        $this->assertSame('abc-123', $entry->content['extra']['trace_id']);
    }

    #[WithConfig('telescope.watchers', [
        LogWatcher::class => true,
    ])]
    public function testLogWatcherOmitsExtraWhenContextFacadeNotUsed(): void
    {
        $logger = $this->app->make(LoggerInterface::class);
        $logger->error('test message');

        $entry = $this->loadTelescopeEntries()->first();

        $this->assertArrayNotHasKey('extra', $entry->content);
    }
}
