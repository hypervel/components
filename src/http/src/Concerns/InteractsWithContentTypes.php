<?php

declare(strict_types=1);

namespace Hypervel\Http\Concerns;

use Hypervel\Support\Str;

use function count;
use function explode;
use function in_array;
use function is_null;
use function preg_match;
use function preg_quote;
use function str_starts_with;
use function stripos;
use function strpos;
use function strtok;
use function strtolower;
use function substr;
use function trim;

trait InteractsWithContentTypes
{
    /**
     * Determine if the request is sending JSON.
     */
    public function isJson(): bool
    {
        // Every input read asks this, so the header is read from its bag and searched without Str::contains(),
        // which lowercases the header and both needles on each call. The needles are ASCII, so the result is the same.
        $contentType = $this->headers->get('CONTENT_TYPE');

        return $contentType !== null
            && (stripos($contentType, '/json') !== false || stripos($contentType, '+json') !== false);
    }

    /**
     * Determine if the current request probably expects a JSON response.
     */
    public function expectsJson(): bool
    {
        return ($this->ajax() && ! $this->pjax() && $this->acceptsAnyContentType()) || $this->wantsJson();
    }

    /**
     * Determine if the current request is asking for JSON.
     */
    public function wantsJson(): bool
    {
        $acceptable = $this->getAcceptableContentTypes();

        return isset($acceptable[0]) && Str::contains(strtolower($acceptable[0]), ['/json', '+json']);
    }

    /**
     * Determine if the current request is asking for Markdown.
     */
    public function wantsMarkdown(): bool
    {
        $acceptable = $this->getAcceptableContentTypes();

        return isset($acceptable[0]) && str_starts_with(strtolower($acceptable[0]), 'text/markdown');
    }

    /**
     * Determine whether the current requests accepts a given content type.
     *
     * @param array<int, string>|string $contentTypes
     */
    public function accepts(string|array $contentTypes): bool
    {
        $accepts = $this->getAcceptableContentTypes();

        if (count($accepts) === 0) {
            return true;
        }

        $types = (array) $contentTypes;

        foreach ($accepts as $accept) {
            if ($accept && $pos = strpos($accept, ';')) {
                $accept = trim(substr($accept, 0, $pos));
            }

            if ($accept === '*/*' || $accept === '*') {
                return true;
            }

            foreach ($types as $type) {
                $accept = strtolower($accept);

                $type = strtolower($type);

                if (static::matchesType($accept, $type) || $accept === strtok($type, '/') . '/*') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Return the most suitable content type from the given array based on content negotiation.
     *
     * @param list<string>|string $contentTypes
     */
    public function prefers(string|array $contentTypes): ?string
    {
        $accepts = $this->getAcceptableContentTypes();

        $contentTypes = (array) $contentTypes;

        foreach ($accepts as $accept) {
            if ($accept && $pos = strpos($accept, ';')) {
                $accept = trim(substr($accept, 0, $pos));
            }

            if (in_array($accept, ['*/*', '*'])) {
                return $contentTypes[0];
            }

            foreach ($contentTypes as $contentType) {
                $type = $contentType;

                if (! is_null($mimeType = $this->getMimeType($contentType))) {
                    $type = $mimeType;
                }

                $accept = strtolower($accept);

                $type = strtolower($type);

                if (static::matchesType($type, $accept) || $accept === strtok($type, '/') . '/*') {
                    return $contentType;
                }
            }
        }

        return null;
    }

    /**
     * Determine if the current request accepts any content type.
     */
    public function acceptsAnyContentType(): bool
    {
        $acceptable = $this->getAcceptableContentTypes();

        return count($acceptable) === 0 || (
            isset($acceptable[0]) && ($acceptable[0] === '*/*' || $acceptable[0] === '*')
        );
    }

    /**
     * Determine whether a request accepts JSON.
     */
    public function acceptsJson(): bool
    {
        return $this->accepts('application/json');
    }

    /**
     * Determine whether a request accepts Markdown.
     */
    public function acceptsMarkdown(): bool
    {
        return $this->accepts('text/markdown');
    }

    /**
     * Determine whether a request accepts HTML.
     */
    public function acceptsHtml(): bool
    {
        return $this->accepts('text/html');
    }

    /**
     * Determine if the given content types match.
     */
    public static function matchesType(string $actual, string $type): bool
    {
        if ($actual === $type) {
            return true;
        }

        $split = explode('/', $actual);

        return isset($split[1]) && preg_match('#' . preg_quote($split[0], '#') . '/.+\+' . preg_quote($split[1], '#') . '#', $type);
    }

    /**
     * Get the data format expected in the response.
     */
    public function format(string $default = 'html'): string
    {
        foreach ($this->getAcceptableContentTypes() as $type) {
            if ($format = $this->getFormat($type)) {
                return $format;
            }
        }

        return $default;
    }
}
