<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Support;

use function extension_loaded;
use function filter_var;
use function ini_get;

final readonly class PhpRuntime
{
    /**
     * @param int $assertions the `zend.assertions` mode
     * @param int $opcacheFileUpdateProtection seconds a file must predate the process to be cached
     */
    public function __construct(
        public string $version,
        public int $assertions,
        public bool $opcacheLoaded,
        public bool $opcacheEnabled,
        public bool $opcacheEnabledForCli,
        public bool $opcacheValidatesTimestamps,
        public int $opcacheFileUpdateProtection,
    ) {
    }

    /**
     * Read the running PHP process.
     */
    public static function current(): self
    {
        return new self(
            version: PHP_VERSION,
            assertions: (int) ini_get('zend.assertions'),
            opcacheLoaded: extension_loaded('Zend OPcache'),
            opcacheEnabled: filter_var(ini_get('opcache.enable'), FILTER_VALIDATE_BOOL),
            opcacheEnabledForCli: filter_var(ini_get('opcache.enable_cli'), FILTER_VALIDATE_BOOL),
            opcacheValidatesTimestamps: filter_var(ini_get('opcache.validate_timestamps'), FILTER_VALIDATE_BOOL),
            opcacheFileUpdateProtection: (int) ini_get('opcache.file_update_protection'),
        );
    }
}
