<?php

declare(strict_types=1);

namespace Hypervel\Http;

use BadMethodCallException;
use Hypervel\Contracts\Support\MessageBag as MessageBagContract;
use Hypervel\Contracts\Support\MessageProvider;
use Hypervel\Contracts\Support\Responsable;
use Hypervel\Session\Store as SessionStore;
use Hypervel\Support\MessageBag;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\ForwardsCalls;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\Uri;
use Hypervel\Support\ViewErrorBag;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\File\UploadedFile as SymfonyUploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse as BaseRedirectResponse;

use function func_get_args;
use function is_array;
use function preg_match;
use function str_starts_with;
use function substr;

class RedirectResponse extends BaseRedirectResponse implements Responsable
{
    use ForwardsCalls, ResponseTrait, Macroable {
        Macroable::__call as macroCall;
    }

    /**
     * The request instance.
     */
    protected ?Request $request = null;

    /**
     * The session store instance.
     */
    protected ?SessionStore $session = null;

    /**
     * Flash a piece of data to the session.
     *
     * @param array<array-key, mixed>|string $key
     * @return $this
     */
    public function with(string|array $key, mixed $value = null): static
    {
        $key = is_array($key) ? $key : [$key => $value];

        foreach ($key as $sessionKey => $sessionValue) {
            // @phpstan-ignore method.nonObject (the redirector gives the response its session and request)
            $this->session->flash((string) $sessionKey, $sessionValue);
        }

        return $this;
    }

    /**
     * Flash an array of input to the session.
     *
     * @param null|array<array-key, mixed> $input
     * @return $this
     */
    public function withInput(?array $input = null): static
    {
        // @phpstan-ignore method.nonObject (the redirector gives the response its session and request)
        $this->session->flashInput($this->removeFilesFromInput(
            // @phpstan-ignore method.nonObject (the redirector gives the response its session and request)
            $input ?? $this->request->input()
        ));

        return $this;
    }

    /**
     * Remove all uploaded files from the given input array.
     *
     * @param array<array-key, mixed> $input
     * @return array<array-key, mixed>
     */
    protected function removeFilesFromInput(array $input): array
    {
        foreach ($input as $key => $value) {
            if (is_array($value)) {
                $input[$key] = $this->removeFilesFromInput($value);
            }

            if ($value instanceof SymfonyUploadedFile) {
                unset($input[$key]);
            }
        }

        return $input;
    }

    /**
     * Flash only the specified input keys to the session.
     *
     * @return $this
     */
    public function onlyInput(): static
    {
        // @phpstan-ignore method.nonObject (the redirector gives the response its session and request)
        return $this->withInput($this->request->only(func_get_args()));
    }

    /**
     * Flash all input except the specified keys to the session.
     *
     * @return $this
     */
    public function exceptInput(): static
    {
        // @phpstan-ignore method.nonObject (the redirector gives the response its session and request)
        return $this->withInput($this->request->except(func_get_args()));
    }

    /**
     * Flash a container of errors to the session.
     *
     * @param array<array-key, mixed>|MessageProvider|string $provider
     * @return $this
     */
    public function withErrors(MessageProvider|array|string $provider, string $key = 'default'): static
    {
        $value = $this->parseErrors($provider);

        // @phpstan-ignore method.nonObject (the redirector gives the response its session and request)
        $errors = $this->session->get('errors', new ViewErrorBag);

        if (! $errors instanceof ViewErrorBag) {
            $errors = new ViewErrorBag;
        }

        // @phpstan-ignore method.nonObject (the redirector gives the response its session and request)
        $this->session->flash(
            'errors',
            $errors->put($key, $value)
        );

        return $this;
    }

    /**
     * Parse the given errors into an appropriate value.
     *
     * @param array<array-key, mixed>|MessageProvider|string $provider
     */
    protected function parseErrors(MessageProvider|array|string $provider): MessageBagContract
    {
        if ($provider instanceof MessageProvider) {
            return $provider->getMessageBag();
        }

        return new MessageBag((array) $provider);
    }

    /**
     * Add a fragment identifier to the URL.
     *
     * @return $this
     */
    public function withFragment(string $fragment): static
    {
        return $this->withoutFragment()
            ->setTargetUrl($this->getTargetUrl() . '#' . Str::after($fragment, '#'));
    }

    /**
     * Remove any fragment identifier from the response URL.
     *
     * @return $this
     */
    public function withoutFragment(): static
    {
        return $this->setTargetUrl(Str::before($this->getTargetUrl(), '#'));
    }

    /**
     * Enforce that the redirect target must have the same host as the current request.
     */
    public function enforceSameOrigin(
        string $fallback,
        bool $validateScheme = true,
        bool $validatePort = true,
    ): static {
        if (preg_match('/[\\\\\x00-\x20\x7F]/', $this->targetUrl) === 1) {
            return $this->setTargetUrl($fallback);
        }

        try {
            $target = Uri::of($this->targetUrl);
        } catch (InvalidArgumentException) {
            return $this->setTargetUrl($fallback);
        }

        // @phpstan-ignore method.nonObject (the redirector gives the response its session and request)
        $current = Uri::of($this->request->getSchemeAndHttpHost());
        $currentHost = $current->host();

        if ($currentHost === null
            || $target->host() !== $currentHost
            || ($validateScheme && $target->scheme() !== $current->scheme())
            || ($validatePort && $target->port() !== $current->port())) {
            return $this->setTargetUrl($fallback);
        }

        return $this->setTargetUrl(
            (string) $target->withUser(null)->withHost($currentHost)
        );
    }

    /**
     * Get the original response content.
     */
    public function getOriginalContent(): mixed
    {
        return null;
    }

    /**
     * Get the request instance.
     */
    public function getRequest(): ?Request
    {
        return $this->request;
    }

    /**
     * Set the request instance.
     *
     * @return $this
     */
    public function setRequest(Request $request): static
    {
        $this->request = $request;

        return $this;
    }

    /**
     * Get the session store instance.
     */
    public function getSession(): ?SessionStore
    {
        return $this->session;
    }

    /**
     * Set the session store instance.
     *
     * @return $this
     */
    public function setSession(SessionStore $session): static
    {
        $this->session = $session;

        return $this;
    }

    /**
     * Create an HTTP response that represents the object.
     *
     * @param Request $request
     * @return $this
     */
    public function toResponse(mixed $request): static
    {
        return $this;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }

    /**
     * Dynamically bind flash data in the session.
     *
     * @param array<array-key, mixed> $parameters
     * @throws BadMethodCallException
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        if (str_starts_with($method, 'with')) {
            return $this->with(Str::snake(substr($method, 4)), $parameters[0]);
        }

        static::throwBadMethodCallException($method);
    }
}
