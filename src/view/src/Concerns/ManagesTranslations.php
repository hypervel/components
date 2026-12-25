<?php

declare(strict_types=1);

namespace Hypervel\View\Concerns;

use Hypervel\View\RenderState;

use function array_pop;
use function ob_get_clean;
use function ob_start;
use function trim;

trait ManagesTranslations
{
    /**
     * Start a translation block.
     *
     * @param array<array-key, mixed> $replacements
     */
    public function startTranslation(array $replacements = []): void
    {
        if (ob_start()) {
            RenderState::current()->translationReplacements[] = $replacements;
        }
    }

    /**
     * Render the current translation.
     */
    public function renderTranslation(): string
    {
        $replacements = array_pop(RenderState::current()->translationReplacements);

        // @phpstan-ignore argument.type (the buffer opened when the translation started is still active)
        return $this->container->make('translator')->get(trim(ob_get_clean()), $replacements ?? []);
    }
}
