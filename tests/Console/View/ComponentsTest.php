<?php

declare(strict_types=1);

namespace Hypervel\Tests\Console\View;

use Generator;
use Hypervel\Console\OutputStyle;
use Hypervel\Console\View\Components\Alert;
use Hypervel\Console\View\Components\AskWithCompletion;
use Hypervel\Console\View\Components\BulletList;
use Hypervel\Console\View\Components\Choice;
use Hypervel\Console\View\Components\Confirm;
use Hypervel\Console\View\Components\Error;
use Hypervel\Console\View\Components\Info;
use Hypervel\Console\View\Components\Mutators\EnsureRelativePaths;
use Hypervel\Console\View\Components\Success;
use Hypervel\Console\View\Components\Task;
use Hypervel\Console\View\Components\TwoColumnDetail;
use Hypervel\Console\View\Components\Warn;
use Hypervel\Console\View\TaskResult;
use Hypervel\Foundation\Application;
use Hypervel\Tests\Console\Concerns\CreatesAnsweredOutputStyles;
use Hypervel\Tests\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use JMac\Testing\Matching\Argument;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Question\Question;
use UnexpectedValueException;

use function explode;
use function mb_strwidth;

class ComponentsTest extends TestCase
{
    use CreatesAnsweredOutputStyles;
    use VerifiesDoubles;

    public function testAlert(): void
    {
        $output = new BufferedOutput;

        (new Alert($output))->render('The application is in the [production] environment');

        $this->assertStringContainsString(
            'THE APPLICATION IS IN THE [PRODUCTION] ENVIRONMENT.',
            $output->fetch()
        );
    }

    public function testBulletList(): void
    {
        $output = new BufferedOutput;

        (new BulletList($output))->render([
            'ls -la',
            'php artisan inspire',
        ]);

        $output = $output->fetch();

        $this->assertStringContainsString('⇂ ls -la', $output);
        $this->assertStringContainsString('⇂ php artisan inspire', $output);
    }

    public function testSuccess(): void
    {
        $output = new BufferedOutput;

        (new Success($output))->render('The application is in the [production] environment');

        $this->assertStringContainsString('SUCCESS  The application is in the [production] environment.', $output->fetch());
    }

    public function testError(): void
    {
        $output = new BufferedOutput;

        (new Error($output))->render('The application is in the [production] environment');

        $this->assertStringContainsString('ERROR  The application is in the [production] environment.', $output->fetch());
    }

    public function testInfo(): void
    {
        $output = new BufferedOutput;

        (new Info($output))->render('The application is in the [production] environment');

        $this->assertStringContainsString('INFO  The application is in the [production] environment.', $output->fetch());
    }

    #[DataProvider('relativePathMessages')]
    public function testRelativePathsPreserveOtherPathsAndUrls(string $message, string $expected): void
    {
        new Application('/app');

        $this->assertSame($expected, (new EnsureRelativePaths)($message));
    }

    /**
     * Return messages and their expected relative paths.
     */
    public static function relativePathMessages(): array
    {
        return [
            'bracketed absolute path' => ['File [/app/config/app.php]', 'File [config/app.php]'],
            'caller-written markup' => ['<fg=yellow>/app/x.php</>', '<fg=yellow>x.php</>'],
            'nested app directory' => ['/app/app/Models/User.php', 'app/Models/User.php'],
            'already relative path' => ['modules/app/config.php', 'modules/app/config.php'],
            'Unicode parent directory' => ['/café/app/config.php', '/café/app/config.php'],
            'service URL' => ['http://app/login', 'http://app/login'],
            'URL path' => ['https://example.com/app/dashboard', 'https://example.com/app/dashboard'],
            'editor URL query' => ['phpstorm://open?file=/app/Models/User.php&line=1', 'phpstorm://open?file=/app/Models/User.php&line=1'],
            'file URI' => ['file:/app/x.php', 'file:/app/x.php'],
            'no application path' => ['Finished successfully', 'Finished successfully'],
        ];
    }

    public function testConfirm(): void
    {
        $result = (new Confirm($this->outputStyleWithAnswer('')))->render('Question?');
        $this->assertFalse($result);

        $result = (new Confirm($this->outputStyleWithAnswer('')))->render('Question?', true);
        $this->assertTrue($result);
    }

    public function testChoice(): void
    {
        $result = (new Choice($this->outputStyleWithAnswer('a')))->render('Question?', ['a', 'b']);
        $this->assertSame('a', $result);
    }

    public function testAskWithCompletionAcceptsGeneratorValues(): void
    {
        $output = Double::for(OutputStyle::class)->strict();

        $output->expects('askQuestion')
            ->with(Argument::capture($question))
            ->returns('b');

        $choices = (function (): Generator {
            yield 'a';
            yield 'b';
        })();

        $result = (new AskWithCompletion($output))->render('Question?', $choices);

        $this->assertSame('b', $result);
        $this->assertInstanceOf(Question::class, $question);
        $this->assertSame(['a', 'b'], $question->getAutocompleterValues());
    }

    public function testTask(): void
    {
        $output = new BufferedOutput;

        (new Task($output))->render('My task', fn (): TaskResult => TaskResult::Success);
        $result = $output->fetch();
        $this->assertStringContainsString('My task', $result);
        $this->assertStringContainsString('DONE', $result);

        (new Task($output))->render('My task', fn (): TaskResult => TaskResult::Failure);
        $result = $output->fetch();
        $this->assertStringContainsString('My task', $result);
        $this->assertStringContainsString('FAIL', $result);

        (new Task($output))->render('My task', fn (): bool => false);
        $this->assertStringContainsString('FAIL', $output->fetch());

        (new Task($output))->render('My task', fn (): TaskResult => TaskResult::Skipped);
        $result = $output->fetch();
        $this->assertStringContainsString('My task', $result);
        $this->assertStringContainsString('SKIPPED', $result);
    }

    public function testTaskRejectsAnExitCodeAsAResult(): void
    {
        $output = new BufferedOutput;
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('TaskResult, bool or nothing');

        try {
            (new Task($output))->render('My task', fn (): int => 2);
        } finally {
            $this->assertStringEndsWith('FAIL' . PHP_EOL, $output->fetch());
        }
    }

    public function testTaskAlignsMultibyteDescriptions(): void
    {
        $output = new BufferedOutput;

        (new Task($output))->render('Synchronizing users');
        (new Task($output))->render('ユーザーを同期');

        [$ascii, $multibyte] = explode(PHP_EOL, $output->fetch());

        $this->assertSame(mb_strwidth($ascii), mb_strwidth($multibyte));
    }

    public function testTwoColumnDetail(): void
    {
        $output = new BufferedOutput;

        (new TwoColumnDetail($output))->render('First', 'Second');
        $result = $output->fetch();
        $this->assertStringContainsString('First', $result);
        $this->assertStringContainsString('Second', $result);

        (new TwoColumnDetail($output))->render(42, 1.5);
        $result = $output->fetch();
        $this->assertStringContainsString('42', $result);
        $this->assertStringContainsString('1.5', $result);

        (new TwoColumnDetail($output))->render('Enabled', true);
        $this->assertStringContainsString('1', $output->fetch());
    }

    public function testTwoColumnDetailPreservesTrailingPunctuationInValue(): void
    {
        $output = new BufferedOutput;

        (new TwoColumnDetail($output))->render('Key', 'value!');
        $result = $output->fetch();
        $this->assertStringContainsString('value!', $result);
    }

    public function testWarn(): void
    {
        $output = new BufferedOutput;

        (new Warn($output))->render('The application is in the [production] environment');

        $this->assertStringContainsString('WARN  The application is in the [production] environment.', $output->fetch());
    }
}
