<?php

declare(strict_types=1);

namespace Hypervel\Telescope;

use Closure;
use Exception;
use Hypervel\Container\Container;
use Hypervel\Context\CoroutineContext;
use Hypervel\Contracts\Debug\ExceptionHandler;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Coroutine\Coroutine;
use Hypervel\Http\Request;
use Hypervel\Log\Events\MessageLogged;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\Facades\Auth;
use Hypervel\Support\HtmlString;
use Hypervel\Support\Js;
use Hypervel\Support\Str;
use Hypervel\Telescope\Contracts\EntriesRepository;
use Hypervel\Telescope\Contracts\TerminableRepository;
use Hypervel\Telescope\Jobs\ProcessPendingUpdates;
use RuntimeException;
use Throwable;

use function array_all;
use function array_merge;
use function array_unique;
use function array_values;
use function call_user_func;
use function in_array;

class Telescope
{
    use AuthorizesRequests;
    use ExtractsMailableTags;
    use ListensForStorageOpportunities;
    use RegistersWatchers;

    protected const array DEFAULT_HIDDEN_REQUEST_HEADERS = [
        'authorization',
        'php-auth-pw',
        'api-key',
        'x-api-key',
        'x-goog-api-key',
        'xi-api-key',
        'x-algolia-api-key',
        'x-typesense-api-key',
        'x-amz-security-token',
        'x-amz-sso_bearer_token',
    ];

    protected const array DEFAULT_HIDDEN_REQUEST_PARAMETERS = [
        'password',
        'password_confirmation',
        'client_secret',
        'refresh_token',
        'clientSecret',
        'refreshToken',
        'WebIdentityToken',
        'access_token',
        'signature',
        'X-Amz-Signature',
        'X-Amz-Security-Token',
    ];

    protected const array DEFAULT_HIDDEN_RESPONSE_PARAMETERS = [
        'access_token',
        'refresh_token',
        'id_token',
        'accessToken',
        'refreshToken',
        'SecretAccessKey',
        'Token',
        'roleCredentials.secretAccessKey',
        'roleCredentials.sessionToken',
    ];

    public const string PURGED_VALUE = 'Purged By Telescope';

    public const string REDACTED_VALUE = '********';

    public const string SHOULD_RECORD_CONTEXT_KEY = '__telescope.should_record';

    public const string BATCH_ID_CONTEXT_KEY = '__telescope.batch_id';

    protected const string CSP_NONCE_CONTEXT_KEY = '__telescope.csp_nonce';

    /**
     * The callbacks that filter the entries that should be recorded.
     *
     * @var list<Closure>
     */
    public static array $filterUsing = [];

    /**
     * The callbacks that filter the batches that should be recorded.
     *
     * @var list<Closure>
     */
    public static array $filterBatchUsing = [];

    /**
     * The callback executed after queuing a new entry.
     */
    public static ?Closure $afterRecordingHook = null;

    /**
     * The callbacks executed after storing the entries.
     *
     * @var Closure[]
     */
    public static array $afterStoringHooks = [];

    /**
     * The callbacks that add tags to the record.
     *
     * @var list<Closure(IncomingEntry): iterable<string>>
     */
    public static array $tagUsing = [];

    /**
     * The list of hidden request headers.
     *
     * @var list<string>
     */
    public static array $hiddenRequestHeaders = self::DEFAULT_HIDDEN_REQUEST_HEADERS;

    /**
     * The list of hidden request parameters.
     *
     * @var list<string>
     */
    public static array $hiddenRequestParameters = self::DEFAULT_HIDDEN_REQUEST_PARAMETERS;

    /**
     * The list of hidden response parameters.
     *
     * @var list<string>
     */
    public static array $hiddenResponseParameters = self::DEFAULT_HIDDEN_RESPONSE_PARAMETERS;

    /**
     * Indicates if Telescope should ignore events fired by Hypervel.
     */
    public static bool $ignoreFrameworkEvents = true;

    /**
     * Indicates if Telescope should use the dark theme.
     */
    public static bool $useDarkTheme = false;

    /**
     * Indicates if Telescope has started.
     */
    public static bool $started = false;

    /**
     * The URIs that should be ignored.
     *
     * @var array<int, string>
     */
    protected static array $ignoredUris = [];

    protected static ?EntriesRepository $store = null;

    /**
     * Register the Telescope watchers and start recording if necessary.
     *
     * Registers worker-lifetime watchers, listeners and the mailable tag
     * extractor; runtime use registers them again for later requests.
     */
    #[BootOnly]
    public static function start(Application $app): void
    {
        if (! config()->boolean('telescope.enabled')) {
            return;
        }

        static::registerWatchers($app);

        static::registerMailableTagExtractor();

        static::$started = true;
        static::$store = $app->make(EntriesRepository::class);
    }

    /**
     * Determine if the given command is approved for recording.
     */
    protected static function commandIsApproved(?string $command): bool
    {
        return ! in_array(
            $command,
            array_merge([
                // 'migrate',
                'migrate:rollback',
                'migrate:fresh',
                // 'migrate:refresh',
                'migrate:reset',
                'migrate:install',
                'package:discover',
                'queue:listen',
                'queue:work',
                'horizon',
                'horizon:work',
                'horizon:supervisor',
                'watch',
                'telescope:clear',
                'telescope:list',
                'telescope:show',
            ], config()->array('telescope.ignore_commands', [])),
            true
        );
    }

    /**
     * Determine if the request is to an approved URI.
     */
    protected static function requestIsToApprovedUri(Request $request): bool
    {
        if (! empty($only = config()->array('telescope.only_paths', []))) {
            return $request->is($only);
        }

        return ! $request->is(static::getIgnoredUris());
    }

    /**
     * Get the URIs that should be ignored.
     *
     * @return array<int, string>
     */
    protected static function getIgnoredUris(): array
    {
        if (static::$ignoredUris) {
            return static::$ignoredUris;
        }

        return static::$ignoredUris = Collection::make([
            'telescope-api*',
            'vendor/telescope*',
            (config()->nullableString('horizon.path', null) ?? 'horizon') . '*',
            'vendor/horizon*',
        ])->merge(config()->array('telescope.ignore_paths', []))
            ->prepend(config()->string('telescope.path') . '*')
            ->all();
    }

    /**
     * Start recording entries.
     */
    public static function startRecording(): void
    {
        if (CoroutineContext::get(static::SHOULD_RECORD_CONTEXT_KEY, null)) {
            return;
        }

        $recordingPaused = false;

        try {
            $recordingPaused = static::withoutRecording(
                fn () => cache('telescope:pause-recording', false)
            );
        } catch (Exception $exception) {
            if (Coroutine::causedByCancellation($exception)) {
                throw $exception;
            }
        }

        CoroutineContext::set(static::SHOULD_RECORD_CONTEXT_KEY, ! $recordingPaused);
        // Ensure batch ID is set when starting recording
        static::getBatchId();
    }

    /**
     * Stop recording entries.
     */
    public static function stopRecording(): void
    {
        CoroutineContext::set(static::SHOULD_RECORD_CONTEXT_KEY, false);
    }

    /**
     * Execute the given callback without recording Telescope entries.
     */
    public static function withoutRecording(callable $callback): mixed
    {
        $shouldRecord = static::isRecording();

        static::stopRecording();

        try {
            return call_user_func($callback);
        } finally {
            CoroutineContext::set(static::SHOULD_RECORD_CONTEXT_KEY, $shouldRecord);
        }
    }

    /**
     * Determine if Telescope is recording.
     */
    public static function isRecording(): bool
    {
        if (! static::$started) {
            return false;
        }

        return CoroutineContext::get(static::SHOULD_RECORD_CONTEXT_KEY, false);
    }

    /**
     * Record the given entry.
     */
    protected static function record(string $type, IncomingEntry $entry): void
    {
        if (! static::isRecording()) {
            return;
        }

        $state = static::getOrCreateRecordingState();

        if ($state->processingEntry) {
            return;
        }

        $state->processingEntry = true;

        try {
            try {
                if (Auth::hasUser()) {
                    // @phpstan-ignore argument.type (`hasUser()` checked that the guard has a user)
                    $entry->user(Auth::user());
                }
            } catch (Throwable $e) {
                if (Coroutine::causedByCancellation($e)) {
                    throw $e;
                }

                // Do nothing.
            }

            $entry->type($type);
            if (static::$tagUsing !== []) {
                $tags = [];
                foreach (static::$tagUsing as $tagCallback) {
                    foreach ($tagCallback($entry) as $tag) {
                        $tags[] = $tag;
                    }
                }

                $entry->tags($tags);
            }

            if (static::$filterUsing === [] && static::$afterRecordingHook === null) {
                $state->entries[] = $entry;

                return;
            }

            static::withoutRecording(function () use ($entry, $state) {
                if (array_all(static::$filterUsing, static fn ($filter) => $filter($entry))) {
                    $state->entries[] = $entry;
                }

                if (static::$afterRecordingHook) {
                    call_user_func(static::$afterRecordingHook, new static, $entry);
                }
            });
        } finally {
            $state->processingEntry = false;
        }
    }

    /**
     * Get the entries queue.
     *
     * @return list<IncomingEntry>
     */
    public static function getEntriesQueue(): array
    {
        $state = static::getRecordingState();

        return $state ? $state->entries : [];
    }

    /**
     * Get the updates queue.
     *
     * @return list<EntryUpdate>
     */
    public static function getUpdatesQueue(): array
    {
        $state = static::getRecordingState();

        return $state ? $state->updates : [];
    }

    /**
     * Get the current recording state.
     */
    protected static function getRecordingState(): ?RecordingState
    {
        return RecordingState::existing();
    }

    /**
     * Get or create the current recording state.
     */
    protected static function getOrCreateRecordingState(): RecordingState
    {
        $state = static::getRecordingState() ?? RecordingState::current();

        if (! $state->storeScheduled && Coroutine::inCoroutine()) {
            Coroutine::defer(static function (): void {
                // @phpstan-ignore argument.type (entries are recorded only after `start()` set the store)
                static::store(static::$store);
            });
            $state->storeScheduled = true;
        }

        return $state;
    }

    /**
     * Record the given entry update.
     */
    public static function recordUpdate(EntryUpdate $update): void
    {
        if (! static::isRecording()) {
            return;
        }

        $state = static::getOrCreateRecordingState();

        if (! $state->processingEntry) {
            $state->updates[] = $update;
        }
    }

    /**
     * Record the given entry.
     */
    public static function recordBatch(IncomingEntry $entry): void
    {
        static::record(EntryType::BATCH, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordCache(IncomingEntry $entry): void
    {
        static::record(EntryType::CACHE, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordCommand(IncomingEntry $entry): void
    {
        static::record(EntryType::COMMAND, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordDump(IncomingEntry $entry): void
    {
        static::record(EntryType::DUMP, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordEvent(IncomingEntry $entry): void
    {
        static::record(EntryType::EVENT, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordException(IncomingEntry $entry): void
    {
        static::record(EntryType::EXCEPTION, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordGate(IncomingEntry $entry): void
    {
        static::record(EntryType::GATE, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordJob(IncomingEntry $entry): void
    {
        static::record(EntryType::JOB, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordLog(IncomingEntry $entry): void
    {
        static::record(EntryType::LOG, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordMail(IncomingEntry $entry): void
    {
        static::record(EntryType::MAIL, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordNotification(IncomingEntry $entry): void
    {
        static::record(EntryType::NOTIFICATION, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordQuery(IncomingEntry $entry): void
    {
        static::record(EntryType::QUERY, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordModelEvent(IncomingEntry $entry): void
    {
        static::record(EntryType::MODEL, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordRedis(IncomingEntry $entry): void
    {
        static::record(EntryType::REDIS, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordRequest(IncomingEntry $entry): void
    {
        static::record(EntryType::REQUEST, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordScheduledCommand(IncomingEntry $entry): void
    {
        static::record(EntryType::SCHEDULED_TASK, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordView(IncomingEntry $entry): void
    {
        static::record(EntryType::VIEW, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordClientRequest(IncomingEntry $entry): void
    {
        static::record(EntryType::CLIENT_REQUEST, $entry);
    }

    /**
     * Record the given entry.
     */
    public static function recordReverb(IncomingEntry $entry): void
    {
        static::record(EntryType::REVERB, $entry);
    }

    /**
     * Flush all entries in the queue.
     */
    public static function flushEntries(): static
    {
        if (($state = static::getRecordingState()) !== null) {
            $state->entries = [];
            $state->hydrations = [];
        }

        return new static;
    }

    /**
     * Flush all updates in the queue.
     */
    public static function flushUpdates(): static
    {
        if (($state = static::getRecordingState()) !== null) {
            $state->updates = [];
        }

        return new static;
    }

    /**
     * Record the given exception.
     *
     * @param array<array-key, string> $tags
     */
    public static function catch(Throwable $e, array $tags = []): void
    {
        /** @var Dispatcher $events */
        $events = Container::getInstance()->make('events');

        if ($events->hasListeners(MessageLogged::class)) {
            $events->dispatch(new MessageLogged('error', $e->getMessage(), [
                'exception' => $e,
                'telescope' => $tags,
            ]));
        }
    }

    /**
     * Set the callback that filters the entries that should be recorded.
     *
     * The callback persists in a static property for the worker lifetime
     * and runs on every Telescope entry across all coroutines.
     */
    #[BootOnly]
    public static function filter(Closure $callback): static
    {
        static::$filterUsing[] = $callback;

        return new static;
    }

    /**
     * Set the callback that filters the batches that should be recorded.
     *
     * The callback persists in a static property for the worker lifetime
     * and runs on every Telescope batch across all coroutines.
     */
    #[BootOnly]
    public static function filterBatch(Closure $callback): static
    {
        static::$filterBatchUsing[] = $callback;

        return new static;
    }

    /**
     * Set the callback that will be executed after an entry is recorded in the queue.
     *
     * The callback persists in a static property for the worker lifetime
     * and runs on every entry recording across all coroutines.
     */
    #[BootOnly]
    public static function afterRecording(Closure $callback): static
    {
        static::$afterRecordingHook = $callback;

        return new static;
    }

    /**
     * Add a callback that will be executed after an entry is stored.
     *
     * The callback persists in a static property for the worker lifetime
     * and runs after every batch store across all coroutines.
     */
    #[BootOnly]
    public static function afterStoring(Closure $callback): static
    {
        static::$afterStoringHooks[] = $callback;

        return new static;
    }

    /**
     * Add a callback that adds tags to the record.
     *
     * The callback persists in a static property for the worker lifetime
     * and runs on every tag computation across all coroutines.
     *
     * @param Closure(IncomingEntry): iterable<string> $callback
     */
    #[BootOnly]
    public static function tag(Closure $callback): static
    {
        static::$tagUsing[] = $callback;

        return new static;
    }

    /**
     * Store the queued entries and flush the queue.
     */
    public static function store(EntriesRepository $storage): void
    {
        if (empty(static::getEntriesQueue()) && empty(static::getUpdatesQueue())) {
            return;
        }

        if (config()->boolean('telescope.defer') && Coroutine::inCoroutine()) {
            Coroutine::defer(fn () => static::executeStore($storage));
            return;
        }

        static::executeStore($storage);
    }

    /**
     * Store the queued entries and flush the queue.
     */
    protected static function executeStore(EntriesRepository $storage): void
    {
        try {
            static::withoutRecording(function () use ($storage) {
                foreach (static::$filterBatchUsing as $filter) {
                    if (! $filter($entries ??= Collection::make(static::getEntriesQueue()))) {
                        static::flushEntries();

                        break;
                    }
                }

                try {
                    $batchId = static::getBatchId();
                    $storage->store(static::collectEntries($batchId));

                    $pendingUpdates = $storage->update(static::collectUpdates($batchId));

                    if ($pendingUpdates?->isNotEmpty()) {
                        self::dispatchPendingUpdates($pendingUpdates);
                    }

                    if ($storage instanceof TerminableRepository) {
                        $storage->terminate();
                    }

                    foreach (static::$afterStoringHooks as $afterStoringHook) {
                        $afterStoringHook(static::getEntriesQueue(), $batchId);
                    }
                } catch (Throwable $exception) {
                    self::reportStorageFailure($exception);
                }
            });
        } finally {
            static::flushEntries();
            static::flushUpdates();
        }
    }

    /**
     * Queue updates whose entries have not yet been stored.
     *
     * @param Collection<int, EntryUpdate> $pendingUpdates
     */
    private static function dispatchPendingUpdates(Collection $pendingUpdates): void
    {
        try {
            $delay = config()->nullableInteger('telescope.queue.delay', null);

            ProcessPendingUpdates::dispatch($pendingUpdates)
                ->onConnection(config()->nullableString('telescope.queue.connection', null))
                ->onQueue(config()->nullableString('telescope.queue.queue', null))
                ->delay($delay !== null && $delay > 0 ? now()->addSeconds($delay) : null);
        } catch (Throwable $exception) {
            self::reportStorageFailure($exception);
        }
    }

    /**
     * Report a storage failure unless recording was canceled.
     */
    private static function reportStorageFailure(Throwable $exception): void
    {
        if (Coroutine::causedByCancellation($exception)) {
            throw $exception;
        }

        Container::getInstance()->make(ExceptionHandler::class)->report($exception);
    }

    /**
     * Collect the entries for storage.
     *
     * @return Collection<int, IncomingEntry>
     */
    protected static function collectEntries(string $batchId): Collection
    {
        return Collection::make(static::getEntriesQueue())
            ->each(function ($entry) use ($batchId) {
                $entry->batchId($batchId);

                if ($entry->isDump()) {
                    $entry->assignEntryPointFromBatch(static::getEntriesQueue());
                }
            });
    }

    /**
     * Collect the updated entries for storage.
     *
     * @return Collection<int, EntryUpdate>
     */
    protected static function collectUpdates(string $batchId): Collection
    {
        return Collection::make(static::getUpdatesQueue())
            ->each(function ($entry) use ($batchId) {
                $entry->change(['updated_batch_id' => $batchId]);
            });
    }

    protected static function getBatchId(): string
    {
        return CoroutineContext::getOrSet(static::BATCH_ID_CONTEXT_KEY, static fn () => Str::orderedUuid()->toString());
    }

    /**
     * Hide the given request header.
     *
     * The list persists in a static property for the worker lifetime and
     * applies to every recorded request across all coroutines.
     *
     * @param array<int, string> $headers
     */
    #[BootOnly]
    public static function hideRequestHeaders(array $headers): static
    {
        static::$hiddenRequestHeaders = array_values(array_unique(array_merge(
            static::$hiddenRequestHeaders,
            $headers
        )));

        return new static;
    }

    /**
     * Hide the given request parameters.
     *
     * The list persists in a static property for the worker lifetime and
     * applies to every recorded request across all coroutines.
     *
     * @param array<int, string> $attributes
     */
    #[BootOnly]
    public static function hideRequestParameters(array $attributes): static
    {
        static::$hiddenRequestParameters = array_merge(
            static::$hiddenRequestParameters,
            $attributes
        );

        return new static;
    }

    /**
     * Hide the given response parameters.
     *
     * The list persists in a static property for the worker lifetime and
     * applies to every recorded response across all coroutines.
     *
     * @param array<int, string> $attributes
     */
    #[BootOnly]
    public static function hideResponseParameters(array $attributes): static
    {
        static::$hiddenResponseParameters = array_values(array_unique(array_merge(
            static::$hiddenResponseParameters,
            $attributes
        )));

        return new static;
    }

    /**
     * Specifies that Telescope should record events fired by Hypervel.
     *
     * The flag persists in a static property for the worker lifetime and
     * applies to every framework-event filter across all coroutines.
     */
    #[BootOnly]
    public static function recordFrameworkEvents(): static
    {
        static::$ignoreFrameworkEvents = false;

        return new static;
    }

    /**
     * Specifies that Telescope should use the dark theme.
     *
     * The flag persists in a static property for the worker lifetime and
     * applies to every dashboard render.
     */
    #[BootOnly]
    public static function night(): static
    {
        static::$useDarkTheme = true;

        return new static;
    }

    /**
     * Register the Telescope user avatar callback.
     *
     * The callback persists on the Avatar registry for the worker lifetime
     * and runs on every avatar lookup across all coroutines.
     */
    #[BootOnly]
    public static function avatar(Closure $callback): static
    {
        Avatar::register($callback);

        return new static;
    }

    /**
     * Get the CSS for the Telescope dashboard.
     */
    public static function css(): HtmlString
    {
        if (($app = @file_get_contents(__DIR__ . '/../dist/app.css')) === false) {
            throw new RuntimeException('Unable to load the Telescope dashboard app CSS.');
        }

        $styles = match (static::$useDarkTheme) {
            true => @file_get_contents(__DIR__ . '/../dist/styles-dark.css'),
            default => @file_get_contents(__DIR__ . '/../dist/styles.css'),
        };

        if ($styles === false) {
            throw new RuntimeException('Unable to load the ' . (static::$useDarkTheme ? 'dark' : 'light') . ' Telescope dashboard styles.');
        }

        $nonceAttribute = static::cspNonceAttribute();

        return new HtmlString(<<<HTML
            <style{$nonceAttribute}>{$app}</style>
            <style{$nonceAttribute}>{$styles}</style>
        HTML);
    }

    /**
     * Get the JS for the Telescope dashboard.
     */
    public static function js(): HtmlString
    {
        if (($js = @file_get_contents(__DIR__ . '/../dist/app.js')) === false) {
            throw new RuntimeException('Unable to load the Telescope dashboard JavaScript.');
        }

        $telescope = Js::from(static::scriptVariables());
        $nonceAttribute = static::cspNonceAttribute();

        return new HtmlString(<<<HTML
            <script type="module"{$nonceAttribute}>
                window.Telescope = {$telescope};
                {$js}
            </script>
            HTML);
    }

    /**
     * Get the default JavaScript variables for Telescope.
     *
     * @return array{path: string, timezone: string, recording: bool}
     */
    public static function scriptVariables(): array
    {
        return [
            'path' => config()->string('telescope.path'),
            'timezone' => config()->string('app.timezone'),
            'recording' => ! cache('telescope:pause-recording'),
        ];
    }

    /**
     * Set the CSP nonce to use for style and script tags.
     */
    public static function cspNonce(string $nonce): static
    {
        CoroutineContext::set(static::CSP_NONCE_CONTEXT_KEY, $nonce);

        return new static;
    }

    /**
     * Get the current CSP nonce attribute.
     */
    protected static function cspNonceAttribute(): string
    {
        /** @var null|string $nonce */
        $nonce = CoroutineContext::get(static::CSP_NONCE_CONTEXT_KEY);

        return $nonce === null ? '' : ' nonce="' . e($nonce) . '"';
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$filterUsing = [];
        static::$filterBatchUsing = [];
        static::$afterRecordingHook = null;
        static::$afterStoringHooks = [];
        static::$tagUsing = [];
        static::$hiddenRequestHeaders = self::DEFAULT_HIDDEN_REQUEST_HEADERS;
        static::$hiddenRequestParameters = self::DEFAULT_HIDDEN_REQUEST_PARAMETERS;
        static::$hiddenResponseParameters = self::DEFAULT_HIDDEN_RESPONSE_PARAMETERS;
        static::$ignoreFrameworkEvents = true;
        static::$useDarkTheme = false;
        static::$started = false;
        static::$ignoredUris = [];
        static::$store = null;
        static::$authUsing = null;
        static::$shouldListenCallback = null;
        static::flushWatchers();
        Avatar::flushState();
    }
}
