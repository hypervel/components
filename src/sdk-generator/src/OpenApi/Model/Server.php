<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\OpenApi\Model;

use Hypervel\SdkGenerator\OpenApi\SourceTarget;
use Psr\Http\Message\UriInterface;

use function rtrim;

readonly class Server
{
    /**
     * Retain the declared template and either a complete URL or a runtime root.
     *
     * @param array<array-key, ServerVariable> $variables
     */
    public function __construct(
        public string $url,
        public ?UriInterface $uri,
        public ?string $rootPath,
        public array $variables,
        public ?string $description,
        public SourceTarget $rawSource,
    ) {
    }

    /**
     * Determine whether the selected server can supply a connector default.
     */
    public function isAbsolute(): bool
    {
        return $this->uri !== null;
    }

    /**
     * Compare source roots using the path joining applied to API requests.
     */
    public function sharesRootWith(self $other): bool
    {
        if ($this->uri !== null && $other->uri !== null) {
            return (string) $this->uri->withPath(rtrim($this->uri->getPath(), '/'))
                === (string) $other->uri->withPath(rtrim($other->uri->getPath(), '/'));
        }

        return $this->rootPath !== null && $other->rootPath !== null
            && rtrim($this->rootPath, '/') === rtrim($other->rootPath, '/');
    }
}
