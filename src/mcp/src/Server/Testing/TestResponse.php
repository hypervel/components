<?php

declare(strict_types=1);

namespace Hypervel\Mcp\Server\Testing;

use Closure;
use Hypervel\Container\Container;
use Hypervel\Contracts\Auth\Authenticatable;
use Hypervel\Mcp\Enums\ElicitationAction;
use Hypervel\Mcp\Exceptions\JsonRpcException;
use Hypervel\Mcp\Server;
use Hypervel\Mcp\Server\Primitive;
use Hypervel\Mcp\Server\Prompt;
use Hypervel\Mcp\Server\Resource;
use Hypervel\Mcp\Server\Tool;
use Hypervel\Mcp\Transport\JsonRpcRequest;
use Hypervel\Mcp\Transport\JsonRpcResponse;
use Hypervel\Support\Arr;
use Hypervel\Support\Json;
use Hypervel\Support\Traits\Conditionable;
use Hypervel\Support\Traits\Macroable;
use Hypervel\Testing\AssertableJsonString;
use Hypervel\Testing\Fluent\AssertableJson;
use PHPUnit\Framework\Assert;
use RuntimeException;
use stdClass;

use function array_any;
use function array_filter;
use function array_key_exists;
use function array_key_first;
use function count;
use function Hypervel\Support\enum_value;
use function is_array;
use function is_iterable;
use function is_null;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function str_contains;
use function ucfirst;

class TestResponse
{
    use Conditionable;
    use Macroable;

    protected JsonRpcResponse $response;

    /**
     * @var array<int, JsonRpcResponse>
     */
    protected array $notifications = [];

    /**
     * Consume a primitive's response and collect its notifications.
     *
     * @param iterable<int, JsonRpcResponse>|JsonRpcResponse $response
     */
    public function __construct(
        protected Primitive $primitive,
        iterable|JsonRpcResponse $response,
        protected ?Server $server = null,
        protected ?JsonRpcRequest $request = null,
    ) {
        try {
            foreach (is_iterable($response) ? $response : [$response] as $message) {
                $content = $message->toArray();

                if (isset($content['id']) || isset($content['error'])) {
                    $this->response = $message;
                } else {
                    $this->notifications[] = $message;
                }
            }
        } catch (JsonRpcException $exception) {
            // Lazy prompt and resource failures surface after earlier notifications.
            $this->response = $exception->toJsonRpcResponse();
        }
    }

    /**
     * Assert that the response requires additional client input.
     */
    public function assertInputRequired(): static
    {
        Assert::assertSame(
            'input_required',
            $this->result()['resultType'] ?? null,
            'The response does not require additional input.',
        );

        return $this;
    }

    /**
     * Assert that the response is a JSON-RPC error with the given code and optional data.
     *
     * @param null|array<string, mixed> $data
     */
    public function assertErrorCode(int $code, ?array $data = null): static
    {
        $error = $this->response->toArray()['error'] ?? null;

        Assert::assertIsArray($error, 'The response is not a JSON-RPC error.');
        Assert::assertSame($code, $error['code'] ?? null, 'The response does not carry the expected error code.');

        if (! is_null($data)) {
            Assert::assertSame(
                $this->toJsonRepresentation($data),
                $this->toJsonRepresentation($error['data'] ?? null),
                'The response does not carry the expected error data.',
            );
        }

        return $this;
    }

    /**
     * Assert that the response contains an elicitation request with the given message.
     */
    public function assertElicits(string $message): static
    {
        Assert::assertTrue(
            collect($this->inputRequests())->contains(
                fn (array $request): bool => ($request['method'] ?? null) === 'elicitation/create'
                    && ($request['params']['message'] ?? null) === $message,
            ),
            "The response does not elicit [{$message}].",
        );

        return $this;
    }

    /**
     * Get the decoded JSON-RPC result payload.
     *
     * @return array<string, mixed>
     */
    protected function result(): array
    {
        return $this->response->toArray()['result'] ?? [];
    }

    /**
     * Get the pending input requests from the response result.
     *
     * @return array<array-key, array<string, mixed>>
     */
    protected function inputRequests(): array
    {
        $inputRequests = $this->result()['inputRequests'] ?? [];

        return is_array($inputRequests) || is_object($inputRequests) ? (array) $inputRequests : [];
    }

    /**
     * Reply to a pending elicitation with a decline action.
     */
    public function decline(int|string|null $key = null): static
    {
        return $this->respond(null, ElicitationAction::Decline, $key);
    }

    /**
     * Reply to a pending elicitation with a cancel action.
     */
    public function cancel(int|string|null $key = null): static
    {
        return $this->respond(null, ElicitationAction::Cancel, $key);
    }

    /**
     * Reply to a pending elicitation request.
     */
    public function respond(mixed $content, ElicitationAction|string $action = ElicitationAction::Accept, int|string|null $key = null): static
    {
        $inputResponse = ['action' => $action instanceof ElicitationAction ? $action->value : $action];

        if ($content !== null) {
            $inputResponse['content'] = $content;
        }

        return $this->respondWith($inputResponse, $key);
    }

    /**
     * Reply to a pending input request and execute the continuation round.
     *
     * @param array<string, mixed> $inputResponse
     */
    public function respondWith(array $inputResponse, int|string|null $key = null): static
    {
        if (! $this->server instanceof Server || ! $this->request instanceof JsonRpcRequest) {
            throw new RuntimeException('This response cannot be retried.');
        }

        $inputRequests = $this->inputRequests();
        $key ??= array_key_first($inputRequests);

        if ($key === null) {
            throw new RuntimeException('The response does not contain an input request.');
        }

        if (! array_key_exists($key, $inputRequests)) {
            throw new RuntimeException("The response does not contain an input request for [{$key}].");
        }

        $requestState = $this->result()['requestState'] ?? null;

        $request = clone $this->request;
        $inputResponses = $this->request->params['inputResponses'] ?? [];
        $merged = is_array($inputResponses) || $inputResponses instanceof stdClass ? (array) $inputResponses : [];
        $merged[$key] = $inputResponse;
        $request->params['inputResponses'] = (object) $merged;

        if (is_string($requestState)) {
            $request->params['requestState'] = $requestState;
        }

        return new static($this->primitive, static::execute($this->server, $request), $this->server, $request);
    }

    /**
     * Execute a request against a server and capture protocol errors.
     *
     * @internal
     *
     * @return iterable<int, JsonRpcResponse>|JsonRpcResponse
     */
    public static function execute(Server $server, JsonRpcRequest $request): iterable|JsonRpcResponse
    {
        try {
            return (fn (): iterable|JsonRpcResponse => $this->runMethodHandle($request, $this->createContext()))->call($server);
        } catch (JsonRpcException $jsonRpcException) {
            return $jsonRpcException->toJsonRpcResponse();
        }
    }

    /**
     * Assert that the response contains the given text.
     *
     * @param array<string>|string $text
     */
    public function assertSee(array|string $text): static
    {
        return $this->assertText($text, present: true);
    }

    /**
     * Assert that the response does not contain the given text.
     *
     * @param array<string>|string $text
     */
    public function assertDontSee(array|string $text): static
    {
        return $this->assertText($text, present: false);
    }

    /** @param array<string>|string $text */
    private function assertText(array|string $text, bool $present): static
    {
        if ($text === []) {
            Assert::fail('Provide at least one text segment.');
        }

        $messages = array_key_exists('error', $this->response->content) ? $this->errors() : $this->content();
        foreach (is_array($text) ? $text : [$text] as $segment) {
            if ($segment === '') {
                Assert::fail('Provide a nonempty text segment.');
            }

            $found = array_any($messages, static fn (string $message): bool => str_contains($message, $segment));
            if ($present) {
                Assert::assertTrue($found, "The expected text [{$segment}] was not found in the response content.");
            } else {
                Assert::assertFalse($found, "The unexpected text [{$segment}] was found in the response content.");
            }
        }

        return $this;
    }

    /**
     * Assert that the response contains the given structured content.
     *
     * @param array<string, mixed>|Closure(AssertableJson): mixed $structuredContent
     */
    public function assertStructuredContent(Closure|array $structuredContent): static
    {
        $actual = $this->structuredContent();

        if ($structuredContent instanceof Closure) {
            Assert::assertNotNull($actual, 'The response does not contain any structured content.');

            $assertableJson = AssertableJson::fromArray($actual);

            $structuredContent($assertableJson);

            $assertableJson->interacted();

            return $this;
        }

        Assert::assertSame(
            $this->toJsonRepresentation($structuredContent),
            $actual,
            'The expected structured content does not match the actual structured content.'
        );

        return $this;
    }

    /**
     * Assert that the structured content has the expected count of items at the given key.
     */
    public function assertStructuredContentCount(int $count, ?string $key = null): static
    {
        $actual = $this->structuredContent();

        Assert::assertNotNull($actual, 'The response does not contain any structured content.');

        Assert::assertCount($count, data_get($actual, $key), "The expected structured content count [{$count}] does not match the actual count.");

        return $this;
    }

    /**
     * Assert that the expected value and type exists at the given path in the structured content.
     *
     * @param (Closure(mixed): bool)|mixed $expect
     */
    public function assertStructuredContentPath(string $path, mixed $expect): static
    {
        $actual = $this->structuredContent();

        Assert::assertNotNull($actual, 'The response does not contain any structured content.');

        $value = data_get($actual, $path);

        if ($expect instanceof Closure) {
            Assert::assertTrue($expect($value), "The structured content at [{$path}] does not pass the given truth test.");

            return $this;
        }

        Assert::assertSame(
            enum_value($expect),
            $value,
            "The expected structured content at [{$path}] does not match the actual value."
        );

        return $this;
    }

    /**
     * Assert that the expected values and types exist at the given paths in the structured content.
     *
     * @param array<string, mixed> $paths
     */
    public function assertStructuredContentPaths(array $paths): static
    {
        Assert::assertNotEmpty($paths, 'Provide at least one structured content path.');

        foreach ($paths as $path => $expected) {
            $this->assertStructuredContentPath($path, $expected);
        }

        return $this;
    }

    /**
     * Assert that the given path in the structured content contains all of the expected values without looking at the order.
     *
     * @param array<array-key, mixed> $expect
     */
    public function assertStructuredContentPathCanonicalizing(string $path, array $expect): static
    {
        $this->assertableStructuredContent()->assertPathCanonicalizing($path, $expect);

        return $this;
    }

    /**
     * Assert that the given paths in the structured content contain all of the expected values without looking at the order.
     *
     * @param array<string, array<array-key, mixed>> $paths
     */
    public function assertStructuredContentPathsCanonicalizing(array $paths): static
    {
        Assert::assertNotEmpty($paths, 'Provide at least one structured content path.');

        foreach ($paths as $path => $expected) {
            $this->assertStructuredContentPathCanonicalizing($path, $expected);
        }

        return $this;
    }

    /**
     * Assert that the structured content is exactly the given JSON.
     *
     * @param array<array-key, mixed> $data
     */
    public function assertExactStructuredContent(array $data): static
    {
        $this->assertableStructuredContent()->assertExact($data);

        return $this;
    }

    /**
     * Assert that the structured content has the similar JSON as given.
     *
     * @param array<array-key, mixed> $data
     */
    public function assertSimilarStructuredContent(array $data): static
    {
        $this->assertableStructuredContent()->assertSimilar($data);

        return $this;
    }

    /**
     * Assert that the structured content contains the given JSON fragment.
     *
     * @param array<array-key, mixed> $data
     */
    public function assertStructuredContentFragment(array $data): static
    {
        $this->assertableStructuredContent()->assertFragment($data);

        return $this;
    }

    /**
     * Assert that the structured content contains the given JSON fragments.
     *
     * @param array<array-key, array<array-key, mixed>> $data
     */
    public function assertStructuredContentFragments(array $data): static
    {
        Assert::assertNotEmpty($data, 'Provide at least one structured content fragment.');

        foreach ($data as $fragment) {
            $this->assertStructuredContentFragment($fragment);
        }

        return $this;
    }

    /**
     * Assert that the structured content does not contain the given JSON fragment.
     *
     * @param array<array-key, mixed> $data
     */
    public function assertStructuredContentMissing(array $data, bool $exact = false): static
    {
        $this->assertableStructuredContent()->assertMissing($data, $exact);

        return $this;
    }

    /**
     * Assert that the structured content does not contain the exact JSON fragment.
     *
     * @param array<array-key, mixed> $data
     */
    public function assertStructuredContentMissingExact(array $data): static
    {
        $this->assertableStructuredContent()->assertMissingExact($data);

        return $this;
    }

    /**
     * Assert that the structured content does not contain the given path.
     */
    public function assertStructuredContentMissingPath(string $path): static
    {
        $this->assertableStructuredContent()->assertMissingPath($path);

        return $this;
    }

    /**
     * Assert that the structured content does not contain the given paths.
     *
     * @param array<int, string> $paths
     */
    public function assertStructuredContentMissingPaths(array $paths): static
    {
        Assert::assertNotEmpty($paths, 'Provide at least one structured content path.');

        foreach ($paths as $path) {
            $this->assertStructuredContentMissingPath($path);
        }

        return $this;
    }

    /**
     * Assert that the structured content has a given JSON structure.
     *
     * @param null|array<array-key, mixed> $structure
     * @param null|array<array-key, mixed> $responseData
     */
    public function assertStructuredContentStructure(?array $structure = null, ?array $responseData = null): static
    {
        $this->assertableStructuredContent()->assertStructure($structure, $responseData);

        return $this;
    }

    /**
     * Assert that the structured content has the exact JSON structure.
     *
     * @param null|array<array-key, mixed> $structure
     * @param null|array<array-key, mixed> $responseData
     */
    public function assertExactStructuredContentStructure(?array $structure = null, ?array $responseData = null): static
    {
        $this->assertableStructuredContent()->assertStructure($structure, $responseData, true);

        return $this;
    }

    /**
     * Assert that the given key in the structured content is a JSON array.
     */
    public function assertStructuredContentIsArray(?string $key = null): static
    {
        // Associative decoding turns {} and {"0": ...} into PHP lists, so check the JSON's own types.
        $data = $this->assertableStructuredContent()->object($key);

        Assert::assertTrue(is_array($data), 'The structured content is not an array.');

        return $this;
    }

    /**
     * Assert that the given key in the structured content is a JSON object.
     */
    public function assertStructuredContentIsObject(?string $key = null): static
    {
        // Associative decoding turns {} and {"0": ...} into PHP lists, so check the JSON's own types.
        $data = $this->assertableStructuredContent()->object($key);

        Assert::assertTrue($data instanceof stdClass, 'The structured content is not an object.');

        return $this;
    }

    /**
     * Assert the number of notifications received.
     */
    public function assertNotificationCount(int $count): static
    {
        Assert::assertCount($count, $this->notifications, "The expected number of notifications [{$count}] does not match the actual count.");

        return $this;
    }

    /**
     * Assert that the given notification was received.
     *
     * @param null|array<string, mixed> $params
     */
    public function assertSentNotification(string $method, ?array $params = null): static
    {
        foreach ($this->notifications as $notification) {
            $content = $notification->toArray();

            if ($content['method'] === $method && (is_array($params) === false || $this->toJsonRepresentation($content['params']) === $this->toJsonRepresentation($params))) {
                Assert::assertTrue(true); // @phpstan-ignore staticMethod.alreadyNarrowedType (counts a passed assertion)

                return $this;
            }
        }

        Assert::fail("The expected notification [{$method}], but it was not found.");
    }

    /**
     * Assert that the given progress notification was received.
     */
    public function assertSentProgress(int|float $progress, int|float|null $total = null, ?string $message = null): static
    {
        $expected = Arr::whereNotNull(['progress' => $progress, 'total' => $total, 'message' => $message]);
        ksort($expected);

        foreach ($this->notifications as $notification) {
            $content = $notification->toArray();

            if ($content['method'] !== 'notifications/progress') {
                continue;
            }

            // Ignore transport-attached progress tokens, notification metadata, and JSON key order.
            $actual = Arr::except($content['params'], ['progressToken', '_meta']);
            ksort($actual);

            if ($actual === $expected) {
                Assert::assertTrue(true); // @phpstan-ignore staticMethod.alreadyNarrowedType (counts a passed assertion)

                return $this;
            }
        }

        Assert::fail("The expected progress [{$progress}] was not sent.");
    }

    /**
     * Assert the primitive's name.
     */
    public function assertName(string $name): static
    {
        Assert::assertEquals(
            $name,
            $this->primitive->name(),
            "The expected name [{$name}] does not match the actual name [{$this->primitive->name()}].",
        );

        return $this;
    }

    /**
     * Assert the primitive's title.
     */
    public function assertTitle(string $title): static
    {
        Assert::assertEquals(
            $title,
            $this->primitive->title(),
            "The expected title [{$title}] does not match the actual title [{$this->primitive->title()}].",
        );

        return $this;
    }

    /**
     * Assert the primitive's description.
     */
    public function assertDescription(string $description): static
    {
        Assert::assertEquals(
            $description,
            $this->primitive->description(),
            "The expected description [{$description}] does not match the actual description [{$this->primitive->description()}].",
        );

        return $this;
    }

    /**
     * Assert that the response has no errors.
     */
    public function assertOk(): static
    {
        return $this->assertHasNoErrors();
    }

    /**
     * Assert that the primitive is not registered.
     */
    public function assertNotRegistered(): static
    {
        $requestedUri = $this->request?->get('uri');

        [$primitiveType, $primitiveIdentifier] = match (true) {
            $this->primitive instanceof Tool => ['tool', $this->primitive->name()],
            $this->primitive instanceof Prompt => ['prompt', $this->primitive->name()],
            $this->primitive instanceof Resource => ['resource', is_string($requestedUri) ? $requestedUri : $this->primitive->uri()],
            default => throw new RuntimeException('This primitive type is not supported.'),
        };

        Assert::assertTrue(
            count(array_filter($this->errors(), fn (string $error): bool => str_contains($error, ucfirst($primitiveType) . ' [' . $primitiveIdentifier . '] not found.'))) > 0,
            'The ' . $primitiveType . ' [' . $this->primitive::class . '] is registered.',
        );

        return $this;
    }

    /**
     * Assert that the response has no errors.
     */
    public function assertHasNoErrors(): static
    {
        Assert::assertSame([], $this->errors(), 'The response has errors.');

        return $this;
    }

    /**
     * Assert that the response contains errors matching the given messages.
     *
     * @param array<string> $messages
     */
    public function assertHasErrors(array $messages = []): static
    {
        $errors = $this->errors();

        Assert::assertNotEmpty($errors, 'The response has no errors.');

        foreach ($messages as $message) {
            if ($message === '') {
                Assert::fail('Provide a nonempty error substring or omit messages to check for any error.');
            }

            foreach ($errors as $error) {
                if (str_contains($error, $message)) {
                    continue 2;
                }
            }

            Assert::fail("The expected error message [{$message}] was not found in the response.");
        }

        return $this;
    }

    /**
     * Assert that the current user is authenticated.
     */
    public function assertAuthenticated(?string $guard = null): static
    {
        Assert::assertTrue($this->isAuthenticated($guard), 'The user is not authenticated');

        return $this;
    }

    /**
     * Assert that the current user is a guest.
     */
    public function assertGuest(?string $guard = null): static
    {
        Assert::assertFalse($this->isAuthenticated($guard), 'The user is authenticated');

        return $this;
    }

    /**
     * Assert that the current user matches the given user.
     */
    public function assertAuthenticatedAs(Authenticatable $user, ?string $guard = null): static
    {
        $expected = Container::getInstance()->make('auth')->guard($guard)->user();

        Assert::assertNotNull($expected, 'The current user is not authenticated.');

        Assert::assertInstanceOf(
            $expected::class,
            $user,
            'The currently authenticated user is not who was expected'
        );

        Assert::assertSame(
            $expected->getAuthIdentifier(),
            $user->getAuthIdentifier(),
            'The currently authenticated user is not who was expected'
        );

        return $this;
    }

    /**
     * Determine whether the current user is authenticated.
     */
    protected function isAuthenticated(?string $guard = null): bool
    {
        return Container::getInstance()->make('auth')->guard($guard)->check();
    }

    /**
     * Assert that the response contains the expected completions.
     *
     * @param array<string> $expectedValues
     */
    public function assertHasCompletions(array $expectedValues): static
    {
        if ($expectedValues === []) {
            Assert::fail('Provide at least one expected completion or use assertCompletionValues([]) for none.');
        }

        $actualValues = $this->completionValues();

        foreach ($expectedValues as $expected) {
            Assert::assertContains(
                $expected,
                $actualValues,
                "Expected completion value [{$expected}] not found."
            );
        }

        return $this;
    }

    /**
     * Assert the complete set of completion values.
     *
     * @param array<int, string> $values
     */
    public function assertCompletionValues(array $values): static
    {
        Assert::assertEquals(
            $values,
            $this->completionValues(),
            'Completion values do not match expected values.'
        );

        return $this;
    }

    /**
     * Assert the number of completion values.
     */
    public function assertCompletionCount(int $count): static
    {
        $values = $this->completionValues();

        Assert::assertCount(
            $count,
            $values,
            "Expected {$count} completions, but got " . count($values)
        );

        return $this;
    }

    /**
     * Dump the response and end execution.
     */
    public function dd(): void
    {
        dd($this->response->toArray());
    }

    /**
     * Dump the response.
     */
    public function dump(): static
    {
        dump($this->response->toArray());

        return $this;
    }

    /**
     * Dump the response errors and end execution.
     */
    public function ddErrors(): void
    {
        dd($this->errors());
    }

    /**
     * Get the primitive's textual response content.
     *
     * @return array<int, string>
     */
    protected function content(): array
    {
        return (match (true) {
            $this->primitive instanceof Tool => collect($this->response->toArray()['result']['content'] ?? [])
                ->map(fn (array $message): string => $message['text'] ?? $message['data'] ?? $message['resource']['text'] ?? $message['resource']['blob'] ?? ''),
            $this->primitive instanceof Prompt => collect($this->response->toArray()['result']['messages'] ?? [])
                ->map(fn (array $message): array => $message['content'])
                ->map(fn (array $content): string => $content['text'] ?? $content['data'] ?? $content['resource']['text'] ?? $content['resource']['blob'] ?? ''),
            $this->primitive instanceof Resource => collect($this->response->toArray()['result']['contents'] ?? [])
                ->map(fn (array $item): string => $item['text'] ?? $item['blob'] ?? ''),
            default => throw new RuntimeException('This primitive type is not supported.'),
        })->filter(fn (string $message): bool => $message !== '')->values()->all();
    }

    /**
     * Get the response's error messages.
     *
     * @return array<int, string>
     */
    protected function errors(): array
    {
        $response = $this->response->toArray();

        if (data_get($response, 'result.isError', false)) {
            return $this->content() ?: [''];
        }

        if (array_key_exists('error', $response)) {
            return [$response['error']['message']];
        }

        return [];
    }

    /**
     * Get the response's completion values.
     *
     * @return array<int, string>
     */
    protected function completionValues(): array
    {
        $response = $this->response->toArray();

        Assert::assertNotNull(
            $response['result']['completion'] ?? null,
            'No completion data found in response.'
        );

        return $response['result']['completion']['values'] ?? [];
    }

    /**
     * Get the response's structured content.
     *
     * @return null|array<string, mixed>
     */
    protected function structuredContent(): ?array
    {
        $structuredContent = $this->response->toArray()['result']['structuredContent'] ?? null;

        if (! is_array($structuredContent) && ! $structuredContent instanceof stdClass) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        $decoded = $this->toJsonRepresentation($structuredContent);

        return $decoded;
    }

    /**
     * Get the response's structured content for JSON assertions.
     */
    protected function assertableStructuredContent(): AssertableJsonString
    {
        $structuredContent = $this->response->toArray()['result']['structuredContent'] ?? null;

        Assert::assertTrue(
            is_array($structuredContent) || $structuredContent instanceof stdClass,
            'The response does not contain any structured content.'
        );

        // Pass encoded JSON so object() can still tell empty and numeric-key objects from arrays.
        return new AssertableJsonString(Json::encode($structuredContent));
    }

    /**
     * Normalize a value through its JSON representation.
     */
    protected function toJsonRepresentation(mixed $value): mixed
    {
        return json_decode(
            json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );
    }
}
