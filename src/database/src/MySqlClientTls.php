<?php

declare(strict_types=1);

namespace Hypervel\Database;

use Pdo\Mysql;
use RuntimeException;
use SensitiveParameter;

use function array_filter;
use function getenv;
use function ini_get;
use function is_dir;
use function is_file;
use function openssl_get_cert_locations;
use function sprintf;
use function stripos;
use function strtoupper;

/** @internal */
final class MySqlClientTls
{
    // Distributions may install MariaDB tools under the MySQL command names.
    public static function isMariaDbClient(string $version): bool
    {
        return stripos($version, 'mariadb') !== false;
    }

    /**
     * Resolve PDO's TLS intent and PHP's certificate trust paths for the native client.
     *
     * @param array<string, mixed> $config
     * @return array{requested: bool, verify: bool, ca: ?string, cert: ?string, key: ?string, capath: ?string, cipher: ?string}
     */
    public static function options(#[SensitiveParameter] array $config): array
    {
        $options = $config['options'] ?? [];
        $ssl = [
            'ca' => isset($options[Mysql::ATTR_SSL_CA]) ? (string) $options[Mysql::ATTR_SSL_CA] : null,
            'cert' => isset($options[Mysql::ATTR_SSL_CERT]) ? (string) $options[Mysql::ATTR_SSL_CERT] : null,
            'key' => isset($options[Mysql::ATTR_SSL_KEY]) ? (string) $options[Mysql::ATTR_SSL_KEY] : null,
            'capath' => isset($options[Mysql::ATTR_SSL_CAPATH]) ? (string) $options[Mysql::ATTR_SSL_CAPATH] : null,
            'cipher' => isset($options[Mysql::ATTR_SSL_CIPHER]) ? (string) $options[Mysql::ATTR_SSL_CIPHER] : null,
        ];
        $ssl['requested'] = array_filter($ssl, static fn (?string $value): bool => $value !== null) !== [];
        $ssl['verify'] = (bool) ($options[Mysql::ATTR_SSL_VERIFY_SERVER_CERT] ?? true);

        if (! $ssl['requested'] || ! $ssl['verify']) {
            $ssl['ca'] = $ssl['capath'] = null;

            return $ssl;
        }

        $ssl['ca'] ??= ini_get('openssl.cafile') ?: null;
        $ssl['capath'] ??= ini_get('openssl.capath') ?: null;

        // PHP uses system trust only when neither connection options nor INI selected a trust store.
        if ($ssl['ca'] === null && $ssl['capath'] === null) {
            $locations = openssl_get_cert_locations();
            $file = getenv($locations['default_cert_file_env']);
            $directory = getenv($locations['default_cert_dir_env']);
            $file = $file === false ? $locations['default_cert_file'] : $file;
            $directory = $directory === false ? $locations['default_cert_dir'] : $directory;
            $ssl['ca'] = is_file($file) ? $file : null;
            $ssl['capath'] = is_dir($directory) ? $directory : null;
        }

        return $ssl;
    }

    /**
     * @param array{requested: bool, verify: bool, ca: ?string, cert: ?string, key: ?string, capath: ?string, cipher: ?string} $options
     * @return list<string>
     */
    public static function arguments(array $options, bool $mariaDb, bool $forShell = false): array
    {
        if (! $options['requested']) {
            return [];
        }

        if ($mariaDb && ! $options['verify']) {
            throw new RuntimeException('The MariaDB command-line client cannot require TLS without certificate verification. Enable certificate verification and configure a trusted SSL CA or CA directory.');
        }

        $arguments = [];
        foreach (['ca', 'cert', 'key', 'capath', 'cipher'] as $option) {
            if ($options[$option] !== null) {
                $value = $forShell ? sprintf('"${:HYPERVEL_LOAD_SSL_%s}"', strtoupper($option)) : $options[$option];
                $arguments[] = "--ssl-{$option}={$value}";
            }
        }

        if ($mariaDb) {
            $arguments[] = '--ssl';
            $arguments[] = '--ssl-verify-server-cert';
        } else {
            $arguments[] = $options['verify'] ? '--ssl-mode=VERIFY_IDENTITY' : '--ssl-mode=REQUIRED';
        }

        return $arguments;
    }
}
