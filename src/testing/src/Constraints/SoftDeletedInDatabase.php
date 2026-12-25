<?php

declare(strict_types=1);

namespace Hypervel\Testing\Constraints;

use Hypervel\Database\Connection;
use PHPUnit\Framework\Constraint\Constraint;

use function json_encode;
use function sprintf;

class SoftDeletedInDatabase extends Constraint
{
    /**
     * Number of records that will be shown in the console in case of failure.
     */
    protected int $show = 3;

    /**
     * Create a new constraint instance.
     *
     * @param array<array-key, mixed> $data column values to match
     */
    public function __construct(
        protected Connection $database,
        protected array $data,
        protected string $deletedAtColumn
    ) {
    }

    /**
     * Check if the data is found in the given table.
     *
     * @param string $table
     */
    public function matches($table): bool
    {
        return $this->database->table($table)
            ->where($this->data)
            ->whereNotNull($this->deletedAtColumn)
            ->exists();
    }

    /**
     * Get the description of the failure.
     *
     * @param string $table
     */
    public function failureDescription($table): string
    {
        return sprintf(
            "any soft deleted row in the table [%s] matches the attributes %s.\n\n%s",
            $table,
            $this->toString(),
            $this->getAdditionalInfo($table)
        );
    }

    /**
     * Get additional info about the records found in the database table.
     *
     * @param string $table
     * @return string
     */
    protected function getAdditionalInfo($table)
    {
        $query = $this->database->table($table);

        $results = $query->limit($this->show)->get();

        if ($results->isEmpty()) {
            return 'The table is empty';
        }

        $description = 'Found: ' . json_encode(
            $results,
            JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );

        $count = $query->count();

        if ($count > $this->show) {
            $description .= sprintf(' and %s others', $count - $this->show);
        }

        return $description;
    }

    /**
     * Get a string representation of the object.
     */
    public function toString(): string
    {
        // @phpstan-ignore return.type (encoding with partial output returns a string)
        return json_encode($this->data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
