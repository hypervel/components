<?php

declare(strict_types=1);

namespace Hypervel\Tests\Validation;

use Closure;
use Hypervel\Contracts\Validation\ParameterizedRule;
use Hypervel\Contracts\Validation\ValidationRule;
use Hypervel\Http\UploadedFile;
use Hypervel\Support\Arr;
use Hypervel\Support\Str;
use Hypervel\Testbench\TestCase;
use Hypervel\Translation\ArrayLoader;
use Hypervel\Translation\Translator;
use Hypervel\Validation\Rule;
use Hypervel\Validation\Rules\Concerns\FormatsParameters;
use Hypervel\Validation\Rules\File;
use Hypervel\Validation\Rules\ImageFile;
use Hypervel\Validation\Validator;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

use function is_object;
use function stream_get_meta_data;
use function tmpfile;

#[RequiresPhpExtension('gd')]
class ValidationImageFileRuleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->singleton('translator', function () {
            return new Translator(
                new ArrayLoader,
                'en'
            );
        });
    }

    public function testDimensions(): void
    {
        $this->fails(
            File::image()->dimensions(Rule::dimensions()->width(100)->height(100)),
            UploadedFile::fake()->image('foo.png', 101, 101),
            ['validation.dimensions'],
        );

        $this->passes(
            File::image()->dimensions(Rule::dimensions()->width(100)->height(100)),
            UploadedFile::fake()->image('foo.png', 100, 100),
        );
    }

    public function testDimensionsWithCustomImageSizeMethod(): void
    {
        $stream = tmpfile(); // To prevent PHP from deleting the temp file early.
        $path = stream_get_meta_data($stream)['uri'];

        $this->fails(
            File::image()->dimensions(Rule::dimensions()->width(100)->height(100)),
            new UploadedFileWithCustomImageSizeMethod($path, 'foo.png'),
            ['validation.dimensions'],
        );

        $this->passes(
            File::image()->dimensions(Rule::dimensions()->width(200)->height(200)),
            new UploadedFileWithCustomImageSizeMethod($path, 'foo.png'),
        );
    }

    public function testDimensionWithTheRatioMethod(): void
    {
        $this->fails(
            File::image()->dimensions(Rule::dimensions()->ratio(1)),
            UploadedFile::fake()->image('foo.png', 105, 100),
            ['validation.dimensions'],
        );

        $this->passes(
            File::image()->dimensions(Rule::dimensions()->ratio(1)),
            UploadedFile::fake()->image('foo.png', 100, 100),
        );
    }

    public function testDimensionWithTheMinRatioMethod(): void
    {
        $this->passes(
            File::image()->dimensions(Rule::dimensions()->minRatio(1 / 2)),
            UploadedFile::fake()->image('foo.png', 100, 100),
        );

        $this->passes(
            File::image()->dimensions(Rule::dimensions()->minRatio(2 / 3)),
            UploadedFile::fake()->image('foo.png', 200, 300),
        );

        $this->fails(
            File::image()->dimensions(Rule::dimensions()->minRatio(1 / 2)),
            UploadedFile::fake()->image('foo.png', 100, 300),
            ['validation.dimensions'],
        );
    }

    public function testDimensionWithTheMaxRatioMethod(): void
    {
        $this->passes(
            File::image()->dimensions(Rule::dimensions()->maxRatio(1 / 2)),
            UploadedFile::fake()->image('foo.png', 100, 300),
        );

        $this->passes(
            File::image()->dimensions(Rule::dimensions()->maxRatio(1 / 3)),
            UploadedFile::fake()->image('foo.png', 100, 300),
        );

        $this->fails(
            File::image()->dimensions(Rule::dimensions()->maxRatio(1 / 2)),
            UploadedFile::fake()->image('foo.png', 100, 100),
            ['validation.dimensions'],
        );
    }

    public function testDimensionWithTheRatioBetweenMethod(): void
    {
        $this->fails(
            File::image()->dimensions(Rule::dimensions()->ratioBetween(1 / 3, 1 / 2)),
            UploadedFile::fake()->image('foo.png', 100, 100),
            ['validation.dimensions'],
        );

        $this->passes(
            File::image()->dimensions(Rule::dimensions()->ratioBetween(1 / 3, 1 / 2)),
            UploadedFile::fake()->image('foo.png', 100, 200),
        );
    }

    public function testDefaultReturnsImageFileInstance(): void
    {
        $this->assertInstanceOf(ImageFile::class, ImageFile::default());

        $this->fails(
            ImageFile::default(),
            UploadedFile::fake()->createWithContent('foo.txt', 'Hello World!'),
            ['validation.image'],
        );

        $this->passes(
            ImageFile::default(),
            UploadedFile::fake()->image('foo.png'),
        );
    }

    public function testDimensionsWithSvg(): void
    {
        $svg = new UploadedFile(__DIR__ . '/Fixtures/image.svg', 'image.svg', 'image/svg+xml', null, true);

        $this->fails(
            File::image()->dimensions(Rule::dimensions()->maxWidth(1)->maxHeight(1)),
            $svg,
            ['validation.image', 'validation.dimensions'],
        );

        $this->passes(
            File::image(true)->dimensions(Rule::dimensions()->maxWidth(1)->maxHeight(1)),
            $svg,
        );

        $this->passes(['image:allow_svg', (new File)->rules(Rule::dimensions()->maxWidth(1))], $svg);
        $this->passes([File::image(allowSvg: true), Rule::dimensions()->maxWidth(1)], $svg);
        $this->passes([Rule::dimensions()->maxWidth(1), File::types(['svg'])], $svg);
        $this->passes([Rule::dimensions()->maxWidth(1), (new File)->rules(Str::of('mimes:svg'))], $svg);
        $this->passes([Rule::dimensions()->maxWidth(1), ['mimes', Str::of('svg')]], $svg);
        $this->passes([Rule::dimensions()->maxWidth(1), ['mimetypes', Str::of('image/svg+xml')]], $svg);

        $this->passes(
            File::types(['svg'])->rules(Rule::dimensions()->maxWidth(1)->maxHeight(1)),
            $svg,
        );

        $this->fails(
            File::types(['png'])->rules(Rule::dimensions()->maxWidth(1)->maxHeight(1)),
            $svg,
            ['validation.mimes', 'validation.dimensions'],
        );
    }

    public function testDimensionsRecognizesFileRulePresetsWithoutRunningCustomValidation(): void
    {
        $svg = new UploadedFile(__DIR__ . '/Fixtures/image.svg', 'image.svg', 'image/svg+xml', null, true);
        $dimensions = Rule::dimensions()->maxWidth(1);

        $preset = new class(true) extends ImageFile {};
        $this->passes([$dimensions, $preset], $svg);

        $custom = new class(true) extends ImageFile {
            public int $builds = 0;

            protected function buildValidationRules(): array
            {
                ++$this->builds;
                return parent::buildValidationRules();
            }
        };

        $this->fails(['bail', $dimensions, $custom], $svg, ['validation.dimensions']);
        $this->assertSame(0, $custom->builds);

        $validationRule = new class(true) extends ImageFile implements ValidationRule {
            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
                $fail('This upload is unavailable.');
            }
        };

        $this->fails(['bail', $dimensions, (new File)->rules([$validationRule])], $svg, ['validation.dimensions']);
    }

    public function testDimensionsLeavesDataDependentFileRulesUntilValidation(): void
    {
        $fileRule = new class extends File {
            protected array $allowedMimetypes {
                get => $this->data['kind'] === 'diagram' ? ['svg'] : ['png'];
            }
        };
        $svg = new UploadedFile(__DIR__ . '/Fixtures/image.svg', 'diagram.svg', 'image/svg+xml', null, true);
        $validator = new Validator($this->app->make('translator'), ['kind' => 'diagram', 'upload' => $svg], [
            'upload' => [Rule::dimensions()->maxWidth(1), $fileRule, 'mimes:svg'],
        ]);

        $this->assertTrue($validator->passes());
    }

    public function testDimensionsReadsTheCapturedSvgDeclaration(): void
    {
        $rule = new class implements ParameterizedRule {
            use FormatsParameters;

            public int $exports = 0;

            public function toArray(): array
            {
                ++$this->exports;
                return ['mimes', 'svg'];
            }
        };
        $svg = new UploadedFile(__DIR__ . '/Fixtures/image.svg', 'image.svg', 'image/svg+xml', null, true);
        $this->passes([Rule::dimensions()->maxWidth(1), $rule], $svg);
        $this->assertSame(1, $rule->exports);

        $this->passes([Rule::dimensions()->maxWidth(1), (new File)->rules([$rule])], $svg);
        $this->assertSame(2, $rule->exports);
    }

    public function testNestedDimensionsReadsOnlyTheMatchingAttributesFileRules(): void
    {
        $svg = new UploadedFile(__DIR__ . '/Fixtures/image.svg', 'image.svg', 'image/svg+xml', null, true);
        $calls = 0;
        $optional = Rule::requiredIf(static function () use (&$calls): bool {
            ++$calls;
            return false;
        });
        $validator = new Validator($this->app->make('translator'), ['uploads' => [$svg], 'other' => $svg], [
            'uploads.*' => [(new File)->rules(Rule::dimensions()->maxWidth(1)), (new File)->rules([$optional, 'image:allow_svg'])],
            'other' => [File::default()->extensions(['svg']), Rule::dimensions()->maxWidth(1)],
        ]);

        $this->assertSame(['other' => ['validation.dimensions']], $validator->errors()->toArray());
        $this->assertSame(1, $calls);
    }

    protected function fails($rule, $values, $messages)
    {
        $this->assertValidationRules($rule, $values, false, $messages);
    }

    protected function assertValidationRules($rule, $values, $result, $messages)
    {
        $values = Arr::wrap($values);

        foreach ($values as $value) {
            $v = new Validator(
                $this->app->make('translator'),
                ['my_file' => $value],
                ['my_file' => is_object($rule) ? clone $rule : $rule]
            );

            $this->assertSame($result, $v->passes());

            $this->assertSame(
                $result ? [] : ['my_file' => $messages],
                $v->messages()->toArray()
            );
        }
    }

    protected function passes($rule, $values)
    {
        $this->assertValidationRules($rule, $values, true, []);
    }
}

class UploadedFileWithCustomImageSizeMethod extends UploadedFile
{
    public function isValid(): bool
    {
        return true;
    }

    public function guessExtension(): ?string
    {
        return 'png';
    }

    public function dimensions(): ?array
    {
        return [200, 200];
    }
}
