<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use InvalidArgumentException;

use function ctype_xdigit;
use function hash;
use function hash_algos;
use function in_array;
use function preg_match;
use function str_replace;
use function strlen;
use function strtolower;
use function trim;

final readonly class TenantArchiveFile
{
    public ?string $checksum;

    /**
     * Describe one file relative to the source disk.
     */
    public function __construct(
        public string $name,
        public string $disk,
        public string $path,
        public ?int $size = null,
        ?string $checksum = null,
        public string $checksumAlgorithm = 'xxh128',
    ) {
        if (trim($name) === '' || trim($disk) === '' || trim($path) === ''
            || preg_match('~^(?:/|[a-z]:|[a-z][a-z0-9+.-]*://)|(?:^|/)\.\.(?:/|$)|[\x00-\x1f]~i', str_replace('\\', '/', $path))) {
            throw new InvalidArgumentException('A tenant archive file needs a name, disk and relative path.');
        }

        if ($size !== null && $size < 0) {
            throw new InvalidArgumentException('A tenant archive file size cannot be negative.');
        }

        if (! in_array($checksumAlgorithm, hash_algos(), true)) {
            throw new InvalidArgumentException('Unsupported tenant archive file checksum algorithm.');
        }

        if ($checksum !== null && (strlen($checksum) !== strlen(hash($checksumAlgorithm, '')) || ! ctype_xdigit($checksum))) {
            throw new InvalidArgumentException('Invalid tenant archive file checksum.');
        }

        $this->checksum = $checksum === null ? null : strtolower($checksum);
    }
}
