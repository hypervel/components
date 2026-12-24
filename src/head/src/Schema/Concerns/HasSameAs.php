<?php

declare(strict_types=1);

namespace Hypervel\Head\Schema\Concerns;

use function count;

trait HasSameAs
{
    /**
     * Set the pages that identify the same entity.
     *
     * @param array<array-key, string>|string ...$urls Authoritative pages for the same entity, such as a social profile or a Wikipedia entry.
     */
    public function sameAs(string|array ...$urls): static
    {
        $pages = [];

        foreach ($urls as $url) {
            foreach ((array) $url as $page) {
                $pages[] = $page;
            }
        }

        if ($pages === []) {
            return $this;
        }

        return $this->set('sameAs', count($pages) === 1 ? $pages[0] : $pages);
    }
}
