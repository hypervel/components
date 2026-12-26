<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Rendering;

use Hypervel\Support\Str;
use RuntimeException;

use function html_entity_decode;
use function preg_last_error_msg;
use function preg_replace;
use function preg_replace_callback;
use function str_replace;
use function strtolower;
use function trim;

class Description
{
    public const int MAX_LENGTH = 2000;

    private const string FORMATTING = '~(?<!`)(`++)(?s:.*?)\1(?!`)|</?(br|p|a|b|i|em|strong|code|pre|ul|ol|li|dl|dt|dd|h[1-6]|span|div|table|thead|tbody|tr|td|th|blockquote|q|var)\b[^>]*>~i';

    /**
     * Keep provider prose readable and bounded before the printer escapes PHPDoc syntax.
     */
    public static function normalize(?string $description): ?string
    {
        if ($description === null) {
            return null;
        }

        $description = str_replace(["\r\n", "\r"], "\n", $description);
        $description = preg_replace_callback(self::FORMATTING, static fn (array $match): string => isset($match[2])
            ? match (strtolower($match[2])) {
                'br', 'pre', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'div', 'table', 'thead', 'tbody', 'tr', 'blockquote',
                'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => "\n",
                'p' => "\n\n",
                'td', 'th' => ' ',
                default => '',
            }
            : $match[0], $description) ?? throw new RuntimeException(preg_last_error_msg());
        $description = trim(html_entity_decode($description, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $description = preg_replace('/\n(?:[ \t]*\n){2,}/', "\n\n", $description) ?? throw new RuntimeException(preg_last_error_msg());

        // An unmatched double quote can make PHPDoc lexers consume subsequent tags.
        return $description === '' ? null : str_replace('"', '&quot;', Str::limit($description, self::MAX_LENGTH));
    }
}
