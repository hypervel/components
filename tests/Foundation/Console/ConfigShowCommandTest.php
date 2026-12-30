<?php

declare(strict_types=1);

namespace Hypervel\Tests\Foundation\Console;

use Hypervel\Foundation\Console\ConfigShowCommand;
use Hypervel\Support\Facades\Artisan;
use Hypervel\Tests\Support\Fixtures\TestEnum;
use Hypervel\Tests\Support\Fixtures\TestIntegerBackedEnum;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

use function getenv;
use function putenv;

class ConfigShowCommandTest extends \Hypervel\Testbench\TestCase
{
    protected string|false $previousColumns = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousColumns = getenv('COLUMNS');
        putenv('COLUMNS=64');
    }

    protected function tearDown(): void
    {
        if ($this->previousColumns === false) {
            putenv('COLUMNS');
        } else {
            putenv("COLUMNS={$this->previousColumns}");
        }

        parent::tearDown();
    }

    public function testDisplayConfig(): void
    {
        config()->set('test', [
            'string' => 'Test',
            'int' => 1,
            'float' => 1.2,
            'boolean' => true,
            'null' => null,
            'array' => [
                ConfigShowCommand::class,
            ],
            'empty_array' => [],
            'assoc_array' => ['foo' => 'bar'],
            'class' => new stdClass,
            'mode' => TestEnum::A,
        ]);

        $this->artisan(ConfigShowCommand::class, ['config' => 'test'])
            ->assertSuccessful()
            ->assertLinesInOrder([
                '  test .......................................................  ',
                '  string ................................................ Test  ',
                '  int ...................................................... 1  ',
                '  float .................................................. 1.2  ',
                '  boolean ............................................... true  ',
                '  null .................................................. null  ',
                '  array ⇁ 0 .... Hypervel\Foundation\Console\ConfigShowCommand  ',
                '  empty_array ............................................. []  ',
                '  assoc_array ⇁ foo ...................................... bar  ',
                '  class ............................................. stdClass  ',
            ])
            ->assertOutputContains(TestEnum::class . '::A');
    }

    public function testDisplayNestedConfigItems(): void
    {
        config()->set('test', [
            'nested' => [
                'foo' => 'bar',
            ],
        ]);

        $this->artisan(ConfigShowCommand::class, ['config' => 'test.nested'])
            ->assertSuccessful()
            ->assertLinesInOrder([
                '  test.nested ................................................  ',
                '  foo .................................................... bar  ',
            ]);
    }

    public function testDisplaySingleValue(): void
    {
        config()->set('foo', 'bar');

        $this->artisan(ConfigShowCommand::class, ['config' => 'foo'])
            ->assertSuccessful()
            ->assertLine('  foo .................................................... bar  ');
    }

    public function testDisplayErrorIfConfigDoesNotExist(): void
    {
        $this->artisan(ConfigShowCommand::class, ['config' => 'invalid'])
            ->assertFailed();
    }

    #[DataProvider('jsonValues')]
    public function testJsonPreservesTheSelectedValue(mixed $value): void
    {
        config()->set('test.selected', $value);

        $result = $this->artisan(ConfigShowCommand::class, [
            'config' => 'test.selected',
            '--json' => true,
        ])->assertSuccessful();
        $this->assertSame($value, $result->json());
    }

    /**
     * Provide configuration values whose JSON types must be preserved.
     */
    public static function jsonValues(): array
    {
        return [
            'section' => [['nested' => ['enabled' => false, 'count' => 3, 'ratio' => 1.5, 'optional' => null]]],
            'string with console markup' => ['<info>value</info>'],
            'boolean' => [false],
            'null' => [null],
            'empty array' => [[]],
        ];
    }

    public function testShowsUnitNamesAndBackingValuesInJson(): void
    {
        config(['app.modes' => ['nested' => [TestEnum::A, TestIntegerBackedEnum::Zero]]]);

        $result = $this->artisan('config:show', ['config' => 'app.modes', '--json' => true])->assertSuccessful();
        $this->assertSame(['nested' => ['A', 0]], $result->json());
    }

    public function testJsonFailsForMissingConfiguration(): void
    {
        $this->artisan(ConfigShowCommand::class, ['config' => 'invalid', '--json' => true])
            ->assertFailed();
    }

    public function testJsonReportsEncodingFailures(): void
    {
        config()->set('test.value', "\xB1");

        $this->expectException(JsonException::class);

        Artisan::call(ConfigShowCommand::class, ['config' => 'test.value', '--json' => true]);
    }
}
