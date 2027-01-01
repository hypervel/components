<?php

declare(strict_types=1);

namespace Hypervel\Passkeys;

use Hypervel\Database\Eloquent\Model;
use Hypervel\Database\Eloquent\Relations\MorphTo;
use Override;

/**
 * Eager loads must use the owner's connection just like Passkey::user().
 *
 * @internal
 * @template TOwner of Model
 * @template TPasskey of Model
 * @extends MorphTo<TOwner, TPasskey>
 */
final class PasskeyOwner extends MorphTo
{
    #[Override]
    public function createModelByType(int|string $type): Model
    {
        $class = Model::getActualClassNameForMorph($type);

        // @phpstan-ignore return.type (the morph map resolves the owner type at runtime)
        return new $class;
    }
}
