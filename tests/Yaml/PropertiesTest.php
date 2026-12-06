<?php

declare(strict_types=1);

namespace Hypervel\Tests\Yaml;

use Hypervel\Tests\TestCase;
use Hypervel\Yaml\Document;
use Hypervel\Yaml\Enums\CollectionStyle;
use Hypervel\Yaml\Enums\ScalarStyle;
use Hypervel\Yaml\Enums\Version;
use Hypervel\Yaml\Options\CreateOptions;
use Hypervel\Yaml\Options\DumpOptions;
use Hypervel\Yaml\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;

use function array_column;
use function array_splice;
use function count;
use function var_export;

class PropertiesTest extends TestCase
{
    #[DataProvider('seeds')]
    public function testNativeValuesSurviveFormattingAndReparsing(int $seed): void
    {
        $random = new Randomizer(new Mt19937($seed));

        foreach ([Version::Yaml12, Version::Yaml11] as $version) {
            for ($iteration = 0; $iteration < 50; ++$iteration) {
                $value = $this->value($random);
                $options = $this->formatting($random);
                $yaml = Yaml::dump($value, $options, new CreateOptions(version: $version));
                $document = Yaml::parseDocument($yaml);
                $context = "Seed {$seed}, iteration {$iteration}, version {$version->value}\n"
                    . var_export($value, true) . "\n" . $yaml;

                $this->assertSame([], array_column($document->errors, 'message'), $context);
                $this->assertSame($value, $document->toNative(), $context);
                $this->assertSame($value, Yaml::parse($document->toYaml($options)), $context);
            }
        }
    }

    #[DataProvider('seeds')]
    public function testRepeatedEditsAndCopiesMatchTheirNativeValues(int $seed): void
    {
        $random = new Randomizer(new Mt19937($seed));
        $expected = ['jobs' => ['build' => ['steps' => []]], 'env' => []];
        $document = Document::from($expected);

        for ($iteration = 0; $iteration < 40; ++$iteration) {
            $copy = $document->copy();
            $before = $expected;
            $steps = &$expected['jobs']['build']['steps'];

            if ($random->getInt(0, 2) === 0 && $steps !== []) {
                $index = $random->getInt(0, count($steps) - 1);
                $document->forget(['jobs', 'build', 'steps', $index]);
                array_splice($steps, $index, 1);
            } else {
                $index = $random->getInt(0, count($steps));
                $value = ['name' => $this->text($random), 'run' => $this->text($random)];
                $steps[$index] = $value;
                $document->set(['jobs', 'build', 'steps', $index], $value);
                $document->get(['jobs', 'build', 'steps', $index, 'run'])->comment = 'Updated command';
            }

            unset($steps);
            $context = "Seed {$seed}, edit {$iteration}\n" . var_export($expected, true);
            $this->assertSame($before, $copy->toNative(), $context);
            $this->assertSame($expected, $document->toNative(), $context);
            $yaml = $document->toYaml($this->formatting($random));
            $document = Yaml::parseDocument($yaml);
            $this->assertSame([], array_column($document->errors, 'message'), $context . "\n" . $yaml);
            $this->assertSame($expected, $document->toNative(), $context . "\n" . $yaml);
        }
    }

    /**
     * Keep generated cases reproducible across test workers and runs.
     */
    public static function seeds(): array
    {
        return [[718], [104729], [130363], [20260913]];
    }

    /**
     * Build bounded native trees without changing process-wide random state.
     */
    private function value(Randomizer $random, int $depth = 0): mixed
    {
        $kind = $random->getInt(0, $depth < 3 ? 7 : 5);

        if ($kind < 6) {
            return match ($kind) {
                0 => null,
                1 => $random->getInt(0, 1) === 1,
                2 => $random->getInt(PHP_INT_MIN, PHP_INT_MAX),
                3 => $random->getInt(-1000000, 1000000) / 37.0,
                4 => [0.0, -0.0, PHP_FLOAT_MIN, PHP_FLOAT_MAX, INF, -INF][$random->getInt(0, 5)],
                5 => $this->text($random),
            };
        }

        $values = [];
        $length = $random->getInt(0, 5);

        for ($index = 0; $index < $length; ++$index) {
            $key = $kind === 6 ? $index : 'key' . $index . $this->text($random);
            $values[$key] = $this->value($random, $depth + 1);
        }

        return $values;
    }

    /**
     * Combine Unicode and YAML-sensitive text with realistic script fragments.
     */
    private function text(Randomizer $random): string
    {
        $parts = [
            '', 'true', 'null', '0123', '1.0', 'on', 'yes', '---', '...', ': ', '? ', '- ',
            "\n", "\r\n", "\t", ' ', "'", '"', '\\', '# comment', '${{ matrix.os }}',
            'echo "ready"', 'a long command with several arguments and words to fold',
            "\0", "\x1b", "\u{85}", "\u{2028}", "\u{feff}", "\u{e9}", "\u{1f680}",
        ];
        $value = '';
        $length = $random->getInt(0, 8);

        for ($index = 0; $index < $length; ++$index) {
            $value .= $parts[$random->getInt(0, count($parts) - 1)];
        }

        return $value;
    }

    /**
     * Exercise independent presentation choices against the same value contract.
     */
    private function formatting(Randomizer $random): DumpOptions
    {
        return new DumpOptions(
            indent: [1, 2, 4][$random->getInt(0, 2)],
            lineWidth: [0, 30, 80][$random->getInt(0, 2)],
            indentSequences: $random->getInt(0, 1) === 1,
            collectionStyle: CollectionStyle::cases()[$random->getInt(0, 2)],
            defaultStringStyle: [ScalarStyle::Plain, ScalarStyle::SingleQuoted, ScalarStyle::DoubleQuoted, ScalarStyle::Literal, ScalarStyle::Folded][$random->getInt(0, 4)],
            flowCollectionPadding: $random->getInt(0, 1) === 1,
            trailingComma: $random->getInt(0, 1) === 1,
        );
    }
}
