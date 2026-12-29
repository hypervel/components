<?php

declare(strict_types=1);

namespace LocalHelpers;

function optional(): void {}

optional();
\optional(null);

namespace HelperConsumer;

use function LocalHelpers\optional as custom;
use function throw_if as reject;

custom();
optional(null);
object_get(new \stdClass, 'name');
reject(true);
throw_unless(false);
sleep(1);
