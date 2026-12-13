<?php

declare(strict_types=1);

namespace Hypervel\View\Concerns;

use Hypervel\Context\CoroutineContext;

use function ob_get_clean;
use function ob_start;
use function trim;

trait ManagesTranslations
{
    /**
     * Context key for translation replacements.
     */
    protected const string TRANSLATION_REPLACEMENTS_CONTEXT_KEY = '__view.translation_replacements';

    /**
     * Start a translation block.
     *
     * @param array<array-key, mixed> $replacements
     */
    public function startTranslation(array $replacements = []): void
    {
        ob_start();

        CoroutineContext::set(static::TRANSLATION_REPLACEMENTS_CONTEXT_KEY, $replacements);
    }

    /**
     * Render the current translation.
     */
    public function renderTranslation(): string
    {
        return $this->container->make('translator')->get(
            trim(ob_get_clean()),
            CoroutineContext::get(static::TRANSLATION_REPLACEMENTS_CONTEXT_KEY, [])
        );
    }
}
