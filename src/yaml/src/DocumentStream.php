<?php

declare(strict_types=1);

namespace Hypervel\Yaml;

use ArrayIterator;
use Countable;
use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Parsing\Directives;
use Hypervel\Yaml\Serialization\StringFormatter;
use Hypervel\Yaml\Serialization\Stringifier;
use IteratorAggregate;

use function count;

/** @implements IteratorAggregate<int, Document> */
class DocumentStream implements Countable, IteratorAggregate
{
    public ?string $comment = null;

    /** @var list<Diagnostic> */
    public array $errors = [];

    /** @var list<Diagnostic> */
    public array $warnings = [];

    /**
     * Keep documents and any stream-level metadata, including an empty stream.
     *
     * @param list<Document> $documents
     */
    public function __construct(public array $documents = [], public Directives $directives = new Directives)
    {
    }

    /**
     * Return the number of documents in the stream.
     */
    public function count(): int
    {
        return count($this->documents);
    }

    /**
     * Iterate over documents in their current order.
     *
     * @return ArrayIterator<int, Document>
     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->documents);
    }

    /**
     * Emit documents with independent directives, anchors and stream comments.
     */
    public function toYaml(?DumpOptions $options = null): string
    {
        $this->throwIfInvalid();
        $options ??= new DumpOptions;
        $output = '';
        $previous = null;

        foreach ($this->documents as $document) {
            $output .= (new Stringifier($document, $options))->stringify($previous, inStream: true);
            $previous = $document->directives;
        }

        if ($this->comment !== null && $this->comment !== '') {
            if ($previous !== null && ! $previous->documentEnd) {
                $output .= "...\n";
            }

            $output .= StringFormatter::comment($this->comment, $options) . "\n";
        }

        return $output;
    }

    /**
     * Refuse stream errors and invalid documents before consuming the whole stream.
     */
    public function throwIfInvalid(): static
    {
        if ($this->errors !== []) {
            throw new ParseException($this->errors[0]);
        }

        foreach ($this->documents as $document) {
            $document->throwIfInvalid();
        }

        return $this;
    }
}
