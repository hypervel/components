<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console;

use Hypervel\Foundation\Console\ChannelListCommand;
use Hypervel\Support\Facades\Broadcast;
use Hypervel\Testbench\TestCase;

use function substr_count;

class ChannelListCommandTest extends TestCase
{
    public function testDoesNotWarnAboutBroadcastServiceProvider(): void
    {
        $this->artisan('channel:list')
            ->assertOutputMissing('BroadcastServiceProvider')
            ->assertSuccessful();
    }

    public function testItDisplaysAnErrorWhenThereAreNoChannels(): void
    {
        $this->artisan('channel:list')
            ->assertOutputContains("Your application doesn't have any private broadcasting channels.")
            ->assertSuccessful();
    }

    public function testItListsRegisteredChannelsOnANarrowTerminal(): void
    {
        ChannelListCommand::resolveTerminalWidthUsing(static fn (): int => 20);
        Broadcast::channel('orders.{order}', fn (): bool => true);

        $this->artisan('channel:list')
            ->assertOutputContains('orders.{order}')
            ->assertOutputContains('Showing [1] private channels')
            ->assertSuccessful();
    }

    public function testItFormatsCallableArrayAndInvokableObjectChannels(): void
    {
        Broadcast::channel('static.{order}', [ChannelListTestAuthorizer::class, 'authorizeStatic']);
        Broadcast::channel('instance.{order}', [new ChannelListTestAuthorizer, 'authorizeInstance']);
        Broadcast::channel('invokable.{order}', new ChannelListTestInvokableAuthorizer);

        $this->artisan('channel:list')
            ->assertOutputContains(ChannelListTestAuthorizer::class . '@authorizeStatic')
            ->assertOutputContains(ChannelListTestAuthorizer::class . '@authorizeInstance')
            ->assertOutputContains(ChannelListTestInvokableAuthorizer::class)
            ->assertOutputContains('Showing [3] private channels')
            ->assertSuccessful();
    }

    public function testItMarksGlobalChannelsAndRendersBothRowsOnPatternCollisionIncludingSameCallback(): void
    {
        Broadcast::channel('orders.{order}', fn (): bool => true);
        Broadcast::channel('orders.{order}', fn (): bool => true, ['global' => true]);
        Broadcast::channel('updates', ChannelListTestInvokableAuthorizer::class);
        Broadcast::channel('updates', ChannelListTestInvokableAuthorizer::class, ['global' => true]);
        Broadcast::channel('status', ChannelListTestAuthorizer::class, ['global' => true]);

        $this->assertSame(
            ['orders.{order}', 'updates', 'status'],
            Broadcast::getChannels()->keys()->all(),
        );

        $output = $this->artisan('channel:list')->assertSuccessful()->output();

        $this->assertStringContainsString('orders.{order}', $output);
        $this->assertStringContainsString('status', $output);
        $this->assertStringContainsString('Showing [5] private channels', $output);
        $this->assertSame(3, substr_count($output, 'global'));
    }
}

class ChannelListTestAuthorizer
{
    public static function authorizeStatic(): bool
    {
        return true;
    }

    public function authorizeInstance(): bool
    {
        return true;
    }
}

class ChannelListTestInvokableAuthorizer
{
    public function __invoke(): bool
    {
        return true;
    }
}
