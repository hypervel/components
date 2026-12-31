<?php

declare(strict_types=1);

namespace Hypervel\Tests\Support;

use Dotenv\Dotenv;
use Hypervel\Filesystem\Filesystem;
use Hypervel\Support\Env;
use Hypervel\Support\EnvFile;
use Hypervel\Support\EnvTemplate;
use Hypervel\Testing\ParallelTesting;
use Hypervel\Tests\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

use function file_get_contents;
use function file_put_contents;
use function implode;

class EnvFileTest extends TestCase
{
    protected string $tempDirectory;

    protected string $envPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDirectory = ParallelTesting::tempDir('SupportEnvFileTest');
        (new Filesystem)->deleteDirectory($this->tempDirectory);
        mkdir($this->tempDirectory, 0777, true);

        $this->envPath = $this->tempDirectory . '/.env';
        file_put_contents($this->envPath, 'APP_NAME=old');
        chmod($this->envPath, 0640);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempDirectory);

        parent::tearDown();
    }

    public function testNamesAreLiteralAndReferencesCountAsValues(): void
    {
        file_put_contents($this->envPath, "SENTRYAKEY=true\nCOPY=\"\${OTHER}\"\n");
        $file = new EnvFile(new Filesystem, $this->envPath);
        $this->assertFalse($file->hasValue('SENTRY.KEY'));
        $this->assertTrue($file->hasValue('COPY'));

        file_put_contents($this->envPath, "SENTRY.KEY=true\n");
        $this->assertTrue((new EnvFile(new Filesystem, $this->envPath))->hasValue('SENTRY.KEY'));
    }

    #[TestWith(["\n"])]
    #[TestWith(["\r\n"])]
    public function testNewGroupsKeepBlankSeparatorsAndTheFinalNewline(string $newline): void
    {
        file_put_contents($this->envPath, 'APP_NAME=demo' . $newline);
        Env::writeVariables(['DB_HOST' => 'local', 'LOG_LEVEL' => 'info'], $this->envPath);

        $this->assertSame(implode($newline, ['APP_NAME=demo', '', 'DB_HOST=local', '', 'LOG_LEVEL=info', '']), file_get_contents($this->envPath));
    }

    #[TestWith(['APP-NAME'])]
    #[TestWith(['export APP_KEY'])]
    public function testInvalidNameLeavesTheWholeFileUntouched(string $key): void
    {
        try {
            Env::writeVariables(['APP_NAME' => 'changed', $key => 'secret'], $this->envPath, overwrite: true);
            $this->fail('Expected the invalid variable name to be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Invalid environment variable name', $exception->getMessage());
        }

        $this->assertSame('APP_NAME=old', file_get_contents($this->envPath));
    }

    public function testWriteVariableReplacesTheFileAndPreservesItsMode(): void
    {
        Env::writeVariable('APP_NAME', 'new', $this->envPath, overwrite: true);

        $this->assertSame('APP_NAME=new', file_get_contents($this->envPath));
        $this->assertSame(0640, fileperms($this->envPath) & 0777);
    }

    public function testWriteVariablesQuotesPunctuationOutsideTheAlphanumericRange(): void
    {
        Env::writeVariables(['APP_NAME' => 'name_with_underscore'], $this->envPath, overwrite: true);

        $this->assertSame('APP_NAME="name_with_underscore"', file_get_contents($this->envPath));
    }

    public function testWritingScalarsPreservesLiteralTextAndBooleanValues(): void
    {
        $literal = "O'Reilly \"\\path\" \${APP_NAME}\n\r\f\t\v";
        Env::writeVariables([
            'LITERAL' => $literal,
            'ENABLED' => true,
            'DISABLED' => false,
            'RATIO' => 1.5,
        ], $this->envPath);

        $parsed = Dotenv::parse((string) file_get_contents($this->envPath));
        $this->assertSame($literal, $parsed['LITERAL']);
        $this->assertSame('true', $parsed['ENABLED']);
        $this->assertSame('false', $parsed['DISABLED']);
        $this->assertSame('1.5', $parsed['RATIO']);
    }

    public function testOverwritingCanSwitchBetweenLiteralAndTemplateWithTheSameText(): void
    {
        $text = '${APP_NAME}';
        file_put_contents($this->envPath, "APP_NAME=Hypervel\nCOPY='{$text}'");

        Env::writeVariable('COPY', new EnvTemplate($text), $this->envPath, overwrite: true);
        $this->assertSame('Hypervel', Dotenv::parse((string) file_get_contents($this->envPath))['COPY']);

        Env::writeVariable('COPY', $text, $this->envPath, overwrite: true);
        $this->assertSame($text, Dotenv::parse((string) file_get_contents($this->envPath))['COPY']);
    }

    public function testMovingTheFirstAssignmentKeepsTheUtf8ByteOrderMarkAtTheStart(): void
    {
        file_put_contents($this->envPath, "\u{FEFF}export COPY=old\r\nHOST=old\r\n");

        Env::writeVariables([
            'HOST' => 'local',
            'COPY' => new EnvTemplate('${HOST}'),
        ], $this->envPath, overwrite: true);

        $this->assertSame("\u{FEFF}HOST=local\r\nexport COPY=\"\${HOST}\"\r\n", file_get_contents($this->envPath));
        $this->assertSame('local', Dotenv::createArrayBacked($this->tempDirectory)->load()['COPY']);
    }

    public function testMovingATemplateCannotBreakAnExistingReference(): void
    {
        $original = implode("\n", [
            'VITE_HOST=old.example.test',
            'COPY="préfixe-${VITE_HOST}"',
            'URL="${COPY}/app"',
            'COPY=other',
            'HOST=localhost',
        ]);
        file_put_contents($this->envPath, $original);

        try {
            Env::writeVariables(['PORT' => 8080, 'VITE_HOST' => new EnvTemplate('${HOST}')], $this->envPath, overwrite: true);
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('VITE_HOST', $exception->getMessage());
            $this->assertStringContainsString('COPY', $exception->getMessage());
            $this->assertSame($original, file_get_contents($this->envPath));
            return;
        }

        $this->fail('The move would break COPY.');
    }

    public function testWriteVariablesPlacesReferencesAfterLaterDefinitions(): void
    {
        file_put_contents($this->envPath, implode(PHP_EOL, [
            'APP_NAME=Hypervel',
            'REVERB_PORT=8080',
            'REVERB_HOST=old.example.test',
            '',
            'VITE_APP_NAME="${APP_NAME}"',
            'export VITE_REVERB_URL=',
            'LITERAL=\'${VITE_REVERB_URL}\'',
            '',
            'REVERB_HOST=ws.example.test',
            'SOCKET_URL="${VITE_REVERB_URL}/app"',
        ]));

        Env::writeVariables([
            'VITE_COPY' => new EnvTemplate('${APP_NAME}'),
            'VITE_LITERAL' => 'say "hi" ${REVERB_HOST}',
            'VITE_REVERB_URL' => new EnvTemplate('wss://${REVERB_HOST}:${REVERB_PORT}'),
        ], $this->envPath);

        $contents = (string) file_get_contents($this->envPath);
        $this->assertStringContainsString(implode(PHP_EOL, [
            'VITE_APP_NAME="${APP_NAME}"',
            'VITE_COPY="${APP_NAME}"',
            'VITE_LITERAL="say \"hi\" \${REVERB_HOST}"',
        ]), $contents);
        $this->assertStringContainsString(implode(PHP_EOL, [
            'REVERB_HOST=ws.example.test',
            'export VITE_REVERB_URL="wss://${REVERB_HOST}:${REVERB_PORT}"',
            'SOCKET_URL="${VITE_REVERB_URL}/app"',
        ]), $contents);

        $parsed = Dotenv::parse($contents);
        $this->assertSame('Hypervel', $parsed['VITE_COPY']);
        $this->assertSame('say "hi" ${REVERB_HOST}', $parsed['VITE_LITERAL']);
        $this->assertSame('wss://ws.example.test:8080', $parsed['VITE_REVERB_URL']);
        $this->assertSame('wss://ws.example.test:8080/app', $parsed['SOCKET_URL']);
    }

    #[DataProvider('existingAssignmentProvider')]
    public function testWritersUpdateTheAssignmentTheLoaderUses(array $lines, string $value, bool $overwrite, array $expected): void
    {
        $writers = [
            function () use ($value, $overwrite): void {
                Env::writeVariable('APP_NAME', $value, $this->envPath, $overwrite);
            },
            function () use ($value, $overwrite): void {
                Env::writeVariables(['APP_NAME' => $value], $this->envPath, $overwrite);
            },
        ];

        foreach ($writers as $write) {
            file_put_contents($this->envPath, implode(PHP_EOL, $lines));

            $write();

            $this->assertSame(implode(PHP_EOL, $expected), file_get_contents($this->envPath));
        }
    }

    /**
     * Provide existing assignments and the file contents expected after writing APP_NAME.
     *
     * @return array<string, array{list<string>, string, bool, list<string>}>
     */
    public static function existingAssignmentProvider(): array
    {
        return [
            'spaced assignment is overwritten in place' => [
                ['APP_NAME = old', 'APP_ENV=local'],
                'new',
                true,
                ['APP_NAME=new', 'APP_ENV=local'],
            ],
            'spaced assignment is kept without overwrite' => [
                ['APP_NAME = old', 'APP_ENV=local'],
                'new',
                false,
                ['APP_NAME = old', 'APP_ENV=local'],
            ],
            'exported assignment keeps its prefix' => [
                ['export APP_NAME=old'],
                'new',
                true,
                ['export APP_NAME=new'],
            ],
            'quoted name' => [
                ['"APP_NAME"=old'],
                'new',
                true,
                ['APP_NAME=new'],
            ],
            'last duplicate is replaced' => [
                ['APP_NAME=new', 'APP_NAME=old'],
                'new',
                true,
                ['APP_NAME=new', 'APP_NAME=new'],
            ],
            'literal empty value is filled without overwrite' => [
                ['APP_NAME=""'],
                'new',
                false,
                ['APP_NAME=new'],
            ],
            'value with a reference is kept without overwrite' => [
                ['APP_NAME="${OTHER}"'],
                'new',
                false,
                ['APP_NAME="${OTHER}"'],
            ],
            'assignment-like text inside a multiline value' => [
                ['APP_CERT="-----BEGIN-----', 'APP_NAME=inside', '-----END-----"', 'DB_HOST=localhost'],
                'new',
                true,
                ['APP_CERT="-----BEGIN-----', 'APP_NAME=inside', '-----END-----"', 'APP_NAME=new', 'DB_HOST=localhost'],
            ],
            'multiline value is replaced entirely' => [
                ['APP_NAME="first', 'second"', 'APP_ENV=local'],
                'new',
                true,
                ['APP_NAME=new', 'APP_ENV=local'],
            ],
        ];
    }
}
