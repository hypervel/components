<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Cst\BlockScalar;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Options\ParseOptions;
use Hypervel\Yaml\Yaml;

use function substr;

class WorkflowTest extends TestCase
{
    public function testActionsFixtureRetainsTypedValuesAndSourcePositions(): void
    {
        $source = file_get_contents(__DIR__ . '/Fixtures/Workflows/preserves-source-info-basic.yml');
        $stream = Yaml::parseDocuments($source)->throwIfInvalid();
        $document = $stream->documents[1];
        $this->assertSame('on', $document->getPair('on')->key->value);
        $this->assertSame('push', $document->get('on')->value);
        $this->assertSame([null, true, 1, 'abc', '${{ github.sha }}'], $document->toNative()['jobs']['build']['strategy']['matrix']['cfg']);

        $expression = $document->get('jobs.build.strategy.matrix.cfg.4');
        $position = $document->positionAt($expression->range[0]);
        $this->assertSame([16, 13, 13], [$position->line, $position->column, $position->utf16Column]);
        $this->assertSame('${{ github.sha }}', substr($source, $expression->range[0], $expression->range[1] - $expression->range[0]));
        $this->assertSame($document->toNative(), Yaml::parse($document->toYaml()));
    }

    public function testActionsExpressionsAreTextNotApplicationInstructions(): void
    {
        $stream = Yaml::parseDocuments(file_get_contents(__DIR__ . '/Fixtures/Workflows/step-run.yml'))->throwIfInvalid();
        $document = $stream->documents[1];
        $this->assertSame('echo ${{ github.sha }}', $document->get('jobs.build1.steps.0.run')->value);
        $this->assertSame("\${{ '\${{ this is an escaped expression }}' }}", $document->get('jobs.build2.steps.0.run')->value);
        $this->assertSame("\${{ 'it''s an escaped quote' }}", $document->get('jobs.build2.steps.1.run')->value);
        $this->assertSame($document->toNative(), Yaml::parse($document->toYaml()));
    }

    public function testWorkflowEditsRetainCommentsScriptsAndUnchangedFields(): void
    {
        $source = file_get_contents(__DIR__ . '/Fixtures/Workflows/build.yml');
        $document = Yaml::parseDocument($source, new ParseOptions(keepSourceTokens: true))->throwIfInvalid();
        $before = $document->toNative();
        $script = <<<'SHELL'
set -eu
cat <<'CONFIG' > release.env
RELEASE=${{ env.RELEASE }}
CONFIG
docker build --tag "app:${RELEASE}" .
SHELL;
        $run = $document->get('jobs.build.steps.1.run');
        $this->assertSame($script, $run->value);
        $this->assertSame(ScalarStyle::Literal, $run->style);
        $this->assertInstanceOf(BlockScalar::class, $run->sourceToken);
        $this->assertSame('|-', $run->sourceToken->properties[0]->source);
        $this->assertSame('docker push "app:${RELEASE}"', $document->get('jobs.build.steps.2.run')->value);
        $this->assertSame(['RELEASE' => '0123', 'ENABLED' => 'false'], $before['env']);

        $document->set('jobs.build.runs-on', 'ubuntu-24.04');
        $document->set('jobs.build.steps.1.run', $script . "\necho done");
        $document->set('jobs.build.timeout-minutes', 20);
        $expected = $before;
        $expected['jobs']['build']['runs-on'] = 'ubuntu-24.04';
        $expected['jobs']['build']['steps'][1]['run'] = $script . "\necho done";
        $expected['jobs']['build']['timeout-minutes'] = 20;

        $yaml = $document->toYaml();
        $reparsed = Yaml::parseDocument($yaml)->throwIfInvalid();
        $this->assertSame($expected, $reparsed->toNative());
        $this->assertSame($document->commentBefore, $reparsed->commentBefore);
        $this->assertSame(' Selected runner', $reparsed->get('jobs.build.runs-on')->comment);
        $this->assertSame(ScalarStyle::Literal, $reparsed->get('jobs.build.steps.1.run')->style);
        $this->assertStringContainsString('# Build and publish', $yaml);
    }

    public function testManifestEditsKeepDocumentsAndStringConfigurationSeparate(): void
    {
        $stream = Yaml::parseDocuments(file_get_contents(__DIR__ . '/Fixtures/Workflows/deployment.yml'))->throwIfInvalid();
        $this->assertCount(2, $stream);
        $configuration = $stream->documents[0]->toNative();
        $deployment = $stream->documents[1]->toNative();
        $this->assertSame('true', $configuration['data']['enabled']);
        $this->assertSame('001', $configuration['data']['queue']);
        $this->assertSame("#!/bin/sh\nset -eu\nexec php artisan queue:work\n", $configuration['data']['startup.sh']);

        $stream->documents[1]->set('spec.replicas', 6);
        $deployment['spec']['replicas'] = 6;
        $reparsed = Yaml::parseDocuments($stream->toYaml())->throwIfInvalid();
        $this->assertCount(2, $reparsed);
        $this->assertSame($configuration, $reparsed->documents[0]->toNative());
        $this->assertSame($deployment, $reparsed->documents[1]->toNative());
    }
}
