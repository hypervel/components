<?php

declare(strict_types=1);

namespace Hypervel\Yaml;

use Hypervel\Yaml\Cst\Parser;
use Hypervel\Yaml\Options\ConversionOptions;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Parsing\Composer;
use Hypervel\Yaml\Parsing\Input;
use Hypervel\Yaml\Parsing\Lexer;
use Hypervel\Yaml\Parsing\LineCounter;

class Yaml
{
    public const int DEFAULT_MAX_DEPTH = 512;

    /**
     * Parse one complete document into native values.
     */
    public static function parse(string $source, ?ParseOptions $options = null, ?ConversionOptions $conversion = null): mixed
    {
        return self::parseDocument($source, $options)->toNative($conversion);
    }

    /**
     * Parse one document while retaining recoverable errors for inspection.
     */
    public static function parseDocument(string $source, ?ParseOptions $options = null): Document
    {
        $stream = self::compose($source, $options ?? new ParseOptions, true);
        $document = $stream->documents[0];

        if (isset($stream->documents[1])) {
            $range = $stream->documents[1]->range;
            // @phpstan-ignore offsetAccess.notFound (a composed document has its range), offsetAccess.notFound (a composed document has its range)
            $document->addDiagnostic(new Diagnostic('MULTIPLE_DOCS', 'Source contains multiple documents; use Yaml::parseDocuments().', [$range[0], $range[1]]));
        }

        foreach ($stream->errors as $diagnostic) {
            $document->errors[] = $diagnostic;
        }

        foreach ($stream->warnings as $diagnostic) {
            $document->warnings[] = $diagnostic;
        }

        if ($stream->comment !== null) {
            $document->comment = $document->comment === null ? $stream->comment : $document->comment . "\n" . $stream->comment;
        }

        return $document;
    }

    /**
     * Parse a complete stream with its documents, comments and diagnostics.
     */
    public static function parseDocuments(string $source, ?ParseOptions $options = null): DocumentStream
    {
        return self::compose($source, $options ?? new ParseOptions, false);
    }

    /**
     * Emit native values or an existing document without losing its representation.
     */
    public static function dump(mixed $value, ?DumpOptions $options = null, ?CreateOptions $creation = null): string
    {
        return ($value instanceof Document ? $value : Document::from($value, $creation))->toYaml($options);
    }

    /**
     * Normalize input and compose documents without retaining completed syntax trees.
     */
    private static function compose(string $source, ParseOptions $options, bool $forceDocument): DocumentStream
    {
        $source = Input::normalize($source);
        $lines = new LineCounter;
        $parser = new Parser($lines->addNewLine(...), $options->maxDepth, $options->maxNodes);
        $composer = new Composer($source, $lines, $options);

        foreach (Lexer::lex($source) as $lexeme) {
            foreach ($parser->next($lexeme) as $token) {
                $composer->next($token);
            }

            unset($token);
        }

        foreach ($parser->end() as $token) {
            $composer->next($token);
        }

        unset($token);

        return $composer->end($forceDocument);
    }
}
