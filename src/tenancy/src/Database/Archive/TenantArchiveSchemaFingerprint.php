<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Database\Archive;

use HashContext;
use Hypervel\Tenancy\Database\Graph\TenantTableNode;
use LogicException;

use function count;
use function hash_final;
use function hash_init;
use function hash_update;
use function json_encode;
use function ksort;
use function pack;
use function strlen;
use function usort;

class TenantArchiveSchemaFingerprint
{
    private const int FORMAT_VERSION = 2;

    /**
     * Create a tenant archive schema fingerprint.
     */
    public function __construct(
        protected TenantArchiveRowCodec $codec,
    ) {
    }

    /**
     * Fingerprint the portable exported schema.
     *
     * @param list<TenantTableNode> $nodes
     */
    public function fingerprint(array $nodes): string
    {
        $tables = [];

        foreach ($nodes as $node) {
            if ($node->exportExcluded) {
                continue;
            }

            if (isset($tables[$node->table])) {
                throw new LogicException(
                    "The tenant archive schema contains duplicate table [{$node->table}].",
                );
            }

            $tables[$node->table] = $node;
        }

        ksort($tables, SORT_STRING);

        $context = hash_init('xxh128');
        $this->add(
            $context,
            'tenant-archive-schema',
            (string) self::FORMAT_VERSION,
            (string) count($tables),
        );

        foreach ($tables as $table => $node) {
            $columns = $this->codec->schemaColumns($node);
            $this->add($context, 'table', $table, (string) count($columns));

            $this->add(
                $context,
                'projection',
                $node->archiveName ?? '',
                $node->transformerVersion ?? '',
                $node->archivesFiles ? 'row-with-files' : 'row',
                'portable-key',
                (string) count($node->effectivePortableKey()),
                ...$node->effectivePortableKey(),
            );

            $groups = [];
            foreach ($node->globalReferences as $reference) {
                $group = TenantArchiveGroup::globalReference($table, $reference->columns, $reference->foreignTable, $reference->foreignColumns);
                $groups[$group] = $this->codec->globalReferenceDescriptors($node, $reference);
            }
            foreach ($node->globalMorphs as $morph) {
                $group = TenantArchiveGroup::globalMorph($table, $morph->morph, $morph->alias);
                $groups[$group] = ['target' => $morph->targetTable, ...$this->codec->globalMorphDescriptors($node, $morph)];
            }
            ksort($groups, SORT_STRING);
            $this->add($context, 'global-dependencies', (string) count($groups));
            foreach ($groups as $group => $descriptors) {
                $this->add($context, $group, json_encode($descriptors, JSON_THROW_ON_ERROR));
            }

            foreach ($columns as $column) {
                $this->add(
                    $context,
                    'column',
                    $column['name'],
                    $column['kind'],
                    $column['nullable'] ? '1' : '0',
                );
            }
        }

        $foreignKeys = [];

        foreach ($tables as $table => $node) {
            foreach ($node->foreignKeys as $foreignKey) {
                if (! isset($tables[$foreignKey['foreign_table']])) {
                    continue;
                }

                $foreignKeys[] = [
                    'table' => $table,
                    'columns' => $foreignKey['columns'],
                    'foreign_table' => $foreignKey['foreign_table'],
                    'foreign_columns' => $foreignKey['foreign_columns'],
                ];
            }
        }

        usort(
            $foreignKeys,
            static fn (array $left, array $right): int => [
                $left['table'],
                $left['columns'],
                $left['foreign_table'],
                $left['foreign_columns'],
            ] <=> [
                $right['table'],
                $right['columns'],
                $right['foreign_table'],
                $right['foreign_columns'],
            ],
        );

        $this->add($context, 'foreign-keys', (string) count($foreignKeys));

        foreach ($foreignKeys as $foreignKey) {
            $this->add(
                $context,
                'foreign-key',
                $foreignKey['table'],
                (string) count($foreignKey['columns']),
                ...$foreignKey['columns'],
            );
            $this->add(
                $context,
                $foreignKey['foreign_table'],
                (string) count($foreignKey['foreign_columns']),
                ...$foreignKey['foreign_columns'],
            );
        }

        return hash_final($context);
    }

    /**
     * Add length-delimited facts to a fingerprint.
     */
    protected function add(HashContext $context, string ...$parts): void
    {
        foreach ($parts as $part) {
            hash_update($context, pack('N', strlen($part)));
            hash_update($context, $part);
        }
    }
}
