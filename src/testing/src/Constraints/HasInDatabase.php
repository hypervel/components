<?php

declare(strict_types=1);

namespace Hypervel\Testing\Constraints;

use Hypervel\Contracts\Database\Query\Expression;
use Hypervel\Database\Connection;
use PHPUnit\Framework\Constraint\Constraint;

use function array_first;
use function array_keys;
use function array_map;
use function json_encode;
use function sprintf;

class HasInDatabase extends Constraint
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
        protected array $data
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
            ->exists();
    }

    /**
     * Get the description of the failure.
     *
     * @param string $table
     */
    public function failureDescription($table): string
    {
        if ($this->data === []) {
            return "the table [{$table}] contains rows";
        }

        return sprintf(
            "a row in the table [%s] matches the attributes %s.\n\n%s",
            $table,
            $this->toString(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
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
        $columns = array_map(strval(...), array_keys($this->data));
        $query = $this->database->table($table);
        $similarResults = $query->where($columns[0], array_first($this->data))
            ->select($columns)->limit($this->show)->get();

        if ($similarResults->isNotEmpty()) {
            $description = 'Found similar results: ' . json_encode(
                $similarResults,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
            );
        } else {
            $query = $this->database->table($table);

            $results = $query->select($columns)->limit($this->show)->get();

            if ($results->isEmpty()) {
                return 'The table is empty';
            }

            $description = 'Found: ' . json_encode(
                $results,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
            );
        }

        $count = $query->count();

        if ($count > $this->show) {
            $description .= sprintf(' and %s others', $count - $this->show);
        }

        return $description;
    }

    /**
     * Get a string representation of the object.
     *
     * @param int $options
     */
    public function toString($options = 0): string
    {
        foreach ($this->data as $key => $data) {
            $output[$key] = $data instanceof Expression ? $data->getValue($this->database->getQueryGrammar()) : $data;
        }

        // @phpstan-ignore return.type (encoding with partial output returns a string)
        return json_encode(
            $output ?? [],
            (int) $options | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );
    }
}
