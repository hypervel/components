<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Rendering;

use Nette\PhpGenerator\PsrPrinter;

use function str_starts_with;
use function strpos;
use function substr_replace;

class PhpPrinter extends PsrPrinter
{
    /**
     * Separate documentation from tags without mutating customized declarations.
     */
    protected function printDocComment(mixed $commentable): string
    {
        $original = (string) $commentable->getComment();
        $comment = $original;
        $tags = strpos($comment, "\n@");

        if ($tags !== false && $tags > 0 && $comment[$tags - 1] !== "\n" && ! str_starts_with($comment, '@')) {
            $comment = substr_replace($comment, "\n", $tags, 0);
        }

        if ($comment !== $original) {
            $commentable = clone $commentable;
            $commentable->setComment($comment);
        }

        return parent::printDocComment($commentable);
    }
}
