<?php

declare(strict_types=1);

use Hypervel\Yaml\BigInteger;
use Hypervel\Yaml\Cst\ScalarTokens;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\DocumentStream;
use Hypervel\Yaml\Frontmatter;
use Hypervel\Yaml\Nodes\Scalar;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Yaml;

$package = $argv[1];
$metadata = json_decode(file_get_contents($package . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
$namespaces = $metadata['autoload']['psr-4'];

spl_autoload_register(static function (string $class) use ($package, $namespaces): void {
    foreach ($namespaces as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            require $package . '/' . $directory . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

            return;
        }
    }
});

$document = Yaml::parseDocument("name: Build\non: [push]\njobs:\n  build:\n    steps:\n      - run: |\n          echo ready\n");
$document->set('jobs.build.steps.0.run', "echo changed\n");
$copy = $document->copy();
$copy->visit(fn ($key, $node) => $node instanceof Scalar && $node->value === 'Build' ? $node->withValue('Copied') : null);
$roundTrip = Yaml::parse($copy->toYaml());
$integer = Yaml::parse('18446744073709551615');
$encoded = "\xff\xfe" . mb_convert_encoding("name: caf\u{00e9}\n", 'UTF-16LE', 'UTF-8');
$schema = Schema::core()->withMergeKeys();
$merged = Yaml::parse("defaults: &base {retry: 2}\njob: {<<: *base, name: build}\n", new ParseOptions(schema: $schema));
$stream = new DocumentStream([$document, Document::from(['limit' => BigInteger::fromString((string) $integer)])]);
$parsedStream = Yaml::parseDocuments($stream->toYaml())->throwIfInvalid();
$frontmatterParts = Frontmatter::split("---\ntitle: Guide\n---\n# Body\n");
$frontmatterBodyReplaced = $frontmatterParts->replaceBody("# Updated\n");
$frontmatterMetadataReplaced = $frontmatterParts->replaceMetadata(['title' => 'Revised']);
$frontmatterRawReplaced = $frontmatterParts->replaceRawYaml("title: Raw\n");
$frontmatterDumped = Frontmatter::dump(['title' => 'Fresh'], "Hello\n");

echo json_encode([
    'name' => $roundTrip['name'],
    'original' => $document->get('name')->value,
    'script' => $roundTrip['jobs']['build']['steps'][0]['run'],
    'on' => $roundTrip['on'],
    'integer' => [$integer::class, (string) $integer],
    'encoded' => Yaml::parse($encoded),
    'merged' => $merged['job'],
    'documents' => count($parsedStream),
    'streamInteger' => (string) $parsedStream->documents[1]->toNative()['limit'],
    'marker' => Yaml::parse(ScalarTokens::create('---')->toSource()),
    'frontmatterParsed' => Frontmatter::parse("---\ntitle: Guide\n---\n# Body\n"),
    'frontmatterBodyReplaced' => $frontmatterBodyReplaced,
    'frontmatterMetadataReplaced' => $frontmatterMetadataReplaced,
    'frontmatterRawReplaced' => $frontmatterRawReplaced,
    'frontmatterDumped' => $frontmatterDumped,
    'frameworkLoaded' => class_exists('Hypervel\Foundation\Application', false),
    'swooleLoaded' => extension_loaded('swoole'),
], JSON_THROW_ON_ERROR);
