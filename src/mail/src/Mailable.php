<?php

declare(strict_types=1);

namespace Hypervel\Mail;

use BadMethodCallException;
use Closure;
use DateInterval;
use DateTimeInterface;
use Hypervel\Container\Container;
use Hypervel\Contracts\Filesystem\Factory as FilesystemFactory;
use Hypervel\Contracts\Mail\Attachable;
use Hypervel\Contracts\Mail\Factory as MailFactory;
use Hypervel\Contracts\Mail\Mailable as MailableContract;
use Hypervel\Contracts\Mail\Mailer;
use Hypervel\Contracts\Queue\Factory as QueueFactory;
use Hypervel\Contracts\Support\Htmlable;
use Hypervel\Contracts\Support\Renderable;
use Hypervel\Contracts\Translation\HasLocalePreference;
use Hypervel\Queue\Attributes\Connection;
use Hypervel\Queue\Attributes\Delay;
use Hypervel\Queue\Attributes\Queue as QueueAttribute;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Support\Collection;
use Hypervel\Support\EncodedHtmlString;
use Hypervel\Support\HtmlString;
use Hypervel\Support\Str;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\ForwardsCalls;
use Hypervel\Support\Traits\Localizable;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Support\Traits\ReadsClassAttributes;
use Hypervel\Support\Traits\Tappable;
use Hypervel\Testing\Constraints\SeeInOrder;
use PHPUnit\Framework\Assert as PHPUnit;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

use function array_filter;
use function array_map;
use function array_merge;
use function array_values;
use function basename;
use function call_user_func;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_null;
use function is_object;
use function is_string;
use function json_encode;
use function method_exists;
use function str_starts_with;
use function substr;

class Mailable implements MailableContract, Renderable
{
    use Conditionable, ForwardsCalls, Localizable, ReadsClassAttributes, Tappable, Macroable {
        __call as macroCall;
    }

    /**
     * The locale of the message.
     */
    public ?string $locale = null;

    /**
     * The person the message is from.
     *
     * @var array<int, array{name: null|string, address: string}>
     */
    public array $from = [];

    /**
     * The "to" recipients of the message.
     *
     * @var array<int, array{name: null|string, address: string}>
     */
    public array $to = [];

    /**
     * The "cc" recipients of the message.
     *
     * @var array<int, array{name: null|string, address: string}>
     */
    public array $cc = [];

    /**
     * The "bcc" recipients of the message.
     *
     * @var array<int, array{name: null|string, address: string}>
     */
    public array $bcc = [];

    /**
     * The "reply to" recipients of the message.
     *
     * @var array<int, array{name: null|string, address: string}>
     */
    public array $replyTo = [];

    /**
     * The subject of the message.
     */
    public string $subject = '';

    /**
     * The Markdown template for the message (if applicable).
     */
    public ?string $markdown = null;

    /**
     * The HTML to use for the message.
     */
    protected ?string $html = null;

    /**
     * The view to use for the message.
     */
    public ?string $view = null;

    /**
     * The plain text view to use for the message.
     */
    public ?string $textView = null;

    /**
     * The view data for the message.
     *
     * @var array<string, mixed>
     */
    public array $viewData = [];

    /**
     * The attachments for the message.
     *
     * @var array<int, array{file: string, options: array<string, mixed>}>
     */
    public array $attachments = [];

    /**
     * The raw attachments for the message.
     *
     * @var array<int, array{data: string, name: string, options: array<string, mixed>}>
     */
    public array $rawAttachments = [];

    /**
     * The attachments from a storage disk.
     *
     * @var array<int, array{disk: null|string, path: string, name: string, options: array<string, mixed>}>
     */
    public array $diskAttachments = [];

    /**
     * The tags for the message.
     *
     * @var array<int, string>
     */
    protected array $tags = [];

    /**
     * The metadata for the message.
     *
     * @var array<string, null|int|string>
     */
    protected array $metadata = [];

    /**
     * The callbacks for the message.
     *
     * @var array<int, callable>
     */
    public array $callbacks = [];

    /**
     * The name of the theme that should be used when formatting the message.
     */
    public ?string $theme = null;

    /**
     * The name of the mailer that should send the message.
     */
    public ?string $mailer = null;

    /**
     * The rendered mailable views for testing / assertions.
     *
     * @var array{string, string}|array{}
     */
    protected array $assertionableRenderStrings = [];

    /**
     * The callback that should be invoked while building the view data.
     *
     * @var ?callable
     */
    public static $viewDataCallback;

    /** @var array<class-string, list<ReflectionProperty>> */
    private static array $viewDataProperties = [];

    /**
     * Send the message using the given mailer.
     */
    public function send(MailFactory|Mailer $mailer): ?SentMessage
    {
        return $this->withLocale($this->locale, function () use ($mailer) {
            $this->prepareMailableForDelivery();

            $mailer = $mailer instanceof MailFactory
                ? $mailer->mailer($this->mailer)
                : $mailer;

            return $mailer->send($this->buildView(), $this->buildViewData(), function ($message) {
                $this->buildFrom($message)
                    ->buildRecipients($message)
                    ->buildSubject($message)
                    ->buildTags($message)
                    ->buildMetadata($message)
                    ->runCallbacks($message)
                    ->buildAttachments($message);
            });
        });
    }

    /**
     * Queue the message for sending.
     */
    public function queue(QueueFactory $queue): mixed
    {
        $delay = $this->getAttributeValue($this, Delay::class, 'delay');

        if (isset($delay)) {
            return $this->later($delay, $queue);
        }

        $connection = $this->getAttributeValue($this, Connection::class, 'connection');

        if (is_null($connection) && method_exists($queue, 'resolveConnectionFromQueueRoute')) {
            $connection = $queue->resolveConnectionFromQueueRoute($this);
        }

        $queueName = $this->getAttributeValue($this, QueueAttribute::class, 'queue');

        if (is_null($queueName) && method_exists($queue, 'resolveQueueFromQueueRoute')) {
            $queueName = $queue->resolveQueueFromQueueRoute($this);
        }

        return $queue->connection($connection)->pushOn(
            $queueName === '' ? null : $queueName,
            $this->newQueuedJob()
        );
    }

    /**
     * Deliver the queued message after (n) seconds.
     */
    public function later(DateInterval|DateTimeInterface|int $delay, QueueFactory $queue): mixed
    {
        $connection = $this->getAttributeValue($this, Connection::class, 'connection');

        $queueName = $this->getAttributeValue($this, QueueAttribute::class, 'queue');

        if (is_null($connection) && method_exists($queue, 'resolveConnectionFromQueueRoute')) {
            $connection = $queue->resolveConnectionFromQueueRoute($this);
        }

        if (is_null($queueName) && method_exists($queue, 'resolveQueueFromQueueRoute')) {
            $queueName = $queue->resolveQueueFromQueueRoute($this);
        }

        $job = $this->newQueuedJob();

        $job->delay($delay);

        return $queue->connection($connection)->laterOn(
            $queueName === '' ? null : $queueName,
            $delay,
            $job
        );
    }

    /**
     * Make the queued mailable job instance.
     */
    protected function newQueuedJob(): mixed
    {
        $messageGroup = $this->messageGroup ?? (method_exists($this, 'messageGroup') ? $this->messageGroup() : null);

        $deduplicator = $this->deduplicator ?? (method_exists($this, 'deduplicationId') ? $this->deduplicationId(...) : null);

        return Container::getInstance()->make(SendQueuedMailable::class, ['mailable' => $this])
            ->onGroup($messageGroup)
            ->withDeduplicator($deduplicator)
            ->through(array_merge(
                method_exists($this, 'middleware') ? $this->middleware() : [],
                $this->middleware ?? []
            ));
    }

    /**
     * Render the mailable into a view.
     *
     * @throws ReflectionException
     */
    public function render(): string
    {
        return $this->withLocale($this->locale, function () {
            $this->prepareMailableForDelivery();

            /** @var Mailer $mailer */
            $mailer = Container::getInstance()
                ->make('mailer');

            return $mailer->render(
                $this->buildView(),
                $this->buildViewData()
            );
        });
    }

    /**
     * Build the view for the message.
     *
     * @return array{0: null|Closure|Htmlable|string, 1: null|Closure|Htmlable|string}|array{html?: null|Closure|Htmlable|string, text?: null|Closure|Htmlable|string, raw?: null|string}|string
     *
     * @throws ReflectionException
     */
    protected function buildView(): array|string
    {
        if (isset($this->html)) {
            return array_filter([
                'html' => new HtmlString($this->html),
                'text' => $this->textView ?? null,
            ]);
        }

        if (isset($this->markdown)) {
            return $this->buildMarkdownView();
        }

        if (isset($this->view, $this->textView)) {
            return [$this->view, $this->textView];
        }
        if (isset($this->textView)) {
            return ['text' => $this->textView];
        }

        if (isset($this->view)) {
            return $this->view;
        }

        return '';
    }

    /**
     * Build the Markdown view for the message.
     *
     * @return array{html: Closure, text: Closure}
     *
     * @throws ReflectionException
     */
    protected function buildMarkdownView(): array
    {
        $data = $this->buildViewData();

        return [
            'html' => $this->buildMarkdownHtml($data),
            'text' => $this->buildMarkdownText($data),
        ];
    }

    /**
     * Build the view data for the message.
     *
     * @return array<string, mixed>
     *
     * @throws ReflectionException
     */
    public function buildViewData(): array
    {
        $data = $this->viewData;

        if (static::$viewDataCallback) {
            $data = array_merge($data, call_user_func(static::$viewDataCallback, $this));
        }

        $class = static::class;

        if (! isset(self::$viewDataProperties[$class])) {
            $properties = [];

            foreach ((new ReflectionClass($class))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                if ($property->class !== self::class) {
                    $properties[] = $property;
                }
            }

            self::$viewDataProperties[$class] = $properties;
        }

        foreach (self::$viewDataProperties[$class] as $property) {
            if ($property->isInitialized($this)) {
                $data[$property->name] = $property->getValue($this);
            }
        }

        return array_merge($data, $this->additionalMessageData());
    }

    /**
     * Get additional meta-data to pass along with the view data.
     *
     * @return array<string, mixed>
     */
    protected function additionalMessageData(): array
    {
        return [
            '__hypervel_mailable' => $this::class,
        ];
    }

    /**
     * Build the HTML view for a Markdown message.
     *
     * @param array<string, mixed> $viewData
     */
    protected function buildMarkdownHtml(array $viewData): Closure
    {
        return fn ($data) => Container::getInstance()->make(Markdown::class)->render(
            // @phpstan-ignore argument.type (called only for a Markdown mailable)
            $this->markdown,
            array_merge($data, $viewData),
            theme: $this->markdownTheme()
        );
    }

    /**
     * Build the text view for a Markdown message.
     *
     * @param array<string, mixed> $viewData
     */
    protected function buildMarkdownText(array $viewData): Closure
    {
        return function ($data) use ($viewData) {
            if (isset($data['message'])) {
                $data = array_merge($data, [
                    'message' => new TextMessage($data['message']),
                ]);
            }

            return $this->textView ?? Container::getInstance()->make(Markdown::class)->renderText(
                // @phpstan-ignore argument.type (called only for a Markdown mailable)
                $this->markdown,
                array_merge($data, $viewData)
            );
        };
    }

    /**
     * Resolve the Markdown theme for this message.
     */
    protected function markdownTheme(): string
    {
        return $this->theme ?: Container::getInstance()->make('config')->string(
            'mail.markdown.theme',
            'default',
        );
    }

    /**
     * Add the sender to the message.
     *
     * @return $this
     */
    protected function buildFrom(Message $message): static
    {
        if (! empty($this->from)) {
            $message->from($this->from[0]['address'], $this->from[0]['name']);
        }

        return $this;
    }

    /**
     * Add all of the recipients to the message.
     *
     * @return $this
     */
    protected function buildRecipients(Message $message): static
    {
        foreach (['to', 'cc', 'bcc', 'replyTo'] as $type) {
            foreach ($this->{$type} as $recipient) {
                $message->{$type}($recipient['address'], $recipient['name']);
            }
        }

        return $this;
    }

    /**
     * Set the subject for the message.
     *
     * @return $this
     */
    protected function buildSubject(Message $message): static
    {
        if ($this->subject) {
            $message->subject($this->subject);
        } else {
            $message->subject(Str::title(Str::snake(class_basename($this), ' ')));
        }

        return $this;
    }

    /**
     * Add all of the attachments to the message.
     *
     * @return $this
     */
    protected function buildAttachments(Message $message): static
    {
        foreach ($this->attachments as $attachment) {
            $message->attach($attachment['file'], $attachment['options']);
        }

        foreach ($this->rawAttachments as $attachment) {
            $message->attachData(
                $attachment['data'],
                $attachment['name'],
                $attachment['options']
            );
        }

        $this->buildDiskAttachments($message);

        return $this;
    }

    /**
     * Add all of the disk attachments to the message.
     */
    protected function buildDiskAttachments(Message $message): void
    {
        foreach ($this->diskAttachments as $attachment) {
            $storage = Container::getInstance()->make(
                FilesystemFactory::class
            )->disk($attachment['disk']);

            $options = $attachment['options'];

            if (! isset($options['mime'])) {
                $mime = $storage->mimeType($attachment['path']);

                if ($mime !== false) {
                    $options['mime'] = $mime;
                }
            }

            $message->attachData(
                // @phpstan-ignore argument.type (a missing attachment fails on the parameter type)
                $storage->get($attachment['path']),
                $attachment['name'] ?? basename($attachment['path']),
                $options
            );
        }
    }

    /**
     * Add all defined tags to the message.
     *
     * @return $this
     */
    protected function buildTags(Message $message): static
    {
        if ($this->tags) {
            foreach ($this->tags as $tag) {
                $message->getHeaders()->add(new TagHeader($tag));
            }
        }

        return $this;
    }

    /**
     * Add all defined metadata to the message.
     *
     * @return $this
     */
    protected function buildMetadata(Message $message): static
    {
        if ($this->metadata) {
            foreach ($this->metadata as $key => $value) {
                $message->getHeaders()->add(new MetadataHeader($key, (string) $value));
            }
        }

        return $this;
    }

    /**
     * Run the callbacks for the message.
     *
     * @return $this
     */
    protected function runCallbacks(Message $message): static
    {
        foreach ($this->callbacks as $callback) {
            $callback($message->getSymfonyMessage());
        }

        return $this;
    }

    /**
     * Set the locale of the message.
     *
     * @return $this
     */
    public function locale(?string $locale): static
    {
        $this->locale = $locale;

        return $this;
    }

    /**
     * Set the priority of this message.
     *
     * The value is an integer where 1 is the highest priority and 5 is the lowest.
     *
     * @return $this
     */
    public function priority(int $level = 3): static
    {
        $this->callbacks[] = static function (Email $message) use ($level): void {
            $message->priority($level);
        };

        return $this;
    }

    /**
     * Set the sender of the message.
     *
     * @param array<array-key, mixed>|object|string $address
     * @return $this
     */
    public function from(array|object|string $address, ?string $name = null): static
    {
        return $this->setAddress($address, $name, 'from');
    }

    /**
     * Determine if the given recipient is set on the mailable.
     *
     * @param array<array-key, mixed>|object|string $address
     */
    public function hasFrom(array|object|string $address, ?string $name = null): bool
    {
        return $this->hasRecipient($address, $name, 'from');
    }

    /**
     * Set the recipients of the message.
     *
     * @return $this
     */
    public function to(array|object|string $address, ?string $name = null): static
    {
        if (! $this->locale && $address instanceof HasLocalePreference) {
            $this->locale($address->preferredLocale());
        }

        return $this->setAddress($address, $name, 'to');
    }

    /**
     * Determine if the given recipient is set on the mailable.
     *
     * @param array<array-key, mixed>|object|string $address
     */
    public function hasTo(array|object|string $address, ?string $name = null): bool
    {
        return $this->hasRecipient($address, $name, 'to');
    }

    /**
     * Set the recipients of the message.
     *
     * @return $this
     */
    public function cc(array|object|string $address, ?string $name = null): static
    {
        return $this->setAddress($address, $name, 'cc');
    }

    /**
     * Determine if the given recipient is set on the mailable.
     *
     * @param array<array-key, mixed>|object|string $address
     */
    public function hasCc(array|object|string $address, ?string $name = null): bool
    {
        return $this->hasRecipient($address, $name, 'cc');
    }

    /**
     * Set the recipients of the message.
     *
     * @return $this
     */
    public function bcc(array|object|string $address, ?string $name = null): static
    {
        return $this->setAddress($address, $name, 'bcc');
    }

    /**
     * Determine if the given recipient is set on the mailable.
     *
     * @param array<array-key, mixed>|object|string $address
     */
    public function hasBcc(array|object|string $address, ?string $name = null): bool
    {
        return $this->hasRecipient($address, $name, 'bcc');
    }

    /**
     * Set the "reply to" address of the message.
     *
     * @param array<array-key, mixed>|object|string $address
     * @return $this
     */
    public function replyTo(array|object|string $address, ?string $name = null): static
    {
        return $this->setAddress($address, $name, 'replyTo');
    }

    /**
     * Determine if the given replyTo is set on the mailable.
     *
     * @param array<array-key, mixed>|object|string $address
     */
    public function hasReplyTo(array|object|string $address, ?string $name = null): bool
    {
        return $this->hasRecipient($address, $name, 'replyTo');
    }

    /**
     * Set the recipients of the message.
     *
     * All recipients are stored internally as [['name' => ?, 'address' => ?]]
     *
     * @param array<array-key, mixed>|object|string $address
     * @return $this
     */
    protected function setAddress(array|object|string $address, ?string $name = null, string $property = 'to'): static
    {
        if (empty($address)) {
            return $this;
        }

        foreach ($this->addressesToArray($address, $name) as $recipient) {
            $recipient = $this->normalizeRecipient($recipient);

            $this->{$property}[] = [
                'name' => $recipient->name ?? null,
                // @phpstan-ignore property.notFound (a recipient object exposes its email)
                'address' => $recipient->email,
            ];
        }

        $this->{$property} = (new Collection($this->{$property}))
            ->reverse()
            ->unique('address')
            ->reverse()
            ->values()
            ->all();

        return $this;
    }

    /**
     * Convert the given recipient arguments to an array.
     *
     * @param array<array-key, mixed>|object|string $address
     * @return array<array-key, mixed>
     */
    protected function addressesToArray(array|object|string $address, ?string $name): array
    {
        if (! is_array($address) && ! $address instanceof Collection) {
            $address = is_string($name) ? [['name' => $name, 'email' => $address]] : [$address];
        }

        return $address instanceof Collection
            ? $address->toArray()
            : $address;
    }

    /**
     * Convert the given recipient into an object.
     */
    protected function normalizeRecipient(mixed $recipient): object
    {
        if (is_array($recipient)) {
            if (array_values($recipient) === $recipient) {
                return (object) array_map(function ($email) {
                    return ['email' => $email];
                }, $recipient);
            }

            return (object) $recipient;
        }
        if (is_string($recipient)) {
            return (object) ['email' => $recipient];
        }
        if ($recipient instanceof Address) {
            return (object) ['email' => $recipient->getAddress(), 'name' => $recipient->getName()];
        }
        if ($recipient instanceof Mailables\Address) {
            return (object) ['email' => $recipient->address, 'name' => $recipient->name];
        }

        return $recipient;
    }

    /**
     * Determine if the given recipient is set on the mailable.
     *
     * @param array<array-key, mixed>|object|string $address
     * @param 'bcc'|'cc'|'from'|'replyTo'|'to' $property
     */
    protected function hasRecipient(array|object|string $address, ?string $name = null, string $property = 'to'): bool
    {
        if (empty($address)) {
            return false;
        }

        $expected = $this->normalizeRecipient(
            $this->addressesToArray($address, $name)[0]
        );

        $expected = [
            'name' => $expected->name ?? null,
            // @phpstan-ignore property.notFound (a recipient object exposes its email)
            'address' => $expected->email,
        ];

        if ($this->hasEnvelopeRecipient($expected['address'], $expected['name'], $property)) {
            return true;
        }

        return (new Collection($this->{$property}))->contains(function ($actual) use ($expected) {
            if (! isset($expected['name'])) {
                return $actual['address'] === $expected['address'];
            }

            // Symfony addresses without a name report '', while other recipients store null.
            return $actual['address'] === $expected['address']
                && ($actual['name'] ?? '') === $expected['name'];
        });
    }

    /**
     * Determine if the mailable "envelope" method defines a recipient.
     *
     * @param 'bcc'|'cc'|'from'|'replyTo'|'to' $property
     */
    private function hasEnvelopeRecipient(string $address, ?string $name, string $property): bool
    {
        return method_exists($this, 'envelope') && match ($property) {
            'from' => $this->envelope()->isFrom($address, $name),
            'to' => $this->envelope()->hasTo($address, $name),
            'cc' => $this->envelope()->hasCc($address, $name),
            'bcc' => $this->envelope()->hasBcc($address, $name),
            'replyTo' => $this->envelope()->hasReplyTo($address, $name),
        };
    }

    /**
     * Set the subject of the message.
     *
     * @return $this
     */
    public function subject(string $subject): static
    {
        $this->subject = $subject;

        return $this;
    }

    /**
     * Determine if the mailable has the given subject.
     */
    public function hasSubject(string $subject): bool
    {
        return $this->subject === $subject
            || (method_exists($this, 'envelope') && $this->envelope()->hasSubject($subject));
    }

    /**
     * Set the Markdown template for the message.
     *
     * @param array<string, mixed> $data
     * @return $this
     */
    public function markdown(string $view, array $data = []): static
    {
        $this->markdown = $view;
        $this->viewData = array_merge($this->viewData, $data);

        return $this;
    }

    /**
     * Set the view and view data for the message.
     *
     * @param array<string, mixed> $data
     * @return $this
     */
    public function view(string $view, array $data = []): static
    {
        $this->view = $view;
        $this->viewData = array_merge($this->viewData, $data);

        return $this;
    }

    /**
     * Set the rendered HTML content for the message.
     *
     * @return $this
     */
    public function html(string $html): static
    {
        $this->html = $html;

        return $this;
    }

    /**
     * Set the plain text view for the message.
     *
     * @param array<string, mixed> $data
     * @return $this
     */
    public function text(string $textView, array $data = []): static
    {
        $this->textView = $textView;
        $this->viewData = array_merge($this->viewData, $data);

        return $this;
    }

    /**
     * Set the view data for the message.
     *
     * @param array<string, mixed>|string $key
     * @return $this
     */
    public function with(array|string $key, mixed $value = null): static
    {
        if (is_array($key)) {
            $this->viewData = array_merge($this->viewData, $key);
        } else {
            $this->viewData[$key] = $value;
        }

        return $this;
    }

    /**
     * Attach a file to the message.
     *
     * @param array<string, mixed> $options
     * @return $this
     */
    public function attach(Attachable|Attachment|string $file, array $options = []): static
    {
        if ($file instanceof Attachable) {
            $file = $file->toMailAttachment();
        }

        if ($file instanceof Attachment) {
            return $file->attachTo($this, $options);
        }

        $this->attachments = (new Collection($this->attachments))
            ->push(['file' => $file, 'options' => $options])
            ->unique('file')
            ->all();

        return $this;
    }

    /**
     * Attach multiple files to the message.
     *
     * @param array<array-key, array<string, mixed>|Attachable|Attachment|string> $files
     * @return $this
     */
    public function attachMany(array $files): static
    {
        foreach ($files as $file => $options) {
            if (is_int($file)) {
                // @phpstan-ignore argument.type (a numeric key holds the file)
                $this->attach($options);
            } else {
                // @phpstan-ignore argument.type (a file key holds its options)
                $this->attach($file, $options);
            }
        }

        return $this;
    }

    /**
     * Determine if the mailable has the given attachment.
     *
     * @param array<string, mixed> $options
     */
    public function hasAttachment(Attachable|Attachment|string $file, array $options = []): bool
    {
        if ($file instanceof Attachable) {
            $file = $file->toMailAttachment();
        }

        if ($file instanceof Attachment && $this->hasDeclaredAttachment($file, $options)) {
            return true;
        }

        if ($file instanceof Attachment) {
            $parts = $file->attachWith(
                fn ($path) => [$path, [
                    'as' => $options['as'] ?? $file->as,
                    'mime' => $options['mime'] ?? $file->mime,
                ]],
                fn ($data) => $this->hasAttachedData($data(), $options['as'] ?? $file->as, ['mime' => $options['mime'] ?? $file->mime])
            );

            if ($parts === true) {
                return true;
            }

            [$file, $options] = $parts === false
                ? [null, []]
                : $parts;
        }

        return (new Collection($this->attachments))->contains(
            fn ($attachment) => $attachment['file'] === $file && array_filter($attachment['options']) === array_filter($options)
        );
    }

    /**
     * Determine if the mailable has the given declared attachment.
     *
     * @param array<string, mixed> $options
     */
    private function hasDeclaredAttachment(Attachment $attachment, array $options = []): bool
    {
        if (! method_exists($this, 'attachments')) {
            return false;
        }

        $attachments = $this->attachments();

        return (new Collection(is_object($attachments) ? [$attachments] : $attachments))
            ->map(fn ($attached) => $attached instanceof Attachable ? $attached->toMailAttachment() : $attached)
            ->contains(fn ($attached) => $attached->isEquivalent($attachment, $options));
    }

    /**
     * Attach a file to the message from storage.
     *
     * @param array<string, mixed> $options
     * @return $this
     */
    public function attachFromStorage(string $path, ?string $name = null, array $options = []): static
    {
        return $this->attachFromStorageDisk(null, $path, $name, $options);
    }

    /**
     * Attach a file to the message from storage.
     *
     * @param array<string, mixed> $options
     * @return $this
     */
    public function attachFromStorageDisk(?string $disk, string $path, ?string $name = null, array $options = []): static
    {
        $this->diskAttachments = (new Collection($this->diskAttachments))->push([
            'disk' => $disk,
            'path' => $path,
            'name' => $name ?? basename($path),
            'options' => $options,
        ])
            ->unique(fn ($file) => $file['name'] . $file['disk'] . $file['path'])
            ->all();

        return $this;
    }

    /**
     * Determine if the mailable has the given attachment from storage.
     *
     * @param array<string, mixed> $options
     */
    public function hasAttachmentFromStorage(string $path, ?string $name = null, array $options = []): bool
    {
        return $this->hasAttachmentFromStorageDisk(null, $path, $name, $options);
    }

    /**
     * Determine if the mailable has the given attachment from a specific storage disk.
     *
     * @param array<string, mixed> $options
     */
    public function hasAttachmentFromStorageDisk(?string $disk, string $path, ?string $name = null, array $options = []): bool
    {
        return (new Collection($this->diskAttachments))->contains(
            fn ($attachment) => $attachment['disk'] === $disk
                && $attachment['path'] === $path
                && $attachment['name'] === ($name ?? basename($path))
                && $attachment['options'] === $options
        );
    }

    /**
     * Attach in-memory data as an attachment.
     *
     * @param array<string, mixed> $options
     * @return $this
     */
    public function attachData(string $data, string $name, array $options = []): static
    {
        $this->rawAttachments = (new Collection($this->rawAttachments))
            ->push(['data' => $data, 'name' => $name, 'options' => $options])
            ->unique(fn ($file) => $file['name'] . $file['data'])
            ->all();

        return $this;
    }

    /**
     * Determine if the mailable has the given data as an attachment.
     *
     * @param array<string, mixed> $options
     */
    public function hasAttachedData(string $data, ?string $name, array $options = []): bool
    {
        return (new Collection($this->rawAttachments))->contains(
            fn ($attachment) => $attachment['data'] === $data
                && $attachment['name'] === $name
                && array_filter($attachment['options']) === array_filter($options)
        );
    }

    /**
     * Add a tag header to the message when supported by the underlying transport.
     *
     * @return $this
     */
    public function tag(string $value): static
    {
        $this->tags[] = $value;

        return $this;
    }

    /**
     * Determine if the mailable has the given tag.
     */
    public function hasTag(string $value): bool
    {
        return in_array($value, $this->tags, true)
            || (method_exists($this, 'envelope') && in_array($value, $this->envelope()->tags, true));
    }

    /**
     * Add a metadata header to the message when supported by the underlying transport.
     *
     * @param array<string, null|int|string>|string $key
     * @return $this
     */
    public function metadata(array|string $key, int|string|null $value = null): static
    {
        if (is_array($key)) {
            $this->metadata = array_merge($this->metadata, $key);
        } else {
            $this->metadata[$key] = $value;
        }

        return $this;
    }

    /**
     * Determine if the mailable has the given metadata.
     */
    public function hasMetadata(string $key, int|string $value): bool
    {
        return (isset($this->metadata[$key]) && (string) $this->metadata[$key] === (string) $value)
            || (method_exists($this, 'envelope') && $this->envelope()->hasMetadata($key, $value));
    }

    /**
     * Assert that the mailable is from the given address.
     *
     * @param array<array-key, mixed>|object|string $address
     * @return $this
     */
    public function assertFrom(array|object|string $address, ?string $name = null): static
    {
        $this->renderForAssertions();

        $expected = $this->formatAssertionRecipient($address, $name);
        $actual = $this->formatActualRecipients($this->from);

        PHPUnit::assertTrue(
            $this->hasFrom($address, $name),
            "Email was not from expected address.\nExpected: [{$expected}]\nActual: [{$actual}]"
        );

        return $this;
    }

    /**
     * Assert that the mailable has the given recipient.
     *
     * @param array<array-key, mixed>|object|string $address
     * @return $this
     */
    public function assertTo(array|object|string $address, ?string $name = null): static
    {
        $this->renderForAssertions();

        $expected = $this->formatAssertionRecipient($address, $name);
        $actual = $this->formatActualRecipients($this->to);

        PHPUnit::assertTrue(
            $this->hasTo($address, $name),
            "Did not see expected recipient in email 'to' recipients.\nExpected: [{$expected}]\nActual: [{$actual}]"
        );

        return $this;
    }

    /**
     * Assert that the mailable has the given recipient.
     *
     * @param array<array-key, mixed>|object|string $address
     * @return $this
     */
    public function assertHasTo(array|object|string $address, ?string $name = null): static
    {
        return $this->assertTo($address, $name);
    }

    /**
     * Assert that the mailable has the given recipient.
     *
     * @param array<array-key, mixed>|object|string $address
     * @return $this
     */
    public function assertHasCc(array|object|string $address, ?string $name = null): static
    {
        $this->renderForAssertions();

        $expected = $this->formatAssertionRecipient($address, $name);
        $actual = $this->formatActualRecipients($this->cc);

        PHPUnit::assertTrue(
            $this->hasCc($address, $name),
            "Did not see expected recipient in email 'cc' recipients.\nExpected: [{$expected}]\nActual: [{$actual}]"
        );

        return $this;
    }

    /**
     * Assert that the mailable has the given recipient.
     *
     * @param array<array-key, mixed>|object|string $address
     * @return $this
     */
    public function assertHasBcc(array|object|string $address, ?string $name = null): static
    {
        $this->renderForAssertions();

        $expected = $this->formatAssertionRecipient($address, $name);
        $actual = $this->formatActualRecipients($this->bcc);

        PHPUnit::assertTrue(
            $this->hasBcc($address, $name),
            "Did not see expected recipient in email 'bcc' recipients.\nExpected: [{$expected}]\nActual: [{$actual}]"
        );

        return $this;
    }

    /**
     * Assert that the mailable has the given "reply to" address.
     *
     * @param array<array-key, mixed>|object|string $address
     * @return $this
     */
    public function assertHasReplyTo(array|object|string $address, ?string $name = null): static
    {
        $this->renderForAssertions();

        $expected = $this->formatAssertionRecipient($address, $name);
        $actual = $this->formatActualRecipients($this->replyTo);

        PHPUnit::assertTrue(
            $this->hasReplyTo($address, $name),
            "Did not see expected address as email 'reply to' recipient.\nExpected: [{$expected}]\nActual: [{$actual}]"
        );

        return $this;
    }

    /**
     * Format the mailable recipient for display in an assertion message.
     *
     * @param array<array-key, mixed>|object|string $address
     */
    private function formatAssertionRecipient(array|object|string $address, ?string $name = null): string
    {
        if (! is_string($address)) {
            $address = json_encode($address, JSON_THROW_ON_ERROR);
        }

        if (filled($name)) {
            $address .= ' (' . $name . ')';
        }

        return $address;
    }

    /**
     * Format actual recipients for display in assertion messages.
     *
     * @param array<int, array{name: null|string, address: string}> $recipients
     */
    private function formatActualRecipients(array $recipients): string
    {
        if (empty($recipients)) {
            return 'none';
        }

        return (new Collection($recipients))->map(function ($recipient) {
            $formatted = $recipient['address'];
            if (! empty($recipient['name'])) {
                $formatted .= ' (' . $recipient['name'] . ')';
            }

            return $formatted;
        })->implode(', ');
    }

    /**
     * Assert that the mailable has the given subject.
     *
     * @return $this
     */
    public function assertHasSubject(string $subject): static
    {
        $this->renderForAssertions();

        // Rendering already hydrates the envelope; use the same fallback as buildSubject().
        $actualSubject = $this->subject ?: Str::title(Str::snake(class_basename($this), ' '));

        PHPUnit::assertTrue(
            $actualSubject === $subject,
            "Email subject does not match expected value.\nExpected: [{$subject}]\nActual: [{$actualSubject}]"
        );

        return $this;
    }

    /**
     * Assert that the given text is present in the HTML email body.
     *
     * @return $this
     */
    public function assertSeeInHtml(string $string, bool $escape = true): static
    {
        $string = $escape ? EncodedHtmlString::convert($string, withQuote: true) : $string;

        [$html] = $this->renderForAssertions();

        PHPUnit::assertStringContainsString(
            $string,
            $html,
            "Did not see expected text [{$string}] within email body."
        );

        return $this;
    }

    /**
     * Assert that the given text is not present in the HTML email body.
     *
     * @return $this
     */
    public function assertDontSeeInHtml(string $string, bool $escape = true): static
    {
        $string = $escape ? EncodedHtmlString::convert($string, withQuote: true) : $string;

        [$html] = $this->renderForAssertions();

        PHPUnit::assertStringNotContainsString(
            $string,
            $html,
            "Saw unexpected text [{$string}] within email body."
        );

        return $this;
    }

    /**
     * Assert that the given text strings are present in order in the HTML email body.
     *
     * @param list<string> $strings
     * @return $this
     */
    public function assertSeeInOrderInHtml(array $strings, bool $escape = true): static
    {
        $strings = $escape ? array_map(function ($string) {
            return EncodedHtmlString::convert($string, withQuote: true);
        }, $strings) : $strings;

        [$html] = $this->renderForAssertions();

        PHPUnit::assertThat($strings, new SeeInOrder($html));

        return $this;
    }

    /**
     * Assert that the given text is present in the plain-text email body.
     *
     * @return $this
     */
    public function assertSeeInText(string $string): static
    {
        [, $text] = $this->renderForAssertions();

        PHPUnit::assertStringContainsString(
            $string,
            $text,
            "Did not see expected text [{$string}] within text email body."
        );

        return $this;
    }

    /**
     * Assert that the given text is not present in the plain-text email body.
     *
     * @return $this
     */
    public function assertDontSeeInText(string $string): static
    {
        [, $text] = $this->renderForAssertions();

        PHPUnit::assertStringNotContainsString(
            $string,
            $text,
            "Saw unexpected text [{$string}] within text email body."
        );

        return $this;
    }

    /**
     * Assert that the given text strings are present in order in the plain-text email body.
     *
     * @param list<string> $strings
     * @return $this
     */
    public function assertSeeInOrderInText(array $strings): static
    {
        [, $text] = $this->renderForAssertions();

        PHPUnit::assertThat($strings, new SeeInOrder($text));

        return $this;
    }

    /**
     * Assert the mailable has no attachments.
     *
     * @return $this
     */
    public function assertHasNoAttachments(): static
    {
        $this->renderForAssertions();

        PHPUnit::assertEmpty(
            $this->attachments,
            'Expected no attachments, but found [' . count($this->attachments) . '] file attachment(s).'
        );

        PHPUnit::assertEmpty(
            $this->rawAttachments,
            'Expected no attachments, but found [' . count($this->rawAttachments) . '] raw data attachment(s).'
        );

        PHPUnit::assertEmpty(
            $this->diskAttachments,
            'Expected no attachments, but found [' . count($this->diskAttachments) . '] storage attachment(s).'
        );

        return $this;
    }

    /**
     * Assert the mailable has the given attachment.
     *
     * @param array<string, mixed> $options
     * @return $this
     */
    public function assertHasAttachment(Attachable|Attachment|string $file, array $options = []): static
    {
        $this->renderForAssertions();

        PHPUnit::assertTrue(
            $this->hasAttachment($file, $options),
            'Did not find the expected attachment.'
        );

        return $this;
    }

    /**
     * Assert the mailable has the given data as an attachment.
     *
     * @param array<string, mixed> $options
     * @return $this
     */
    public function assertHasAttachedData(string $data, string $name, array $options = []): static
    {
        $this->renderForAssertions();

        PHPUnit::assertTrue(
            $this->hasAttachedData($data, $name, $options),
            'Did not find the expected attachment.'
        );

        return $this;
    }

    /**
     * Assert the mailable has the given attachment from storage.
     *
     * @param array<string, mixed> $options
     * @return $this
     */
    public function assertHasAttachmentFromStorage(string $path, ?string $name = null, array $options = []): static
    {
        $this->renderForAssertions();

        PHPUnit::assertTrue(
            $this->hasAttachmentFromStorage($path, $name, $options),
            'Did not find the expected attachment.'
        );

        return $this;
    }

    /**
     * Assert the mailable has the given attachment from a specific storage disk.
     *
     * @param array<string, mixed> $options
     * @return $this
     */
    public function assertHasAttachmentFromStorageDisk(string $disk, string $path, ?string $name = null, array $options = []): static
    {
        $this->renderForAssertions();

        PHPUnit::assertTrue(
            $this->hasAttachmentFromStorageDisk($disk, $path, $name, $options),
            'Did not find the expected attachment.'
        );

        return $this;
    }

    /**
     * Assert that the mailable has the given tag.
     *
     * @return $this
     */
    public function assertHasTag(string $tag): static
    {
        $this->renderForAssertions();

        $actualTagsString = empty($this->tags) ? 'none' : implode(', ', $this->tags);

        PHPUnit::assertTrue(
            $this->hasTag($tag),
            "Did not see expected tag in email tags.\nExpected: [{$tag}]\nActual: [{$actualTagsString}]"
        );

        return $this;
    }

    /**
     * Assert that the mailable has the given metadata.
     *
     * @return $this
     */
    public function assertHasMetadata(string $key, int|string $value): static
    {
        $this->renderForAssertions();

        $actualValue = $this->metadata[$key] ?? null;
        $actualString = $actualValue !== null ? "[{$key}] => [{$actualValue}]" : "key [{$key}] not found";

        PHPUnit::assertTrue(
            $this->hasMetadata($key, $value),
            "Email metadata does not match expected value.\nExpected: [{$key}] => [{$value}]\nActual: {$actualString}"
        );

        return $this;
    }

    /**
     * Render the HTML and plain-text version of the mailable into views for assertions.
     *
     * @return array{string, string}
     *
     * @throws ReflectionException
     */
    protected function renderForAssertions(): array
    {
        if ($this->assertionableRenderStrings) {
            return $this->assertionableRenderStrings;
        }

        return $this->assertionableRenderStrings = $this->withLocale($this->locale, function (): array {
            $this->prepareMailableForDelivery();

            /** @var Mailer $mailer */
            $mailer = Container::getInstance()
                ->make('mailer');

            $html = $mailer->render(
                $view = $this->buildView(),
                $this->buildViewData()
            );

            if (is_array($view) && isset($view[1])) {
                $text = $view[1];
            }

            $text ??= $view['text'] ?? '';

            if (! empty($text) && ! $text instanceof Htmlable) {
                $text = $mailer->render(
                    $text,
                    $this->buildViewData()
                );
            }

            // Match the mailer's conversion for Htmlable views, which need not be stringable.
            return [(string) $html, $text instanceof Htmlable ? $text->toHtml() : (string) $text];
        });
    }

    /**
     * Prepare the mailable instance for delivery.
     */
    protected function prepareMailableForDelivery(): void
    {
        if (method_exists($this, 'build')) {
            Container::getInstance()->call([$this, 'build']);
        }

        $this->ensureHeadersAreHydrated();
        $this->ensureEnvelopeIsHydrated();
        $this->ensureContentIsHydrated();
        $this->ensureAttachmentsAreHydrated();
    }

    /**
     * Ensure the mailable's headers are hydrated from the "headers" method.
     */
    private function ensureHeadersAreHydrated(): void
    {
        if (! method_exists($this, 'headers')) {
            return;
        }

        $headers = $this->headers();

        $this->withSymfonyMessage(static function (Email $message) use ($headers): void {
            if ($headers->messageId) {
                $message->getHeaders()->addIdHeader('Message-Id', $headers->messageId);
            }

            if (count($headers->references) > 0) {
                $message->getHeaders()->addTextHeader('References', $headers->referencesString());
            }

            foreach ($headers->text as $key => $value) {
                $message->getHeaders()->addTextHeader($key, $value);
            }
        });
    }

    /**
     * Ensure the mailable's "envelope" data is hydrated from the "envelope" method.
     */
    private function ensureEnvelopeIsHydrated(): void
    {
        if (! method_exists($this, 'envelope')) {
            return;
        }

        $envelope = $this->envelope();

        if (isset($envelope->from)) {
            $this->from($envelope->from->address, $envelope->from->name);
        }

        foreach (['to', 'cc', 'bcc', 'replyTo'] as $type) {
            foreach ($envelope->{$type} as $address) {
                $this->{$type}($address->address, $address->name);
            }
        }

        if ($envelope->subject) {
            $this->subject($envelope->subject);
        }

        foreach ($envelope->tags as $tag) {
            $this->tag($tag);
        }

        foreach ($envelope->metadata as $key => $value) {
            $this->metadata($key, $value);
        }

        foreach ($envelope->using as $callback) {
            $this->withSymfonyMessage($callback);
        }
    }

    /**
     * Ensure the mailable's content is hydrated from the "content" method.
     */
    private function ensureContentIsHydrated(): void
    {
        if (! method_exists($this, 'content')) {
            return;
        }

        $content = $this->content();

        if ($content->view) {
            $this->view($content->view);
        }

        if ($content->html) {
            $this->view($content->html);
        }

        if ($content->text) {
            $this->text($content->text);
        }

        if ($content->markdown) {
            $this->markdown($content->markdown);
        }

        if ($content->htmlString) {
            $this->html($content->htmlString);
        }

        foreach ($content->with as $key => $value) {
            $this->with($key, $value);
        }
    }

    /**
     * Ensure the mailable's attachments are hydrated from the "attachments" method.
     */
    private function ensureAttachmentsAreHydrated(): void
    {
        if (! method_exists($this, 'attachments')) {
            return;
        }

        $attachments = $this->attachments();

        (new Collection(is_object($attachments) ? [$attachments] : $attachments))
            ->each(function ($attachment) {
                $this->attach($attachment);
            });
    }

    /**
     * Determine if the mailable will be sent by the given mailer.
     */
    public function usesMailer(string $mailer): bool
    {
        return $this->mailer === $mailer;
    }

    /**
     * Set the name of the mailer that should send the message.
     *
     * @return $this
     */
    public function mailer(?string $mailer): static
    {
        $this->mailer = $mailer;

        return $this;
    }

    /**
     * Register a callback to be called with the Symfony message instance.
     *
     * @return $this
     */
    public function withSymfonyMessage(callable $callback): static
    {
        $this->callbacks[] = $callback;

        return $this;
    }

    /**
     * Register a callback to be called while building the view data.
     *
     * The callback persists in a static property for the worker lifetime
     * and runs on every Mailable render across all coroutines.
     */
    #[BootOnly]
    public static function buildViewDataUsing(callable $callback): void
    {
        static::$viewDataCallback = $callback;
    }

    /**
     * Flush all static state.
     */
    public static function flushState(): void
    {
        static::$viewDataCallback = null;
        self::$viewDataProperties = [];
        static::flushMacros();
    }

    /**
     * Dynamically bind parameters to the message.
     *
     * @param array<array-key, mixed> $parameters
     *
     * @throws BadMethodCallException
     */
    public function __call(string $method, array $parameters): mixed
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        if (str_starts_with($method, 'with')) {
            return $this->with(Str::camel(substr($method, 4)), $parameters[0]);
        }

        static::throwBadMethodCallException($method);
    }
}
