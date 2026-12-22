<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tenancy\Models\Tenant;

use function hash_final;
use function hash_init;
use function hash_update;
use function json_encode;
use function ksort;
use function pack;
use function preg_match;
use function strlen;

final class TenantArchiveIdentity
{
    /**
     * Return the deterministic archive identity.
     */
    public static function archive(
        string $tenantKey,
        string $schemaFingerprint,
        string $sourceDriver,
    ): string {
        if (
            ! Tenant::isCanonicalKey($tenantKey)
            || ! self::isChecksum($schemaFingerprint)
            || $sourceDriver === ''
        ) {
            throw TenantImportException::invalidArchive(
                'archive identity facts are invalid',
            );
        }

        return self::hashParts(
            'tenant-archive',
            (string) TenantArchiveManifest::FORMAT_VERSION,
            $tenantKey,
            $schemaFingerprint,
            $sourceDriver,
        );
    }

    /**
     * Return one deterministic archive-group identity.
     */
    public static function group(
        string $archiveIdentity,
        string $group,
        ?string $transformer,
        ?string $transformerVersion,
    ): string {
        TenantArchiveObject::ensureGroupIsValid($group);

        if (
            ! self::isChecksum($archiveIdentity)
            || ($transformer === null) !== ($transformerVersion === null)
            || ($transformer !== null && $transformer === '')
            || ($transformerVersion !== null && $transformerVersion === '')
        ) {
            throw TenantImportException::invalidArchive(
                "archive projection descriptor for [{$group}] is invalid",
            );
        }

        return self::hashParts(
            'tenant-archive-group',
            (string) TenantArchiveManifest::FORMAT_VERSION,
            $archiveIdentity,
            $group,
            $transformer ?? 'no-transformer',
            $transformerVersion ?? '',
        );
    }

    /**
     * Identify an attachment by its archived key before any destination conversion.
     *
     * @param array<string, mixed> $portableKey
     */
    public static function file(string $group, array $portableKey, string $name): string
    {
        ksort($portableKey, SORT_STRING);

        return self::hashParts('tenant-archive-file', $group, json_encode($portableKey, JSON_THROW_ON_ERROR), $name);
    }

    /**
     * Hash one length-delimited archive identity.
     */
    private static function hashParts(string ...$parts): string
    {
        $context = hash_init('xxh128');

        foreach ($parts as $part) {
            hash_update($context, pack('N', strlen($part)));
            hash_update($context, $part);
        }

        return hash_final($context);
    }

    /**
     * Determine whether a value is a lowercase xxh128 checksum.
     */
    private static function isChecksum(string $value): bool
    {
        return preg_match('/^[a-f0-9]{32}$/D', $value) === 1;
    }
}
