<?php

declare(strict_types=1);

namespace Hypervel\Http;

use ArgumentCountError;
use BadMethodCallException;
use Hypervel\Contracts\Support\MessageBag as MessageBagContract;
use Hypervel\Contracts\Support\MessageProvider;
use Hypervel\Contracts\Support\Responsable;
use Hypervel\Session\Store as SessionStore;
use Hypervel\Support\MessageBag;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\ForwardsCalls;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\RedirectResponse as BaseRedirectResponse;

use function func_num_args;
use function is_array;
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
    protected Request $request;

    /**
     * The session store instance.
     */
    protected SessionStore $session;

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
            $this->session->flash((string) $sessionKey, $sessionValue);
        }

        return $this;
    }

    public function withInput(): static
    {
        if (func_num_args() !== 0) {
            throw new ArgumentCountError('withInput() flashes the request input. Use session()->flashInput() for explicit values.');
        }

        $this->session->flashInput($this->request->input());

        return $this;
    }

    /** @param array<int, string>|string $keys */
    public function onlyInput(array|string $keys): static
    {
        if (func_num_args() !== 1) {
            throw new ArgumentCountError('Pass one name or one array of names to onlyInput().');
        }

        $this->session->flashInput($this->request->only($keys));

        return $this;
    }

    /** @param array<int, string>|string $keys */
    public function exceptInput(array|string $keys): static
    {
        if (func_num_args() !== 1) {
            throw new ArgumentCountError('Pass one name or one array of names to exceptInput().');
        }

        $this->session->flashInput($this->request->except($keys));

        return $this;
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

        $errors = $this->session->get('errors', new ViewErrorBag);

        if (! $errors instanceof ViewErrorBag) {
            $errors = new ViewErrorBag;
        }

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
        $url = $this->request->sameOriginUrl($this->targetUrl, $validateScheme, $validatePort);

        return $this->setTargetUrl($url ?? $fallback);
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
        return $this->request ?? null;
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
        return $this->session ?? null;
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
