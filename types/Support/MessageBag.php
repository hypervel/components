<?php

declare(strict_types=1);

use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Contracts\Support\Jsonable;
use Hypervel\Contracts\Support\MessageBag as MessageBagContract;
use Hypervel\Contracts\Support\MessageProvider;
use Hypervel\Support\MessageBag;
use JsonSerializable;
use Stringable;

use function PHPStan\Testing\assertType;

/**
 * Check MessageBag contract inheritance and return types.
 */
function assertMessageBagContractTypes(MessageBagContract $bag, MessageBagContract $other): void
{
    assertType('list<(int|string)>', $bag->keys());
    assertType('Hypervel\Contracts\Support\MessageBag', $bag->addIf(true, 'email', 'Required'));
    assertType('Hypervel\Contracts\Support\MessageBag', $bag->merge($other));
    assertType('bool', $bag->has());
    assertType('bool', $bag->hasAny());
    assertType('bool', $bag->missing());
    assertType('array<array<string>|string>', $bag->get('email'));
    assertType('list<string>', $bag->all());
    assertType('array<int, string>', $bag->unique());
    assertType('array<array<string>>', $bag->messages());
    assertType('array<array<string>>', $bag->getMessages());
    assertType('array<array<string>>', $bag->toArray());
    assertType('array<array<string>>', $bag->jsonSerialize());
    assertType('Hypervel\Contracts\Support\MessageBag', $bag->getMessageBag());
    assertType('bool', $bag->any());
    assertType('string', $bag->toPrettyJson());

    $acceptArrayable = static fn (Arrayable $value) => $value->toArray();
    $acceptJsonable = static fn (Jsonable $value): string => $value->toJson();
    $acceptJsonSerializable = static fn (JsonSerializable $value): mixed => $value->jsonSerialize();
    $acceptMessageProvider = static fn (MessageProvider $value): MessageBagContract => $value->getMessageBag();
    $acceptStringable = static fn (Stringable $value): string => (string) $value;

    assertType('array<mixed>', $acceptArrayable($bag));
    assertType('string', $acceptJsonable($bag));
    assertType('mixed', $acceptJsonSerializable($bag));
    assertType('Hypervel\Contracts\Support\MessageBag', $acceptMessageProvider($bag));
    assertType('string', $acceptStringable($bag));
}

$concreteBag = new MessageBag(['email' => ['Required']]);
assertType('list<(int|string)>', $concreteBag->keys());
assertType('list<string>', $concreteBag->all());
assertType('array<int, string>', $concreteBag->unique());
assertType('array<array<string>>', $concreteBag->messages());
assertType('array<array<string>>', $concreteBag->toArray());
assertType('array<array<string>>', $concreteBag->jsonSerialize());
