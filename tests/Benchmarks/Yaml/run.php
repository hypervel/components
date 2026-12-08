<?php

declare(strict_types=1);

use Hypervel\Yaml\Exceptions\ParseException;
use Hypervel\Yaml\Frontmatter;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Schema;
use Hypervel\Yaml\Yaml;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Hypervel\Yaml\\';

    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__, 3) . '/src/yaml/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});

$workload = $argv[1];
$size = (int) $argv[2];
$operation = $argv[3];
$repetitions = (int) ($argv[4] ?? 5);
$source = '';
if (is_file($workload)) {
    $source = file_get_contents($workload);
} elseif ($workload === 'small') {
    $source = "name: Build\non: [push]\njobs:\n  build:\n    runs-on: ubuntu-latest\n    steps:\n      - run: echo ready\n";
} elseif ($workload === 'compact-quoted') {
    $source = json_encode(array_fill(0, $size, 'worker'), JSON_THROW_ON_ERROR);
} elseif ($workload === 'quoted-prose') {
    $source = json_encode(['description' => str_repeat('The deployment runs after the build and tests have completed successfully. ', $size)], JSON_THROW_ON_ERROR);
} elseif (in_array($workload, ['frontmatter', 'frontmatter-absent', 'frontmatter-malformed', 'frontmatter-unclosed'], true)) {
    $paragraph = "## Section\n\nThe deployment runs after the build and tests have completed successfully.\n\n";
    $body = str_repeat($paragraph, $size);
    $source = match ($workload) {
        'frontmatter' => "---\ntitle: Installation Guide\ndescription: How to install and configure Hypervel.\norder: 1\ntags:\n  - docs\n  - getting-started\n---\n" . $body,
        'frontmatter-absent' => $body,
        'frontmatter-malformed' => "---\ntitle: Installation\nbad: [unclosed\n---\n" . $body,
        'frontmatter-unclosed' => "---\ntitle: Unclosed\n" . $body,
    };
} else {
    for ($index = 0; $index < $size; ++$index) {
        $source .= match ($workload) {
            'wide' => "key{$index}: {name: worker, replicas: 3, enabled: true}\n",
            'script' => "job{$index}:\n  run: |\n    set -eu\n    echo \"running step {$index}\"\n    docker build --tag app:latest .\n",
            'float' => "value{$index}: {$index}.125\n",
            'stream' => "---\nname: worker{$index}\nreplicas: 3\n",
            'aliases' => "base{$index}: &base{$index} {name: worker, replicas: 3}\ncopy{$index}: *base{$index}\n",
        };
    }
}
$options = new ParseOptions;
$retainedOptions = new ParseOptions(keepSourceTokens: true);
$shared = new ParseOptions(schema: Schema::core());
$document = in_array($operation, ['emit', 'edit', 'lookup'], true) ? Yaml::parseDocument($source)->throwIfInvalid() : null;
$stream = $operation === 'stream-emit' ? Yaml::parseDocuments($source)->throwIfInvalid() : null;
$frontmatterParts = in_array($operation, ['frontmatter-replace-body', 'frontmatter-replace-metadata'], true) ? Frontmatter::split($source) : null;
$frontmatterMetadata = ['title' => 'Updated Guide', 'description' => 'Updated description.', 'order' => 2, 'tags' => ['docs', 'updated']];
$frontmatterBody = $operation === 'frontmatter-dump' ? Frontmatter::strip($source) : '';
$replacementBody = "# Updated\n\nReplaced content.\n";
$run = static function () use ($source, $operation, $options, $retainedOptions, $shared, $document, $stream, $size, $frontmatterParts, $frontmatterMetadata, $frontmatterBody, $replacementBody): mixed {
    if ($operation === 'lookup' || $operation === 'edit') {
        for ($index = 0; $index < $size; ++$index) {
            if ($operation === 'lookup') {
                $document->get(['key' . $index, 'replicas']);
            } else {
                $document->set(['key' . $index, 'replicas'], 4);
            }
        }
        return null;
    }
    return match ($operation) {
        'native' => Yaml::parse($source, $options),
        'document' => Yaml::parseDocument($source, $options)->throwIfInvalid(),
        'retained' => Yaml::parseDocument($source, $retainedOptions)->throwIfInvalid(),
        'shared' => Yaml::parseDocument($source, $shared)->throwIfInvalid(),
        'emit' => $document->toYaml(),
        'stream' => Yaml::parseDocuments($source, $options)->throwIfInvalid(),
        'stream-emit' => $stream->toYaml(),
        'frontmatter-has' => Frontmatter::has($source),
        'frontmatter-strip' => Frontmatter::strip($source),
        'frontmatter-split' => Frontmatter::split($source),
        'frontmatter-parse' => Frontmatter::parse($source, $options),
        'frontmatter-error' => (static function () use ($source, $options): string {
            try {
                Frontmatter::parse($source, $options);

                throw new RuntimeException('Expected ParseException.');
            } catch (ParseException $exception) {
                return $exception->diagnostic->code;
            }
        })(),
        'frontmatter-replace-body' => $frontmatterParts->replaceBody($replacementBody),
        'frontmatter-replace-metadata' => $frontmatterParts->replaceMetadata($frontmatterMetadata),
        'frontmatter-dump' => Frontmatter::dump($frontmatterMetadata, $frontmatterBody),
    };
};
$result = $run();
unset($result);
gc_collect_cycles();
$baseline = memory_get_usage();
memory_reset_peak_usage();
$times = [];
$retainedSamples = [];
for ($iteration = 0; $iteration < $repetitions; ++$iteration) {
    $start = hrtime(true);
    $result = $run();
    $times[] = (hrtime(true) - $start) / 1000000;
    unset($result);
    $retainedSamples[] = memory_get_usage() - $baseline;
}
sort($times);
echo json_encode([
    'workload' => $workload, 'size' => $size, 'operation' => $operation, 'bytes' => strlen($source),
    'repetitions' => $repetitions, 'medianMs' => $times[intdiv(count($times), 2)],
    'peakDelta' => memory_get_peak_usage() - $baseline, 'retainedDelta' => memory_get_usage() - $baseline,
    'retainedSamples' => $retainedSamples, 'gc' => gc_status(),
], JSON_THROW_ON_ERROR) . "\n";
