<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Rendering;

use Nette\PhpGenerator\Method;
use Nette\PhpGenerator\Parameter;
use RuntimeException;

use function array_flip;
use function array_keys;
use function array_values;
use function preg_last_error_msg;
use function preg_match_all;
use function preg_replace_callback;
use function rtrim;
use function strlen;
use function substr;
use function uasort;
use function uksort;

class MethodParameters
{
    /**
     * Keep required inputs first and their complete PHPDoc entries in the same order.
     */
    public static function sort(Method $method): void
    {
        $parameters = $method->getParameters();
        uasort($parameters, static fn (Parameter $left, Parameter $right): int => $left->hasDefaultValue() <=> $right->hasDefaultValue());
        $method->setParameters(array_values($parameters));

        $comment = $method->getComment();

        if ($comment === null) {
            return;
        }

        $pattern = '/^@param[^\n]*?\$(\w+)\b[^\n]*(?:\n(?!@\w)[^\n]*)*/m';
        preg_match_all($pattern, $comment, $matches, PREG_SET_ORDER);
        $comments = [];

        foreach ($matches as $match) {
            $comments[$match[1]] = rtrim($match[0], "\n");
        }

        $positions = array_flip(array_keys($parameters));
        uksort($comments, static fn (string $left, string $right): int => $positions[$left] <=> $positions[$right]);
        $ordered = array_values($comments);
        $position = 0;
        $method->setComment(preg_replace_callback($pattern, static function (array $match) use ($ordered, &$position): string {
            return $ordered[$position++] . substr($match[0], strlen(rtrim($match[0], "\n")));
        }, $comment) ?? throw new RuntimeException(preg_last_error_msg()));
    }
}
