<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi;

use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\UriInterface;

use function rawurlencode;
use function str_replace;
use function strtr;

readonly class SourceAddress
{
    /**
     * Identify a current position in a patched, canonically located document.
     */
    public function __construct(
        public string $file,
        public string $pointer = '',
    ) {
    }

    /**
     * Address a child using its current property name or array index.
     */
    public function child(int|string $key): self
    {
        return new self($this->file, $this->pointer . '/' . strtr((string) $key, ['~' => '~0', '/' => '~1']));
    }

    /**
     * Represent the local address without interpreting filename URI characters.
     */
    public function uri(): UriInterface
    {
        return (new Uri('file://' . str_replace('%2F', '/', rawurlencode($this->file))))
            ->withFragment(rawurlencode($this->pointer));
    }

    /**
     * Return an unambiguous key for operation-owned graph maps.
     */
    public function key(): string
    {
        return $this->file . "\0" . $this->pointer;
    }
}
