<?php

declare(strict_types=1);

namespace Hypervel\Session;

use Closure;
use Hypervel\Auth\Events\PasswordConfirmed;
use Hypervel\Auth\PasswordConfirmation;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Auth\Factory as AuthFactory;
use Hypervel\Contracts\Cache\Repository as CacheRepository;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Session\Session;
use Hypervel\Http\Request;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Facades\Cache;
use Hypervel\Support\Facades\Date;
use Hypervel\Support\Json;
use Hypervel\Support\MessageBag;
use Hypervel\Support\SensitiveFields;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\Uri;
use Hypervel\Support\ViewErrorBag;
use InvalidArgumentException;
use RuntimeException;
use SessionHandlerInterface;
use stdClass;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use UnitEnum;

use function array_diff;
use function array_key_exists;
use function array_map;
use function array_merge;
use function array_replace;
use function array_unique;
use function count;
use function func_get_args;
use function func_num_args;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function is_array;
use function is_null;
use function is_string;
use function json_decode;
use function json_encode;
use function serialize;
use function spl_object_id;
use function sprintf;
use function str_contains;
use function unserialize;

class Store implements Session
{
    use Macroable;

    /**
     * The context key used to store the active session for the current request.
     */
    public const string CONTEXT_KEY = '__session.store';

    /**
     * Context key for a store's session data.
     */
    public const string STATE_CONTEXT_KEY_PREFIX = '__session.store.state.';

    /**
     * Context key for whether the session is read-only.
     */
    protected const string READ_ONLY_CONTEXT_KEY_PREFIX = '__session.store.read_only.';

    /**
     * The supported session serialization strategies.
     */
    protected const array SUPPORTED_SERIALIZATIONS = ['json', 'php'];

    /**
     * The length of CSRF token strings.
     */
    protected const int CSRF_TOKEN_LENGTH = 40;

    /**
     * The context key for this store's session data.
     */
    protected readonly string $stateContextKey;

    /**
     * The context key for whether this session is read-only.
     */
    protected readonly string $readOnlyContextKey;

    /** @var array{names: array<array-key, true>, paths: array<array-key, array<array-key, mixed>|true>} */
    private array $excludedInput = [
        'names' => ['password' => true, 'password_confirmation' => true, 'current_password' => true, 'recovery_code' => true],
        'paths' => [],
    ];

    /**
     * Create a new session instance.
     *
     * @param string $name the session name
     * @param SessionHandlerInterface $handler the session handler implementation
     * @param string $serialization the session store's serialization strategy
     * @param list<string> $dontFlash Additional field names or exact dotted paths
     */
    public function __construct(
        protected string $name,
        protected SessionHandlerInterface $handler,
        ?string $id = null,
        protected string $serialization = 'php',
        array $dontFlash = [],
    ) {
        if (! in_array($serialization, self::SUPPORTED_SERIALIZATIONS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Session serialization [%s] is not supported. Supported: "%s".',
                $serialization,
                implode('", "', self::SUPPORTED_SERIALIZATIONS),
            ));
        }

        if ($dontFlash !== []) {
            $this->excludedInput = SensitiveFields::add($this->excludedInput, $dontFlash);
        }

        $suffix = (string) spl_object_id($this);

        $this->stateContextKey = self::STATE_CONTEXT_KEY_PREFIX . $suffix;
        $this->readOnlyContextKey = self::READ_ONLY_CONTEXT_KEY_PREFIX . $suffix;

        CoroutineContext::forget($this->stateContextKey);
        CoroutineContext::forget($this->readOnlyContextKey);

        $this->setId($id);
    }

    /**
     * Get or create the current coroutine's session state for writing.
     */
    private function state(): SessionState
    {
        return CoroutineContext::get($this->stateContextKey)
            ?? CoroutineContext::set($this->stateContextKey, new SessionState);
    }

    /**
     * Start the session, reading the data from a handler.
     */
    public function start(): bool
    {
        // Read-only applies to the request that marks it, so a later request handled in the
        // same coroutine starts with a writable session.
        CoroutineContext::forget($this->readOnlyContextKey);

        $this->loadSession();

        if (! $this->has('_token')) {
            $this->regenerateToken();
        }

        return $this->state()->started = true;
    }

    /**
     * Get the session attributes.
     *
     * @return array<array-key, mixed>
     */
    protected function getAttributes(): array
    {
        return CoroutineContext::get($this->stateContextKey)->attributes ?? [];
    }

    /**
     * Set the session attributes.
     *
     * @param array<array-key, mixed> $attributes
     */
    protected function setAttributes(array $attributes): void
    {
        $this->state()->attributes = $attributes;
    }

    /**
     * Replace the session attributes.
     *
     * @param array<array-key, mixed> $attributes
     */
    protected function replaceAttributes(array $attributes): void
    {
        $state = $this->state();
        $state->attributes = $state->attributes === [] ? $attributes : array_replace($state->attributes, $attributes);
    }

    /**
     * Load the session data from the handler.
     */
    protected function loadSession(): void
    {
        // Marshal the decoded payload before merging: marshalling the merged result
        // would iterate an already-live ViewErrorBag and replace it with an empty one.
        $this->replaceAttributes($this->marshalErrorBagIn($this->readFromHandler()));
    }

    /**
     * Read the session data from the handler.
     *
     * @return array<array-key, mixed>
     */
    protected function readFromHandler(): array
    {
        if ($data = $this->handler->read($this->getId())) {
            if ($this->serialization === 'json') {
                $data = json_decode(
                    $this->prepareForUnserialize($data),
                    true,
                    Json::MAXIMUM_NESTING_DEPTH + 1
                );
            } else {
                $data = @unserialize($this->prepareForUnserialize($data));
            }

            if ($data !== false && is_array($data)) {
                return $data;
            }
        }

        return [];
    }

    /**
     * Prepare the raw string data from the session for unserialization.
     */
    protected function prepareForUnserialize(string $data): string
    {
        return $data;
    }

    /**
     * Marshal the ViewErrorBag in the given session attributes.
     *
     * @param array<array-key, mixed> $attributes
     * @return array<array-key, mixed>
     */
    protected function marshalErrorBagIn(array $attributes): array
    {
        if ($this->serialization !== 'json' || ! array_key_exists('errors', $attributes)) {
            return $attributes;
        }

        $errorBag = new ViewErrorBag;

        foreach ($attributes['errors'] as $key => $value) {
            $messageBag = new MessageBag($value['messages']);

            $errorBag->put($key, $messageBag->setFormat($value['format']));
        }

        $attributes['errors'] = $errorBag;

        return $attributes;
    }

    /**
     * Save the session data to storage.
     */
    public function save(): void
    {
        if ($this->isReadOnly()) {
            return;
        }

        // Publish the aged attributes only after the handler commits, so a failed
        // write leaves the live flash data and error bag intact for the retry.
        $attributes = $this->ageFlashDataIn($this->getAttributes());
        $attributesForStorage = $this->prepareErrorBagForSerialization($attributes);

        $serialized = $this->serialization === 'json'
            ? json_encode($attributesForStorage, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)
            : serialize($attributesForStorage);

        $written = $this->handler->write(
            $this->getId(),
            $this->prepareForStorage($serialized)
        );

        if ($written === false) {
            throw new RuntimeException('Unable to write the session data.');
        }

        $this->setAttributes($attributes);
        $this->state()->started = false;
    }

    /**
     * Prepare the ViewErrorBag in the given session attributes for JSON serialization.
     *
     * @param array<array-key, mixed> $attributes
     * @return array<array-key, mixed>
     */
    protected function prepareErrorBagForSerialization(array $attributes): array
    {
        if ($this->serialization !== 'json' || ! array_key_exists('errors', $attributes)) {
            return $attributes;
        }

        $errors = [];

        foreach ($attributes['errors']->getBags() as $key => $value) {
            $errors[$key] = [
                'format' => $value->getFormat(),
                'messages' => $value->getMessages(),
            ];
        }

        $attributes['errors'] = $errors;

        return $attributes;
    }

    /**
     * Prepare the serialized session data for storage.
     */
    protected function prepareForStorage(string $data): string
    {
        return $data;
    }

    /**
     * Age the flash data for the session.
     */
    public function ageFlashData(): void
    {
        $this->setAttributes($this->ageFlashDataIn($this->getAttributes()));
    }

    /**
     * Age the flash data in the given session attributes.
     *
     * @param array<array-key, mixed> $attributes
     * @return array<array-key, mixed>
     */
    protected function ageFlashDataIn(array $attributes): array
    {
        // Avoid copying the session when both lists are empty. Arr::get gives literal dotted keys precedence.
        if (is_array($attributes['_flash'] ?? null)
            && ($attributes['_flash']['old'] ?? null) === []
            && ($attributes['_flash']['new'] ?? null) === []
            && ! array_key_exists('_flash.old', $attributes)
            && ! array_key_exists('_flash.new', $attributes)) {
            return $attributes;
        }

        Arr::forget($attributes, Arr::get($attributes, '_flash.old', []));
        $new = Arr::get($attributes, '_flash.new', []);

        if (is_array($attributes['_flash'] ?? [])) {
            $attributes['_flash']['old'] = $new;
            $attributes['_flash']['new'] = [];
        } else {
            Arr::set($attributes, '_flash.old', $new);
            Arr::set($attributes, '_flash.new', []);
        }

        return $attributes;
    }

    /**
     * Get all of the session data.
     */
    public function all(): array
    {
        return $this->getAttributes();
    }

    /**
     * Get a subset of the session data.
     */
    public function only(array $keys): array
    {
        return Arr::only($this->getAttributes(), array_map(enum_value(...), $keys));
    }

    /**
     * Get all the session data except for a specified array of items.
     */
    public function except(array $keys): array
    {
        return Arr::except($this->getAttributes(), array_map(enum_value(...), $keys));
    }

    /**
     * Check if a key exists.
     */
    public function exists(array|UnitEnum|string $key): bool
    {
        $placeholder = new stdClass;

        if (! is_array($key) && func_num_args() === 1) {
            return $this->get($key, $placeholder) !== $placeholder;
        }

        foreach (is_array($key) ? $key : func_get_args() as $name) {
            if ($this->get($name, $placeholder) === $placeholder) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if the given key is missing from the session data.
     */
    public function missing(array|UnitEnum|string $key): bool
    {
        return ! $this->exists($key);
    }

    /**
     * Determine if a key is present and not null.
     */
    public function has(array|UnitEnum|string $key): bool
    {
        if (! is_array($key) && func_num_args() === 1) {
            return $this->get($key) !== null;
        }

        foreach (is_array($key) ? $key : func_get_args() as $name) {
            if ($this->get($name) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine if any of the given keys are present and not null.
     */
    public function hasAny(array|UnitEnum|string $key): bool
    {
        if (! is_array($key) && func_num_args() === 1) {
            return $this->get($key) !== null;
        }

        foreach (is_array($key) ? $key : func_get_args() as $name) {
            if ($this->get($name) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get an item from the session.
     */
    public function get(UnitEnum|string $key, mixed $default = null): mixed
    {
        $attributes = $this->getAttributes();

        if (! is_string($key)) {
            $key = enum_value($key);
        }

        if (array_key_exists($key, $attributes)) {
            return $attributes[$key];
        }

        return is_string($key) && str_contains($key, '.')
            ? Arr::get($attributes, $key, $default)
            : value($default);
    }

    /**
     * Get the value of a given key and then forget it.
     */
    public function pull(UnitEnum|string $key, mixed $default = null): mixed
    {
        return $this->pullAttribute($key, $default);
    }

    /**
     * Read an attribute and remove it from the current session data.
     */
    private function pullAttribute(UnitEnum|string $key, mixed $default = null): mixed
    {
        if (! is_string($key)) {
            $key = enum_value($key);
        }

        if (static::class === self::class || static::class === EncryptedStore::class) {
            $state = CoroutineContext::get($this->stateContextKey);

            if ($state !== null && array_key_exists($key, $state->attributes)) {
                $result = $state->attributes[$key];
                unset($state->attributes[$key]);

                return $result;
            }

            if (! $default instanceof Closure && (! is_string($key) || ! str_contains($key, '.'))) {
                return $default;
            }

            $result = Arr::get($state->attributes ?? [], $key, $default);
        } else {
            $result = Arr::get($this->getAttributes(), $key, $default);
        }

        // The default callback may have changed other session attributes.
        $this->forgetAttributes($key);

        return $result;
    }

    /**
     * Determine if the session contains old input.
     */
    public function hasOldInput(UnitEnum|string|null $key = null): bool
    {
        $old = $this->getOldInput($key);

        return is_null($key) ? count($old) > 0 : ! is_null($old);
    }

    /**
     * Get the requested item from the flashed input array.
     */
    public function getOldInput(UnitEnum|string|null $key = null, mixed $default = null): mixed
    {
        return Arr::get($this->get('_old_input', []), enum_value($key), $default);
    }

    /**
     * Replace the given session attributes entirely.
     */
    public function replace(array $attributes): void
    {
        $this->put($attributes);
    }

    /**
     * Put a key / value pair or array of key / value pairs in the session.
     */
    public function put(array|UnitEnum|string $key, mixed $value = null): void
    {
        // Updating the live array avoids copying the whole session on each write. Custom stores still need their attribute hooks.
        if (static::class === self::class || static::class === EncryptedStore::class) {
            $this->putAttributes($this->state()->attributes, $key, $value);

            return;
        }

        $attributes = $this->getAttributes();
        $this->putAttributes($attributes, $key, $value);
        $this->setAttributes($attributes);
    }

    /**
     * Apply one or more updates to the session attributes.
     *
     * @param array<array-key, mixed> $attributes
     * @param array<array-key, mixed>|string|UnitEnum $key
     */
    private function putAttributes(array &$attributes, array|UnitEnum|string $key, mixed $value): void
    {
        if (is_array($key)) {
            foreach ($key as $arrayKey => $arrayValue) {
                Arr::set($attributes, $arrayKey, $arrayValue);
            }

            return;
        }

        if (! is_string($key)) {
            $key = enum_value($key);
        }

        if (is_string($key) && str_contains($key, '.')) {
            Arr::set($attributes, $key, $value);
        } else {
            $attributes[$key] = $value;
        }
    }

    /**
     * Get an item from the session, or store the default value.
     */
    public function remember(UnitEnum|string $key, Closure $callback): mixed
    {
        if (! is_null($value = $this->get($key))) {
            return $value;
        }

        return tap($callback(), function ($value) use ($key) {
            $this->put($key, $value);
        });
    }

    /**
     * Push a value onto a session array.
     */
    public function push(UnitEnum|string $key, mixed $value): void
    {
        $array = $this->get($key, []);

        $array[] = $value;

        $this->put($key, $array);
    }

    /**
     * Increment the value of an item in the session.
     */
    public function increment(UnitEnum|string $key, int $amount = 1): int|float
    {
        $this->put($key, $value = $this->get($key, 0) + $amount);

        return $value;
    }

    /**
     * Decrement the value of an item in the session.
     */
    public function decrement(UnitEnum|string $key, int $amount = 1): int|float
    {
        return $this->increment($key, $amount * -1);
    }

    /**
     * Flash a key / value pair to the session.
     */
    public function flash(UnitEnum|string $key, mixed $value = true): void
    {
        $this->put($key, $value);

        $key = enum_value($key);

        $this->push('_flash.new', $key);

        $this->removeFromOldFlashData([$key]);
    }

    /**
     * Flash a key / value pair to the session for immediate use.
     */
    public function now(UnitEnum|string $key, mixed $value): void
    {
        $this->put($key, $value);

        $key = enum_value($key);

        $this->push('_flash.old', $key);
    }

    /**
     * Reflash all of the session flash data.
     */
    public function reflash(): void
    {
        $this->mergeNewFlashes($this->get('_flash.old', []));

        $this->put('_flash.old', []);
    }

    /**
     * Reflash a subset of the current flash data.
     */
    public function keep(array|UnitEnum|string|null $keys = null): void
    {
        $keys = array_map(enum_value(...), is_array($keys) ? $keys : func_get_args());

        $this->mergeNewFlashes($keys);

        $this->removeFromOldFlashData($keys);
    }

    /**
     * Merge new flash keys into the new flash array.
     *
     * @param array<int, int|string> $keys
     */
    protected function mergeNewFlashes(array $keys): void
    {
        $values = array_unique(array_merge($this->get('_flash.new', []), $keys));

        $this->put('_flash.new', $values);
    }

    /**
     * Remove the given keys from the old flash data.
     *
     * @param array<int, int|string> $keys
     */
    protected function removeFromOldFlashData(array $keys): void
    {
        $this->put('_flash.old', array_diff($this->get('_flash.old', []), $keys));
    }

    /**
     * Flash an input array to the session.
     */
    public function flashInput(array $value): void
    {
        $this->flash('_old_input', $this->filterInput($value, $this->excludedInput['names'], $this->excludedInput['paths']));
    }

    /**
     * @param array<array-key, mixed> $input
     * @param array<array-key, true> $names
     * @param array<array-key, array<array-key, mixed>|true> $paths
     * @return array<array-key, mixed>
     */
    private function filterInput(array $input, array $names, array $paths): array
    {
        $filtered = [];
        foreach ($input as $key => $value) {
            $path = $paths[$key] ?? null;
            if (isset($names[$key]) || $path === true || $value instanceof UploadedFile) {
                continue;
            }

            $filtered[$key] = is_array($value) ? $this->filterInput($value, $names, $path ?? []) : $value;
        }

        return $filtered;
    }

    /**
     * Get the session cache instance.
     */
    public function cache(): CacheRepository
    {
        return Cache::store('session');
    }

    /**
     * Remove an item from the session, returning its value.
     */
    public function remove(UnitEnum|string $key): mixed
    {
        return $this->pullAttribute($key);
    }

    /**
     * Remove one or many items from the session.
     */
    public function forget(array|UnitEnum|string $keys): void
    {
        $this->forgetAttributes(is_array($keys) ? array_map(enum_value(...), $keys) : enum_value($keys));
    }

    /**
     * Remove normalized keys from the live session attributes.
     *
     * @param array<array-key, int|string>|int|string $keys
     */
    private function forgetAttributes(array|string|int $keys): void
    {
        if (static::class === self::class || static::class === EncryptedStore::class) {
            $state = CoroutineContext::get($this->stateContextKey);

            if ($state !== null) {
                Arr::forget($state->attributes, $keys);
            }

            return;
        }

        $attributes = $this->getAttributes();
        Arr::forget($attributes, $keys);
        $this->setAttributes($attributes);
    }

    /**
     * Remove all of the items from the session.
     */
    public function flush(): void
    {
        $this->setAttributes([]);
    }

    /**
     * Flush the session data and regenerate the ID.
     */
    public function invalidate(): bool
    {
        $this->flush();

        $migrated = $this->migrate(true);

        if ($migrated) {
            // The selected guard may still cache the invalidated user. Keep the
            // empty replacement unowned until a later login rotates it again.
            UserSessionIdentity::suppress($this->getId());
        }

        return $migrated;
    }

    /**
     * Generate a new session identifier.
     */
    public function regenerate(bool $destroy = false): bool
    {
        return tap($this->migrate($destroy), function () {
            $this->regenerateToken();
        });
    }

    /**
     * Generate a new session ID for the session.
     */
    public function migrate(bool $destroy = false): bool
    {
        if ($destroy && ! $this->isReadOnly()) {
            $this->handler->destroy($this->getId());
        }

        $this->setExists(false);

        $this->setId($this->generateSessionId());

        return true;
    }

    /**
     * Determine if the session has been started.
     */
    public function isStarted(): bool
    {
        return CoroutineContext::get($this->stateContextKey)->started ?? false;
    }

    /**
     * Mark the session as read-only for the current request.
     *
     * A read-only session is not saved, and regenerating its ID does not destroy the stored
     * session, so the request cannot overwrite session data saved by concurrent requests.
     * Changes made during the request remain available until it ends.
     */
    public function markAsReadOnly(): void
    {
        CoroutineContext::set($this->readOnlyContextKey, true);
    }

    /**
     * Determine if the session is read-only for the current request.
     */
    public function isReadOnly(): bool
    {
        return CoroutineContext::get($this->readOnlyContextKey, false);
    }

    /**
     * Get the name of the session.
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Set the name of the session.
     *
     * Mutates the shared session store name; per-request use races across
     * coroutines and changes the cookie name for concurrent requests.
     */
    #[BootOnly(whenShared: true)]
    public function setName(string $name): void
    {
        $this->name = $name;
    }

    /**
     * Get the current session ID.
     */
    public function id(): string
    {
        return $this->getId();
    }

    /**
     * Get the current session ID.
     */
    public function getId(): string
    {
        $id = CoroutineContext::get($this->stateContextKey)->id ?? null;

        if ($id === null) {
            $id = $this->generateSessionId();
            $this->state()->id = $id;
        }

        return $id;
    }

    /**
     * Read the session ID and started flag without generating an ID.
     *
     * @internal
     * @return array{0: null|string, 1: bool}
     */
    public function getIdAndStartedState(): array
    {
        $state = CoroutineContext::get($this->stateContextKey);

        return $state === null ? [null, false] : [$state->id, $state->started];
    }

    /**
     * Set the session ID.
     */
    public function setId(?string $id): void
    {
        $this->state()->id = $this->isValidId($id) ? $id : $this->generateSessionId();
    }

    /**
     * Determine if this is a valid session ID.
     */
    public function isValidId(?string $id): bool
    {
        return SessionId::isValid($id);
    }

    /**
     * Get a new, random session ID.
     */
    protected function generateSessionId(): string
    {
        return SessionId::generate();
    }

    /**
     * Set the existence of the session on the handler if applicable.
     */
    public function setExists(bool $value): void
    {
        if ($this->handler instanceof ExistenceAwareInterface) {
            $this->handler->setExists($value);
        }
    }

    /**
     * Get the CSRF token value.
     */
    public function token(): ?string
    {
        return $this->get('_token');
    }

    /**
     * Regenerate the CSRF token value.
     */
    public function regenerateToken(): void
    {
        $this->put('_token', Str::random(self::CSRF_TOKEN_LENGTH));
    }

    /**
     * Determine if the previous URI is available.
     */
    public function hasPreviousUri(): bool
    {
        return ! is_null($this->previousUrl());
    }

    /**
     * Get the previous URL from the session as a URI instance.
     *
     * @throws RuntimeException
     */
    public function previousUri(): Uri
    {
        if ($previousUrl = $this->previousUrl()) {
            return Uri::of($previousUrl);
        }

        throw new RuntimeException('Unable to generate URI instance for previous URL. No previous URL detected.');
    }

    /**
     * Get the previous URL from the session.
     */
    public function previousUrl(): ?string
    {
        return $this->get('_previous.url');
    }

    /**
     * Store the previous URL as a full URL or a path relative to the application root.
     */
    public function setPreviousUrl(string $url): void
    {
        $this->put('_previous.url', $url);
    }

    /**
     * Get the previous route name from the session.
     */
    public function previousRoute(): ?string
    {
        return $this->get('_previous.route');
    }

    /**
     * Set the "previous" route name in the session.
     */
    public function setPreviousRoute(?string $route): void
    {
        $this->put('_previous.route', $route);
    }

    /**
     * Specify that the user has confirmed their password.
     *
     * The confirmation is scoped to the given guard, or to the current
     * default guard when none is given.
     */
    public function passwordConfirmed(?string $guard = null): void
    {
        $container = Container::getInstance();
        $guard ??= $container->make(AuthFactory::class)->getDefaultDriver();

        $confirmedAt = Date::now()->unix();
        $this->put(PasswordConfirmation::sessionKey($guard), $confirmedAt);

        if ($container->bound('events')) {
            /** @var Dispatcher $events */
            $events = $container->make('events');

            if ($events->hasListeners(PasswordConfirmed::class)) {
                $events->dispatch(new PasswordConfirmed($guard, $confirmedAt));
            }
        }
    }

    /**
     * Get the underlying session handler implementation.
     */
    public function getHandler(): SessionHandlerInterface
    {
        return $this->handler;
    }

    /**
     * Set the underlying session handler implementation.
     *
     * Replaces the handler on the shared session store; per-request use races
     * across coroutines and can route session reads or writes through the wrong
     * handler.
     */
    #[BootOnly(whenShared: true)]
    public function setHandler(SessionHandlerInterface $handler): SessionHandlerInterface
    {
        return $this->handler = $handler;
    }

    /**
     * Determine if the session handler needs a request.
     */
    public function handlerNeedsRequest(): bool
    {
        return $this->handler instanceof CookieSessionHandler;
    }

    /**
     * Set the request on the handler instance.
     */
    public function setRequestOnHandler(Request $request): void
    {
        if ($this->handler instanceof CookieSessionHandler) {
            $this->handler->setRequest($request);
        }
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::flushMacros();
    }
}
