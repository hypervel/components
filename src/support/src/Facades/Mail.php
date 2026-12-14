<?php

declare(strict_types=1);

namespace Hypervel\Support\Facades;

use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Testing\Fakes\MailFake;

/**
 * @method static \Hypervel\Mail\MailManager addPoolableDriver(string $driver)
 * @method static \Hypervel\Mail\Mailer build(array<string, mixed> $config)
 * @method static \Symfony\Component\Mailer\Transport\TransportInterface createSymfonyTransport(array<string, mixed> $config)
 * @method static \Hypervel\Contracts\Mail\Mailer driver(\UnitEnum|string|null $driver = null)
 * @method static \Hypervel\Mail\MailManager extend(string $driver, \Closure $callback, bool $poolable = false)
 * @method static \Hypervel\Mail\MailManager forgetMailers()
 * @method static \Hypervel\Contracts\Container\Container getApplication()
 * @method static string getDefaultDriver()
 * @method static array<int, string> getPoolableDrivers()
 * @method static \Closure|null getReleaseCallback(string $driver)
 * @method static \Hypervel\Contracts\Mail\Mailer mailer(\UnitEnum|string|null $name = null)
 * @method static void purge(\UnitEnum|string|null $name = null)
 * @method static \Hypervel\Mail\MailManager removePoolableDriver(string $driver)
 * @method static \Hypervel\Mail\MailManager setApplication(\Hypervel\Contracts\Container\Container $app)
 * @method static void setDefaultDriver(\UnitEnum|string $name)
 * @method static \Hypervel\Mail\MailManager setPoolableDrivers(array<array-key, string> $poolableDrivers)
 * @method static \Hypervel\Mail\MailManager setReleaseCallback(string $driver, \Closure $callback)
 * @method static void alwaysFrom(string $address, string|null $name = null)
 * @method static void alwaysReplyTo(string $address, string|null $name = null)
 * @method static void alwaysReturnPath(string $address)
 * @method static void alwaysTo(string $address, string|null $name = null)
 * @method static \Hypervel\Mail\PendingMail bcc(mixed $users, string|null $name = null)
 * @method static \Hypervel\Mail\PendingMail cc(mixed $users, string|null $name = null)
 * @method static void flushMacros()
 * @method static void flushState()
 * @method static \Symfony\Component\Mailer\Transport\TransportInterface getSymfonyTransport()
 * @method static \Hypervel\Contracts\View\Factory getViewFactory()
 * @method static bool hasMacro(string $name)
 * @method static \Hypervel\Mail\SentMessage|null html(string $html, (\Closure(\Hypervel\Mail\Message): mixed)|string $callback)
 * @method static mixed later(\DateInterval|\DateTimeInterface|int $delay, \Hypervel\Contracts\Mail\Mailable $view, \UnitEnum|string|null $queue = null)
 * @method static mixed laterOn(\UnitEnum|string $queue, \DateInterval|\DateTimeInterface|int $delay, \Hypervel\Contracts\Mail\Mailable $view)
 * @method static void macro(string $name, callable|object $macro)
 * @method static void mixin(object $mixin, bool $replace = true)
 * @method static mixed onQueue(\UnitEnum|string|null $queue, \Hypervel\Contracts\Mail\Mailable $view)
 * @method static \Hypervel\Mail\SentMessage|null plain(string $view, array<string, mixed> $data, (\Closure(\Hypervel\Mail\Message): mixed)|string $callback)
 * @method static mixed queue(\Hypervel\Contracts\Mail\Mailable $view, \UnitEnum|string|null $queue = null)
 * @method static mixed queueOn(\UnitEnum|string $queue, \Hypervel\Contracts\Mail\Mailable $view)
 * @method static \Hypervel\Mail\SentMessage|null raw(string $text, (\Closure(\Hypervel\Mail\Message): mixed)|string $callback)
 * @method static string render(array{0: null|\Closure|\Hypervel\Contracts\Support\Htmlable|string, 1: null|\Closure|\Hypervel\Contracts\Support\Htmlable|string}|array{html?: null|\Closure|\Hypervel\Contracts\Support\Htmlable|string, text?: null|\Closure|\Hypervel\Contracts\Support\Htmlable|string, raw?: null|string}|\Closure|string $view, array<string, mixed> $data = [])
 * @method static \Hypervel\Mail\SentMessage|null send(array{0: null|\Closure|\Hypervel\Contracts\Support\Htmlable|string, 1: null|\Closure|\Hypervel\Contracts\Support\Htmlable|string}|array{html?: null|\Closure|\Hypervel\Contracts\Support\Htmlable|string, text?: null|\Closure|\Hypervel\Contracts\Support\Htmlable|string, raw?: null|string}|\Hypervel\Contracts\Mail\Mailable|string $view, array<string, mixed> $data = [], null|(\Closure(\Hypervel\Mail\Message): mixed)|string $callback = null)
 * @method static \Hypervel\Mail\SentMessage|null sendNow(array{0: null|\Closure|\Hypervel\Contracts\Support\Htmlable|string, 1: null|\Closure|\Hypervel\Contracts\Support\Htmlable|string}|array{html?: null|\Closure|\Hypervel\Contracts\Support\Htmlable|string, text?: null|\Closure|\Hypervel\Contracts\Support\Htmlable|string, raw?: null|string}|\Hypervel\Contracts\Mail\Mailable|string $mailable, array<string, mixed> $data = [], null|(\Closure(\Hypervel\Mail\Message): mixed)|string $callback = null)
 * @method static \Hypervel\Mail\Mailer setQueue(\Hypervel\Contracts\Queue\Factory $queue)
 * @method static void setSymfonyTransport(\Symfony\Component\Mailer\Transport\TransportInterface $transport)
 * @method static \Hypervel\Mail\PendingMail to(mixed $users, string|null $name = null)
 * @method static void assertNothingOutgoing()
 * @method static void assertNothingQueued()
 * @method static void assertNothingSent()
 * @method static void assertNotOutgoing(\Closure|string $mailable, callable|null $callback = null)
 * @method static void assertNotQueued(\Closure|string $mailable, null|array<array-key, string>|callable|string $callback = null)
 * @method static void assertNotSent(\Closure|string $mailable, null|array<array-key, string>|callable|string $callback = null)
 * @method static void assertOutgoingCount(int $count)
 * @method static void assertQueued(\Closure|string $mailable, null|array<array-key, string>|callable|int|string $callback = null)
 * @method static void assertQueuedCount(int $count)
 * @method static void assertQueuedOnce(string $mailable)
 * @method static void assertQueuedTimes(string $mailable, int $times = 1)
 * @method static void assertSent(\Closure|string $mailable, null|array<array-key, string>|callable|int|string $callback = null)
 * @method static void assertSentCount(int $count)
 * @method static void assertSentOnce(string $mailable)
 * @method static void assertSentTimes(string $mailable, int $times = 1)
 * @method static bool hasQueued(string $mailable)
 * @method static bool hasSent(string $mailable)
 * @method static \Hypervel\Support\Collection<int, \Hypervel\Contracts\Mail\Mailable> queued(\Closure|string $mailable, callable|null $callback = null)
 * @method static \Hypervel\Support\Collection<int, \Hypervel\Contracts\Mail\Mailable> sent(\Closure|string $mailable, callable|null $callback = null)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Support\Testing\Fakes\MailFake|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Support\Testing\Fakes\MailFake, bool>|TUnlessReturnType : \Hypervel\Support\Testing\Fakes\MailFake|TUnlessReturnType) : \Hypervel\Support\Testing\Fakes\MailFake|TUnlessReturnType) unless<TUnlessParameter, TUnlessReturnType = never>(null|\Closure(\Hypervel\Support\Testing\Fakes\MailFake): TUnlessParameter|TUnlessParameter $value = null, null|callable(\Hypervel\Support\Testing\Fakes\MailFake, TUnlessParameter): (null|TUnlessReturnType|void) $callback = null, null|callable(\Hypervel\Support\Testing\Fakes\MailFake, TUnlessParameter): (null|TUnlessReturnType|void) $default = null)
 * @method static ($callback is null ? ($default is null ? \Hypervel\Support\Testing\Fakes\MailFake|\Hypervel\Support\HigherOrderWhenProxy<\Hypervel\Support\Testing\Fakes\MailFake, bool>|TWhenReturnType : \Hypervel\Support\Testing\Fakes\MailFake|TWhenReturnType) : \Hypervel\Support\Testing\Fakes\MailFake|TWhenReturnType) when<TWhenParameter, TWhenReturnType = never>(null|\Closure(\Hypervel\Support\Testing\Fakes\MailFake): TWhenParameter|TWhenParameter $value = null, null|callable(\Hypervel\Support\Testing\Fakes\MailFake, TWhenParameter): (null|TWhenReturnType|void) $callback = null, null|callable(\Hypervel\Support\Testing\Fakes\MailFake, TWhenParameter): (null|TWhenReturnType|void) $default = null)
 *
 * @see \Hypervel\Mail\MailManager
 * @see \Hypervel\Support\Testing\Fakes\MailFake
 */
class Mail extends Facade
{
    /**
     * Replace the bound instance with a fake.
     *
     * Swaps the resolved facade instance for the worker lifetime.
     */
    #[TestsOnly]
    public static function fake(): MailFake
    {
        $actualMailManager = static::isFake()
            ? static::getFacadeRoot()->manager
            : static::getFacadeRoot();

        return tap(new MailFake($actualMailManager), function ($fake) {
            static::swap($fake);
        });
    }

    /**
     * Get the registered name of the component.
     */
    protected static function getFacadeAccessor(): string
    {
        return 'mail.manager';
    }
}
