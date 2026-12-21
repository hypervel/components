<?php

declare(strict_types=1);

namespace Hypervel\Tests\Tenancy;

use Hypervel\Tenancy\Database\Archive\TenantArchiveGroup;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObject;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectHeader;
use Hypervel\Tenancy\Database\Archive\TenantArchiveObjectSet;
use Hypervel\Tenancy\Exceptions\TenantImportException;
use Hypervel\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

use function hash;
use function str_replace;
use function strlen;

class TenantArchiveObjectTest extends TestCase
{
    /**
     * Assert object paths round-trip all committed facts.
     */
    public function testObjectPathRoundTrips(): void
    {
        $object = TenantArchiveObject::create(
            TenantArchiveGroup::table('tenant_domains'),
            12,
        );
        $parsed = TenantArchiveObject::tryFromPath(
            TenantArchiveGroup::table('tenant_domains'),
            $object->path,
        );

        $this->assertSame(
            'tables/t-tenant_domains/0000000000000000012.ndjson',
            $object->path,
        );
        $this->assertEquals($object, $parsed);
    }

    /**
     * Assert a newline alias is not a package-owned object path.
     */
    public function testRejectsObjectPathWithTrailingNewline(): void
    {
        $object = TenantArchiveObject::create(
            TenantArchiveGroup::table('tenants'),
            1,
        );

        $this->assertNull(TenantArchiveObject::tryFromPath(
            TenantArchiveGroup::table('tenants'),
            $object->path . "\n",
        ));
    }

    /**
     * Assert a newline alias cannot replace a missing canonical object.
     */
    public function testRejectsNewlineAliasAsCompleteObjectSet(): void
    {
        $object = TenantArchiveObject::create(
            TenantArchiveGroup::table('tenants'),
            1,
        );
        $set = TenantArchiveObjectSet::inspect(
            TenantArchiveGroup::table('tenants'),
            [$object->path . "\n"],
        );

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'object sequence for [tables/t-tenants] is incomplete',
        );

        $set->ensureSequenceIsComplete(TenantArchiveGroup::table('tenants'), 1);
    }

    /**
     * Assert inspection proves continuity without relying on listing order.
     */
    public function testInspectsUnorderedObjectSet(): void
    {
        $first = TenantArchiveObject::create(
            TenantArchiveGroup::table('tenants'),
            1,
        );
        $second = TenantArchiveObject::create(
            TenantArchiveGroup::table('tenants'),
            2,
        );
        $set = TenantArchiveObjectSet::inspect(
            TenantArchiveGroup::table('tenants'),
            [
                $second->path,
                'tables/t-tenants/notes.txt',
                $first->path,
                'unrelated/0000000000000000003.ndjson',
            ],
        );

        $this->assertSame(2, $set->objectCount);
        $this->assertSame(2, $set->maximumSequence);
        $set->ensureSequenceIsComplete(
            TenantArchiveGroup::table('tenants'),
            2,
        );
    }

    /**
     * Assert several groups are inspected in one unordered listing pass.
     */
    public function testInspectsSeveralObjectSetsInOnePass(): void
    {
        $tenants = TenantArchiveGroup::table('tenants');
        $domains = TenantArchiveGroup::table('tenant_domains');
        $sets = TenantArchiveObjectSet::inspectGroups(
            [$tenants, $domains],
            [
                TenantArchiveObject::create($domains, 1)->path,
                'unrelated/0000000000000000001.ndjson',
                TenantArchiveObject::create($tenants, 2)->path,
                TenantArchiveObject::create($tenants, 1)->path,
            ],
        );

        $this->assertSame(2, $sets[$tenants]->objectCount);
        $this->assertSame(2, $sets[$tenants]->maximumSequence);
        $this->assertSame(1, $sets[$domains]->objectCount);
        $this->assertSame(1, $sets[$domains]->maximumSequence);
    }

    /**
     * Assert a missing sequence is rejected.
     */
    public function testRejectsMissingSequence(): void
    {
        $object = TenantArchiveObject::create(
            TenantArchiveGroup::table('tenants'),
            1,
        );
        $third = TenantArchiveObject::create(
            TenantArchiveGroup::table('tenants'),
            3,
        );

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'object sequence for [tables/t-tenants] is incomplete',
        );

        $set = TenantArchiveObjectSet::inspect(
            TenantArchiveGroup::table('tenants'),
            [$object->path, $third->path],
        );

        $set->ensureSequenceIsComplete(TenantArchiveGroup::table('tenants'), 3);
    }

    /**
     * Assert stale package-owned tail objects are rejected.
     */
    public function testRejectsStaleTail(): void
    {
        $first = TenantArchiveObject::create(
            TenantArchiveGroup::table('tenants'),
            1,
        );
        $second = TenantArchiveObject::create(
            TenantArchiveGroup::table('tenants'),
            2,
        );
        $fourth = TenantArchiveObject::create(
            TenantArchiveGroup::table('tenants'),
            4,
        );
        $set = TenantArchiveObjectSet::inspect(
            TenantArchiveGroup::table('tenants'),
            [$first->path, $second->path, $fourth->path],
        );

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'contains stale objects',
        );

        $set->ensureSequenceIsComplete(TenantArchiveGroup::table('tenants'), 3);
    }

    /**
     * Assert archive-object headers round-trip at the protocol width.
     */
    public function testObjectHeaderRoundTripsAtFixedWidth(): void
    {
        $bodyChecksum = hash('xxh128', "{\"id\":\"one\"}\n{\"id\":\"two\"}\n");
        $operationUuid = $this->operationUuid();
        $groupIdentity = $this->groupIdentity('tenants-v1');
        $header = TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenants'),
            operationUuid: $operationUuid,
            groupIdentity: $groupIdentity,
            sequence: 1,
            rowCount: 2,
            bodyChecksum: $bodyChecksum,
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 26,
            rowBytes: 6,
            largestRowBytes: 3,
        );
        $encoded = $header->encode();

        $this->assertSame(610, TenantArchiveObjectHeader::BYTE_LENGTH);
        $this->assertSame(TenantArchiveObjectHeader::BYTE_LENGTH, strlen($encoded));
        $this->assertStringContainsString('"body_xxh128":', $encoded);
        $this->assertStringContainsString('"header_xxh128":', $encoded);
        $this->assertStringEndsWith("\n", $encoded);
        $this->assertEquals(
            $header,
            TenantArchiveObjectHeader::decode(
                TenantArchiveGroup::table('tenants'),
                $operationUuid,
                $groupIdentity,
                $encoded,
            ),
        );
    }

    /**
     * Assert headers carry cumulative facts and bind their groups.
     */
    public function testObjectHeadersCarryCumulativeFacts(): void
    {
        $bodyChecksum = hash('xxh128', "{\"id\":\"one\"}\n");
        $operationUuid = $this->operationUuid();
        $tenantIdentity = $this->groupIdentity('tenants-v1');
        $domainIdentity = $this->groupIdentity('tenant-domains-v1');
        $first = TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenants'),
            operationUuid: $operationUuid,
            groupIdentity: $tenantIdentity,
            sequence: 1,
            rowCount: 1,
            bodyChecksum: $bodyChecksum,
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 13,
            rowBytes: 3,
            largestRowBytes: 3,
        );
        $second = TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenants'),
            operationUuid: $operationUuid,
            groupIdentity: $tenantIdentity,
            sequence: 2,
            rowCount: 3,
            bodyChecksum: hash('xxh128', "{\"id\":\"two\"}\n{\"id\":\"six\"}\n{\"id\":\"ten\"}\n"),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 39,
            rowBytes: 9,
            largestRowBytes: 3,
            previous: $first,
        );
        $otherGroup = TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenant_domains'),
            operationUuid: $operationUuid,
            groupIdentity: $domainIdentity,
            sequence: 1,
            rowCount: 1,
            bodyChecksum: $bodyChecksum,
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 13,
            rowBytes: 3,
            largestRowBytes: 3,
        );

        $this->assertSame(4, $second->cumulativeRowCount);
        $this->assertNotSame($first->headerChecksum, $second->headerChecksum);
        $this->assertNotSame($first->headerChecksum, $otherGroup->headerChecksum);
    }

    #[TestWith([0, 3], 'no space for the body')]
    #[TestWith([13, 4], 'largest row exceeds the body total')]
    public function testRejectsImpossibleObjectSizes(int $bodyBytes, int $largestRowBytes): void
    {
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('header facts are invalid');

        TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenants'),
            operationUuid: $this->operationUuid(),
            groupIdentity: $this->groupIdentity('tenants-v1'),
            sequence: 1,
            rowCount: 1,
            bodyChecksum: hash('xxh128', "{\"id\":\"one\"}\n"),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + $bodyBytes,
            rowBytes: 3,
            largestRowBytes: $largestRowBytes,
        );
    }

    /**
     * Assert changed cumulative header facts fail verification.
     */
    public function testRejectsCorruptObjectHeaderFacts(): void
    {
        $operationUuid = $this->operationUuid();
        $groupIdentity = $this->groupIdentity('tenants-v1');
        $header = TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenants'),
            operationUuid: $operationUuid,
            groupIdentity: $groupIdentity,
            sequence: 1,
            rowCount: 1,
            bodyChecksum: hash('xxh128', "{\"id\":\"one\"}\n"),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 13,
            rowBytes: 3,
            largestRowBytes: 3,
        )->encode();
        $corrupt = str_replace(
            '"cumulative_row_count":"0000000000000000001"',
            '"cumulative_row_count":"0000000000000000002"',
            $header,
        );

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('failed verification');

        TenantArchiveObjectHeader::decode(
            TenantArchiveGroup::table('tenants'),
            $operationUuid,
            $groupIdentity,
            $corrupt,
        );
    }

    #[TestWith([1, "{\"id\":\"one\"}\n", 13], 'truncated body')]
    #[TestWith([2, "{\"id\":\"one\"}\n{\"id\":\"two\"}\n", 27], 'wrong length alone')]
    public function testRejectsObjectBodyThatDoesNotMatchHeader(int $rows, string $body, int $bytes): void
    {
        $header = TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenants'),
            operationUuid: $this->operationUuid(),
            groupIdentity: $this->groupIdentity('tenants-v1'),
            sequence: 1,
            rowCount: 2,
            bodyChecksum: hash('xxh128', "{\"id\":\"one\"}\n{\"id\":\"two\"}\n"),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 26,
            rowBytes: 6,
            largestRowBytes: 3,
        );

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('object body for [tables/t-tenants] failed verification');

        $header->ensureBodyMatches(
            $rows,
            hash('xxh128', $body),
            TenantArchiveObjectHeader::BYTE_LENGTH + $bytes,
        );
    }

    /**
     * Assert cumulative headers cannot cross groups.
     */
    public function testRejectsObjectHeaderFromAnotherGroup(): void
    {
        $first = TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenants'),
            operationUuid: $this->operationUuid(),
            groupIdentity: $this->groupIdentity('tenants-v1'),
            sequence: 1,
            rowCount: 1,
            bodyChecksum: hash('xxh128', "{\"id\":\"one\"}\n"),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 13,
            rowBytes: 3,
            largestRowBytes: 3,
        );

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('header facts are invalid');

        TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenant_domains'),
            operationUuid: $this->operationUuid(),
            groupIdentity: $this->groupIdentity('tenant-domains-v1'),
            sequence: 2,
            rowCount: 1,
            bodyChecksum: hash('xxh128', "{\"id\":\"two\"}\n"),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 13,
            rowBytes: 3,
            largestRowBytes: 3,
            previous: $first,
        );
    }

    /**
     * Assert every header is bound to the expected group identity.
     */
    public function testRejectsLaterObjectFromAnotherGroupIdentity(): void
    {
        $operationUuid = $this->operationUuid();
        $first = TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenants'),
            operationUuid: $operationUuid,
            groupIdentity: $this->groupIdentity('tenants-v1'),
            sequence: 1,
            rowCount: 1,
            bodyChecksum: hash('xxh128', "{\"id\":\"one\"}\n"),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 13,
            rowBytes: 3,
            largestRowBytes: 3,
        );
        $second = TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenants'),
            operationUuid: $operationUuid,
            groupIdentity: $this->groupIdentity('tenants-v1'),
            sequence: 2,
            rowCount: 1,
            bodyChecksum: hash('xxh128', "{\"id\":\"two\"}\n"),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 13,
            rowBytes: 3,
            largestRowBytes: 3,
            previous: $first,
        );

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('failed verification');

        TenantArchiveObjectHeader::decode(
            TenantArchiveGroup::table('tenants'),
            $operationUuid,
            $this->groupIdentity('tenants-v2'),
            $second->encode(),
        );
    }

    /**
     * Assert every header is bound to one export operation.
     */
    public function testRejectsObjectFromAnotherOperation(): void
    {
        $header = TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenants'),
            operationUuid: $this->operationUuid(),
            groupIdentity: $this->groupIdentity('tenants-v1'),
            sequence: 1,
            rowCount: 1,
            bodyChecksum: hash('xxh128', "{\"id\":\"one\"}\n"),
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 13,
            rowBytes: 3,
            largestRowBytes: 3,
        );

        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage('failed verification');

        TenantArchiveObjectHeader::decode(
            TenantArchiveGroup::table('tenants'),
            '019c5e17-f1cc-7d39-99d8-bd65373d6134',
            $this->groupIdentity('tenants-v1'),
            $header->encode(),
        );
    }

    /**
     * Assert header checksums use the exact fixed-width wire format.
     */
    public function testRejectsChecksumWithTrailingNewline(): void
    {
        $this->expectException(TenantImportException::class);
        $this->expectExceptionMessage(
            'archive object header body checksum is invalid',
        );

        TenantArchiveObjectHeader::create(
            group: TenantArchiveGroup::table('tenants'),
            operationUuid: $this->operationUuid(),
            groupIdentity: $this->groupIdentity('tenants-v1'),
            sequence: 1,
            rowCount: 1,
            bodyChecksum: hash('xxh128', "{\"id\":\"one\"}\n") . "\n",
            objectBytes: TenantArchiveObjectHeader::BYTE_LENGTH + 13,
            rowBytes: 3,
            largestRowBytes: 3,
        );
    }

    /**
     * Return a deterministic test operation UUID.
     */
    protected function operationUuid(): string
    {
        return '019c5e17-f1cc-7d39-99d8-bd65373d6133';
    }

    /**
     * Return a deterministic test group identity.
     */
    protected function groupIdentity(string $value): string
    {
        return hash('xxh128', $value);
    }
}
