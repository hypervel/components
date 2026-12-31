# Console Tests

Use `$this->artisan()` in an application or Testbench test to run an [Artisan command](/docs/{{version}}/artisan) and check its result.

## Key rules

- Each call runs immediately. Keep its `Hypervel\Testing\CommandResult` to check several outcomes without repeating side effects. PHP warns if you discard it.
- Check the exit code explicitly. A nonzero exit returns a result. A `PromptValidationException` returns exit code 1. Other unhandled exceptions propagate.
- Only discard a result with `(void) $this->artisan(...)` when the call itself is expected to throw. An exit assertion could satisfy the test by throwing its own exception.
- Supply interactive answers before the call. To test the real non-interactive defaults, use `call()` on the `Hypervel\Contracts\Console\Kernel` instance with `--no-interaction` and a `Symfony\Component\Console\Output\BufferedOutput` for capture.

## Check status and output

Pass arguments by name and prefix options with `--`. Assertions return the same result.

```php
config()->set('reports.limit', 25);

$result = $this->artisan('config:show', ['config' => 'reports.limit', '--json' => true]);
$this->assertSame(25, $result->assertSuccessful()->json());
```

| Check | Method |
| --- | --- |
| Zero or nonzero exit | `assertSuccessful()`, `assertFailed()` |
| Specific status | `assertExitCode($code)`, `assertNotExitCode($code)` |
| Any output or none | `assertHasOutput()`, `assertNoOutput()` |
| Nonempty substring | `assertOutputContains($text)`, `assertOutputMissing($text)` |
| Whole line including whitespace | `assertLine($line)`, `assertMissingLine($line)` |
| Ordered lines, allowing gaps | `assertLinesInOrder(['Start', 'Done'])`. Repeated entries require separate lines. |
| Console table | `assertTable($headers, $rows)` matches the rendered table as one block. Other output can precede or follow it. |
| Styled [Prompts](/docs/{{version}}/prompts) output | `assertPromptsInfo()`, `assertPromptsWarning()`, `assertPromptsError()`, `assertPromptsAlert()`, `assertPromptsIntro()`, `assertPromptsOutro()` take the message. Use `assertPromptsTable($headers, $rows)` for a Prompts table. |

Read the integer status with `exitCode()` and the full text with `output()`. Each `json()` call decodes the output, preserves scalars and null, maps objects to arrays and throws `JsonException` on invalid JSON.

## Script prompts with ConsoleInput

Match each question exactly in the order asked. Missing, mismatched and unused answers fail the test.

```php
use Hypervel\Testing\ConsoleInput;

$input = (new ConsoleInput)
    ->answer('Report name?', 'Sales')
    ->choice('Format?', 'csv', ['csv', 'json'])
    ->confirm('Publish?', true);

$this->artisan('reports:publish', input: $input)
    ->assertSuccessful()
    ->assertLine('Sales.csv published');
```

- Use `confirm()` with an explicit boolean answer for confirmations.
- Both `answer()` and `choice()` check menu selections. Supply the exact value for a list or the key as a string for a map. Multiselect takes a list of selections, or `[]` for no selection.
- For sparse integer keys, supply the value for `$this->choice()` and the key as a string for `$this->components->choice()` or Prompts.
- Use `choice()` to also check the offered options. Pass `strict: true` to check list order. Suggestions allow free text.
- For search, script two answers with the same label. Use `answer()` for the search text, then `choice()` for the selection and matching options.

## Observe command events

Add the `Hypervel\Foundation\Testing\WithConsoleEvents` trait to the test class to receive `CommandStarting` and `CommandFinished` from `Hypervel\Console\Events`. Tests skip this forwarding by default.
