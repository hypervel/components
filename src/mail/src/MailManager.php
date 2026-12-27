<?php

declare(strict_types=1);

namespace Hypervel\Mail;

use Aws\Middleware;
use Aws\SesV2\SesV2Client;
use Closure;
use Hypervel\Contracts\Config\Repository;
use Hypervel\Contracts\Container\Container;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\Contracts\Mail\Factory as FactoryContract;
use Hypervel\Contracts\Mail\Mailer as MailerContract;
use Hypervel\Contracts\ObjectPool\Factory as PoolFactory;
use Hypervel\Contracts\Queue\Factory as QueueFactory;
use Hypervel\Contracts\View\Factory as ViewFactory;
use Hypervel\Database\ConnectionResolver;
use Hypervel\Log\LogManager;
use Hypervel\Mail\Transport\ArrayTransport;
use Hypervel\Mail\Transport\CloudflareTransport;
use Hypervel\Mail\Transport\LogTransport;
use Hypervel\Mail\Transport\ResendTransport;
use Hypervel\Mail\Transport\SesV2Transport;
use Hypervel\ObjectPool\Concerns\HasPoolProxy;
use Hypervel\Support\Arr;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Attributes\BootOrTestsOnly;
use Hypervel\Support\Attributes\TestsOnly;
use Hypervel\Support\Aws\SerializedCredentialProvider;
use Hypervel\Support\ConfigurationUrlParser;
use Hypervel\Support\CoroutineCleanup;
use Hypervel\Support\Str;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Resend;
use SensitiveParameter;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Mailer\Bridge\Mailgun\Transport\MailgunTransportFactory;
use Symfony\Component\Mailer\Bridge\Postmark\Transport\PostmarkApiTransport;
use Symfony\Component\Mailer\Bridge\Postmark\Transport\PostmarkTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\FailoverTransport;
use Symfony\Component\Mailer\Transport\RoundRobinTransport;
use Symfony\Component\Mailer\Transport\SendmailTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransportFactory;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use UnitEnum;

use function array_any;
use function array_key_exists;
use function array_merge;
use function array_search;
use function array_slice;
use function Hypervel\Support\enum_value;
use function implode;
use function in_array;
use function is_array;
use function is_callable;
use function is_null;
use function is_scalar;
use function is_string;
use function trim;

/**
 * @mixin Mailer
 */
class MailManager implements FactoryContract
{
    use HasPoolProxy;

    /**
     * Mailer-level keys that do not affect built-in transport construction.
     */
    protected const array TRANSPORT_PRESENTATION_KEYS = [
        'from', 'reply_to', 'return_path', 'to', 'name', 'pool',
    ];

    /**
     * The config instance.
     */
    protected Repository $config;

    /**
     * The array of resolved mailers.
     *
     * @var array<array-key, Mailer>
     */
    protected array $mailers = [];

    /**
     * The registered custom driver creators.
     *
     * @var array<string, Closure>
     */
    protected array $customCreators = [];

    /**
     * The array of drivers which will be wrapped as pool proxies.
     *
     * @var list<string>
     */
    // These transports retain persistent connections, mutable clients, interactive
    // processes, or composite state that must not be shared by concurrent sends.
    protected array $poolableDrivers = [
        'smtp', 'sendmail', 'mail', 'mailgun', 'ses-v2', 'postmark', 'resend', 'cloudflare', 'failover', 'roundrobin',
    ];

    /**
     * Create a new Mail manager instance.
     */
    public function __construct(
        protected Container $app
    ) {
        $this->config = $app->make('config');
    }

    /**
     * Get a mailer instance by name.
     */
    public function mailer(UnitEnum|string|null $name = null): MailerContract
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultDriver()
            : $name;

        return $this->mailers[$name] = $this->get($name);
    }

    /**
     * Get a mailer driver instance.
     */
    public function driver(UnitEnum|string|null $driver = null): MailerContract
    {
        return $this->mailer($driver);
    }

    /**
     * Attempt to get the mailer from the local cache.
     */
    protected function get(string $name): Mailer
    {
        return $this->mailers[$name] ?? $this->resolve($name);
    }

    /**
     * Resolve the given mailer.
     *
     * @throws InvalidArgumentException
     */
    protected function resolve(string $name): Mailer
    {
        $config = $this->getConfig($name);

        if (is_null($config)) {
            throw new InvalidArgumentException("Mailer [{$name}] is not defined.");
        }

        /** @var ViewFactory $views */
        $views = $this->app->make('view');
        /** @var Dispatcher $events */
        $events = $this->app->make('events');

        $mailer = new Mailer(
            $name,
            $views,
            $this->createMailerTransport($config, $name),
            $events
        );

        if ($this->app->bound('queue')) {
            /** @var QueueFactory $queue */
            $queue = $this->app->make('queue');
            $mailer->setQueue($queue);
        }

        // Next we will set all of the global addresses on this mailer, which allows
        // for easy unification of all "from" addresses as well as easy debugging
        // of sent messages since these will be sent to a single email address.
        foreach (['from', 'reply_to', 'to', 'return_path'] as $type) {
            $this->setGlobalAddress($mailer, $config, $type);
        }

        return $mailer;
    }

    /**
     * Build a new mailer instance.
     *
     * @param array<string, mixed> $config
     */
    public function build(#[SensitiveParameter] array $config): Mailer
    {
        /** @var ViewFactory $views */
        $views = $this->app->make('view');
        /** @var Dispatcher $events */
        $events = $this->app->make('events');

        $mailer = new Mailer(
            $config['name'] ?? 'ondemand',
            $views,
            $this->createMailerTransport($this->resolveTransportUrl($config)),
            $events
        );

        if ($this->app->bound('queue')) {
            /** @var QueueFactory $queue */
            $queue = $this->app->make('queue');
            $mailer->setQueue($queue);
        }

        return $mailer;
    }

    /**
     * Create a new transport instance.
     *
     * @param array<string, mixed> $config
     *
     * @throws InvalidArgumentException
     */
    public function createSymfonyTransport(#[SensitiveParameter] array $config): TransportInterface
    {
        return $this->createSymfonyTransportFromConstructionConfig(
            $this->transportConstructionConfig($this->resolveTransportUrl($config))
        );
    }

    /**
     * Create a pooled or direct transport for a mailer.
     *
     * @param array<string, mixed> $config
     */
    protected function createMailerTransport(
        #[SensitiveParameter]
        array $config,
        ?string $name = null,
    ): TransportInterface {
        $constructionConfig = $this->transportConstructionConfig($config, $name === null ? [] : [$name]);
        $transport = $constructionConfig['transport'];
        $poolConfig = $this->transportPoolConfig($transport, $config, named: $name !== null);

        if ($poolConfig === null) {
            return $this->createSymfonyTransportFromConstructionConfig($constructionConfig);
        }

        return $this->createPoolProxy(
            $transport,
            fn () => $this->createSymfonyTransportFromConstructionConfig($constructionConfig),
            $this->poolDefinition($transport, $poolConfig, $constructionConfig),
            TransportPoolProxy::class,
        );
    }

    /**
     * Resolve whether and how a mail transport should be pooled.
     *
     * @param array<string, mixed> $config
     * @return null|array<string, mixed>
     */
    protected function transportPoolConfig(string $transport, #[SensitiveParameter] array $config, bool $named): ?array
    {
        $poolable = in_array($transport, $this->poolableDrivers, true);

        if (! array_key_exists('pool', $config)) {
            return $named && $poolable ? [] : null;
        }

        $pool = $config['pool'];

        if ($pool === false) {
            if ($named && $poolable) {
                throw new InvalidArgumentException(
                    "Named mailers using [{$transport}] require pooling. Remove 'pool' or use Mail::build() for a direct transport."
                );
            }

            return null;
        }

        if ($pool === true) {
            $pool = [];
        } elseif (! is_array($pool)) {
            throw new InvalidArgumentException(
                'Mail transport pool configuration must be false, true, or an array of pool options.'
            );
        }

        if (! $poolable) {
            throw new InvalidArgumentException("Mail transport [{$transport}] is not registered as poolable.");
        }

        return $pool;
    }

    /**
     * Create a transport from its fully resolved construction config.
     *
     * @param array<string, mixed> $config
     */
    protected function createSymfonyTransportFromConstructionConfig(#[SensitiveParameter] array $config): TransportInterface
    {
        $transport = $config['transport'];

        $creator = $this->customCreators[$transport] ?? null;

        if ($creator !== null) {
            $instance = $creator($config);
        } else {
            $instance = match ($transport) {
                'smtp' => $this->createSmtpTransport($config),
                'sendmail' => $this->createSendmailTransport($config),
                'ses-v2' => $this->createSesV2Transport($config),
                'resend' => $this->createResendTransport($config),
                'cloudflare' => $this->createCloudflareTransport($config),
                'mail' => $this->createMailTransport(),
                'mailgun' => $this->createMailgunTransport($config),
                'postmark' => $this->createPostmarkTransport($config),
                'failover' => $this->createFailoverTransport($config),
                'roundrobin' => $this->createRoundrobinTransport($config),
                'log' => $this->createLogTransport($config),
                'array' => $this->createArrayTransport(),
                default => $this->unsupportedTransport($transport),
            };
        }

        if ($instance instanceof SmtpTransport || $instance instanceof SendmailTransport
            || ($creator !== null && $instance instanceof RoundRobinTransport)) {
            CoroutineCleanup::register($instance, static function (SmtpTransport|SendmailTransport|RoundRobinTransport $transport): void {
                $transport->stop();
            });
        }

        return $instance;
    }

    /**
     * Resolve the exact configuration consumed to construct a transport.
     *
     * @param array<string, mixed> $config
     * @param list<string> $mailerStack
     * @return array{transport: string, ...}
     */
    protected function transportConstructionConfig(#[SensitiveParameter] array $config, array $mailerStack = []): array
    {
        $transport = $config['transport'] ?? null;

        if (! is_string($transport) || trim($transport) === '') {
            $this->unsupportedTransport($transport);
        }

        if (isset($this->customCreators[$transport])) {
            // @phpstan-ignore return.type (the transport name was validated above)
            return Arr::except($config, ['pool']);
        }

        $config = Arr::except($config, self::TRANSPORT_PRESENTATION_KEYS);

        // @phpstan-ignore return.type (the transport name was validated above)
        return match ($transport) {
            'sendmail' => [
                'transport' => $transport,
                'path' => $config['path'] ?? null,
            ],
            'ses-v2' => array_merge(
                $this->config->array('services.ses', []),
                ['version' => 'latest'],
                $config,
            ),
            'resend' => [
                'transport' => $transport,
                'key' => $config['key'] ?? $this->config->nullableString('services.resend.key', null),
            ],
            'cloudflare' => [
                'transport' => $transport,
                'account_id' => $config['account_id']
                    ?? $this->config->nullableString('services.cloudflare.account_id', null),
                'key' => $config['key'] ?? $this->config->nullableString('services.cloudflare.key', null),
                ...$this->httpClientConstructionConfig($config),
            ],
            'mailgun' => $this->mailgunTransportConstructionConfig($config),
            'postmark' => [
                'transport' => $transport,
                'key' => $config['key'] ?? $this->config->nullableString('services.postmark.key', null),
                ...(isset($config['message_stream_id'])
                    ? ['message_stream_id' => $config['message_stream_id']]
                    : []),
                ...$this->httpClientConstructionConfig($config),
            ],
            'failover', 'roundrobin' => $this->compositeTransportConstructionConfig(
                $transport,
                $config,
                $mailerStack,
            ),
            'log' => [
                'transport' => $transport,
                'channel' => $config['channel'] ?? null,
            ],
            'mail', 'array' => ['transport' => $transport],
            'smtp' => $config,
            default => $this->unsupportedTransport($transport),
        };
    }

    private function unsupportedTransport(mixed $transport): never
    {
        $name = is_scalar($transport) ? $transport : '';

        throw new InvalidArgumentException("Unsupported mail transport [{$name}]. Use the exact transport name or register it with Mail::extend().");
    }

    /**
     * Resolve Mailgun's credential and HTTP-client construction config.
     *
     * @param array<string, mixed> $config
     * @return array{transport: string, scheme: mixed, endpoint: mixed, secret: mixed, domain: mixed, ...}
     */
    protected function mailgunTransportConstructionConfig(#[SensitiveParameter] array $config): array
    {
        $credentials = isset($config['secret'])
            ? $config
            : $this->config->array('services.mailgun', []);

        return [
            'transport' => 'mailgun',
            'scheme' => $credentials['scheme'] ?? 'https',
            'endpoint' => $credentials['endpoint'] ?? 'default',
            'secret' => $credentials['secret'] ?? null,
            'domain' => $credentials['domain'] ?? null,
            ...$this->httpClientConstructionConfig($config),
        ];
    }

    /**
     * Resolve a composite transport's ordered child construction configs.
     *
     * @param array<string, mixed> $config
     * @param list<string> $mailerStack
     * @return array{transport: string, mailers: list<array{transport: string, ...}>, retry_after: mixed}
     */
    protected function compositeTransportConstructionConfig(
        string $transport,
        #[SensitiveParameter]
        array $config,
        array $mailerStack,
    ): array {
        $mailers = [];

        foreach ($config['mailers'] as $name) {
            if (! is_string($name) || trim($name) === '') {
                throw new InvalidArgumentException('Composite mailer transports require non-empty mailer names.');
            }

            if (($cycleStart = array_search($name, $mailerStack, true)) !== false) {
                $cycle = [...array_slice($mailerStack, $cycleStart), $name];

                throw new InvalidArgumentException(
                    'Circular mailer transport definition detected: ' . implode(' -> ', $cycle) . '.'
                );
            }

            $childConfig = $this->getConfig($name);

            if (is_null($childConfig)) {
                throw new InvalidArgumentException("Mailer [{$name}] is not defined.");
            }

            $mailers[] = $this->transportConstructionConfig(
                $childConfig,
                [...$mailerStack, $name],
            );
        }

        return [
            'transport' => $transport,
            'mailers' => $mailers,
            'retry_after' => $config['retry_after'] ?? 60,
        ];
    }

    /**
     * Extract HTTP-client options that affect transport construction.
     *
     * @param array<string, mixed> $config
     * @return array{client?: mixed}
     */
    protected function httpClientConstructionConfig(#[SensitiveParameter] array $config): array
    {
        return ($config['client'] ?? false) ? ['client' => $config['client']] : [];
    }

    /**
     * Create an instance of the Symfony SMTP Transport driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createSmtpTransport(#[SensitiveParameter] array $config): EsmtpTransport
    {
        $factory = new EsmtpTransportFactory;

        $port = isset($config['port']) ? (int) $config['port'] : null;
        $scheme = $config['scheme'] ?? null;

        if (! $scheme) {
            $scheme = $port === 465 ? 'smtps' : 'smtp';
        }

        /** @var EsmtpTransport $transport */
        $transport = $factory->create(new Dsn(
            $scheme,
            $config['host'],
            $config['username'] ?? null,
            $config['password'] ?? null,
            $port,
            $config
        ));

        return $this->configureSmtpTransport($transport, $config);
    }

    /**
     * Configure the additional SMTP driver options.
     *
     * @param array<string, mixed> $config
     */
    protected function configureSmtpTransport(EsmtpTransport $transport, #[SensitiveParameter] array $config): EsmtpTransport
    {
        $stream = $transport->getStream();

        if ($stream instanceof SocketStream) {
            if (isset($config['source_ip'])) {
                $stream->setSourceIp($config['source_ip']);
            }

            if (isset($config['timeout'])) {
                $stream->setTimeout($config['timeout']);
            }
        }

        return $transport;
    }

    /**
     * Create an instance of the Symfony Sendmail Transport driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createSendmailTransport(#[SensitiveParameter] array $config): SendmailTransport
    {
        return new SendmailTransport($config['path']);
    }

    /**
     * Create an instance of the Symfony Amazon SES V2 Transport driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createSesV2Transport(#[SensitiveParameter] array $config): SesV2Transport
    {
        $config = $this->addSesCredentials(Arr::except($config, ['transport']));

        if (is_callable($config['credentials'] ?? null)) {
            $config['credentials'] = new SerializedCredentialProvider($config['credentials']);
        }

        $client = new SesV2Client($config);
        $client->getHandlerList()->prependInit(
            Middleware::tap(ConnectionResolver::releaseIdleConnections(...)),
            'release_idle_database_connections',
        );

        return new SesV2Transport($client, $config['options'] ?? []);
    }

    /**
     * Add the SES credentials to the configuration array.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    protected function addSesCredentials(#[SensitiveParameter] array $config): array
    {
        if (! is_callable($config['credentials'] ?? null) && ! empty($config['key']) && ! empty($config['secret'])) {
            $config['credentials'] = Arr::only($config, ['key', 'secret']);

            if (! empty($config['token'])) {
                $config['credentials']['token'] = $config['token'];
            }
        }

        return Arr::except($config, ['token']);
    }

    /**
     * Create an instance of the Resend Transport driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createResendTransport(#[SensitiveParameter] array $config): ResendTransport
    {
        return new ResendTransport(Resend::client($config['key']));
    }

    /**
     * Create an instance of the Cloudflare Transport driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createCloudflareTransport(#[SensitiveParameter] array $config): CloudflareTransport
    {
        return new CloudflareTransport(
            $config['account_id'],
            $config['key'],
            $this->getHttpClient($config),
        );
    }

    /**
     * Create an instance of the Symfony Mail Transport driver.
     */
    protected function createMailTransport(): SendmailTransport
    {
        return new SendmailTransport;
    }

    /**
     * Create an instance of the Symfony Mailgun Transport driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createMailgunTransport(#[SensitiveParameter] array $config): TransportInterface
    {
        $factory = new MailgunTransportFactory(null, $this->getHttpClient($config));

        return $factory->create(new Dsn(
            'mailgun+' . $config['scheme'],
            $config['endpoint'],
            $config['secret'],
            $config['domain']
        ));
    }

    /**
     * Create an instance of the Symfony Postmark Transport driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createPostmarkTransport(#[SensitiveParameter] array $config): PostmarkApiTransport
    {
        $factory = new PostmarkTransportFactory(null, $this->getHttpClient($config));

        $options = isset($config['message_stream_id'])
            ? ['message_stream' => $config['message_stream_id']]
            : [];

        return $factory->create(new Dsn( // @phpstan-ignore return.type (the Postmark factory creates this transport for the postmark+api scheme)
            'postmark+api',
            'default',
            $config['key'],
            null,
            null,
            $options
        ));
    }

    /**
     * Create an instance of the Symfony Failover Transport driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createFailoverTransport(#[SensitiveParameter] array $config): FailoverTransport
    {
        return $this->createRoundrobinTransportOfClass($config, FailoverTransport::class);
    }

    /**
     * Create an instance of the Symfony Roundrobin Transport driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createRoundrobinTransport(#[SensitiveParameter] array $config): RoundRobinTransport
    {
        return $this->createRoundrobinTransportOfClass($config, RoundRobinTransport::class);
    }

    /**
     * Create an instance of supplied class extending the Symfony Roundrobin Transport driver.
     *
     * @template TClass of RoundRobinTransport
     *
     * @param array<string, mixed> $config
     * @param class-string<TClass> $class
     * @return TClass
     *
     * @throws InvalidArgumentException
     */
    protected function createRoundrobinTransportOfClass(#[SensitiveParameter] array $config, string $class): RoundRobinTransport
    {
        $transports = [];

        foreach ($config['mailers'] as $childConfig) {
            $transports[] = $this->createSymfonyTransportFromConstructionConfig($childConfig);
        }

        $composite = new $class($transports, $config['retry_after'] ?? 60, $this->app->make(LoggerInterface::class));

        // Calling stop on the composite would stop its registered children twice.
        if (array_any($transports, CoroutineCleanup::isRegistered(...))) {
            CoroutineCleanup::register($composite);
        }

        return $composite;
    }

    /**
     * Create an instance of the Log Transport driver.
     *
     * @param array<string, mixed> $config
     */
    protected function createLogTransport(#[SensitiveParameter] array $config): LogTransport
    {
        $logger = $this->app->make(LoggerInterface::class);

        if ($logger instanceof LogManager) {
            $logger = $logger->channel($config['channel']);
        }

        return new LogTransport($logger);
    }

    /**
     * Create an instance of the Array Transport Driver.
     */
    protected function createArrayTransport(): ArrayTransport
    {
        return new ArrayTransport;
    }

    /**
     * Get a configured Symfony HTTP client instance.
     *
     * @param array<string, mixed> $config
     */
    protected function getHttpClient(#[SensitiveParameter] array $config): ?HttpClientInterface
    {
        // Symfony mail transports require Symfony's HttpClientInterface, not PSR-18.
        // We can't use a simple Guzzle adapter here, so coroutine safety must come
        // from pooling configured transports rather than swapping the HTTP client.
        if ($options = ($config['client'] ?? false)) {
            $maxHostConnections = Arr::pull($options, 'max_host_connections', 6);
            $maxPendingPushes = Arr::pull($options, 'max_pending_pushes', 50);

            return HttpClient::create($options, $maxHostConnections, $maxPendingPushes);
        }

        return null;
    }

    /**
     * Set a global address on the mailer by type.
     *
     * @param array<string, mixed> $config
     */
    protected function setGlobalAddress(Mailer $mailer, #[SensitiveParameter] array $config, string $type): void
    {
        $address = Arr::get($config, $type, $this->config->nullableArray('mail.' . $type, null));

        if (is_array($address) && isset($address['address'])) {
            $mailer->{'always' . Str::studly($type)}($address['address'], $address['name'] ?? null);
        }
    }

    /**
     * Get the mail connection configuration.
     *
     * @return null|array<string, mixed>
     */
    protected function getConfig(string $name): ?array
    {
        $config = $this->config->nullableArray("mail.mailers.{$name}", null);

        return $config === null ? null : $this->resolveTransportUrl($config);
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function resolveTransportUrl(#[SensitiveParameter] array $config): array
    {
        if (isset($config['url'])) {
            $config = (new ConfigurationUrlParser)->parseConfiguration($config);
            $config['transport'] = Arr::pull($config, 'driver');
        }

        return $config;
    }

    /**
     * Get the shared object-pool factory.
     */
    protected function poolFactory(): PoolFactory
    {
        return $this->app->make(PoolFactory::class);
    }

    /**
     * Get the default mail driver name.
     */
    public function getDefaultDriver(): string
    {
        return $this->config->string('mail.default');
    }

    /**
     * Set the default mail driver name.
     *
     * Mutates process-global config; per-request use races across coroutines.
     */
    #[BootOnly]
    public function setDefaultDriver(UnitEnum|string $name): void
    {
        $name = $name instanceof UnitEnum ? (string) enum_value($name) : $name;

        $this->config->set('mail.default', $name);
    }

    /**
     * Disconnect the given mailer and close its shared transport pool.
     *
     * Use this to recover broken pooled resources. Other mailers sharing the
     * pool transparently acquire a fresh pool on their next operation.
     */
    public function purge(UnitEnum|string|null $name = null): void
    {
        if ($name instanceof UnitEnum) {
            $name = (string) enum_value($name);
        }

        $name = $name === null || $name === ''
            ? $this->getDefaultDriver()
            : $name;
        $mailer = $this->mailers[$name] ?? null;

        unset($this->mailers[$name]);

        if ($mailer !== null) {
            $transport = $mailer->getSymfonyTransport();

            if ($transport instanceof TransportPoolProxy) {
                $transport->invalidatePool();
            }

            // Leave the final reference with the mailer for coroutine cleanup.
            unset($transport);

            return;
        }

        $config = $this->getConfig($name);

        if (is_null($config)) {
            return;
        }

        $constructionConfig = $this->transportConstructionConfig($config, [$name]);
        $transport = $constructionConfig['transport'];

        if (($poolConfig = $this->transportPoolConfig($transport, $config, named: true)) !== null) {
            $definition = $this->poolDefinition(
                $transport,
                $poolConfig,
                $constructionConfig,
            );

            $this->poolFactory()->purge($definition->identity);
        }
    }

    /**
     * Register a custom driver creator Closure.
     *
     * The callback persists in the singleton's customCreators array (and the
     * poolable list if $poolable is true) for the worker lifetime and applies
     * to every subsequent transport resolution.
     *
     * @return $this
     */
    #[BootOnly(whenShared: true)]
    public function extend(string $driver, Closure $callback, bool $poolable = false): static
    {
        if ($poolable) {
            $this->addPoolableDriver($driver);
        }

        $this->customCreators[$driver] = $callback;

        return $this;
    }

    /**
     * Get the application instance used by the manager.
     */
    public function getApplication(): Container
    {
        return $this->app;
    }

    /**
     * Set the application instance used by the manager.
     *
     * Swaps the singleton's container and configuration references without
     * rebuilding resolved mailers; per-request use races across coroutines and
     * breaks every concurrent mail send.
     *
     * @return $this
     */
    #[TestsOnly(whenShared: true)]
    public function setApplication(Container $app): static
    {
        $this->app = $app;
        $this->config = $app->make('config');

        return $this;
    }

    /**
     * Forget all of the resolved mailer instances.
     *
     * This is cache-only: pooled transports remain shared resources until
     * purged or reclaimed by their idle TTL.
     *
     * @return $this
     */
    #[BootOrTestsOnly(whenShared: true)]
    public function forgetMailers(): static
    {
        $this->mailers = [];

        return $this;
    }

    /**
     * Dynamically call the default driver instance.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->mailer()->{$method}(...$parameters);
    }
}
