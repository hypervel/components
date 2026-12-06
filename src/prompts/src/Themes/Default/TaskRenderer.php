<?php

declare(strict_types=1);

namespace Hypervel\Prompts\Themes\Default;

use Hypervel\Prompts\Concerns\HasSpinner;
use Hypervel\Prompts\Task;
use Symfony\Component\Console\Formatter\OutputFormatter;

use function array_slice;
use function count;
use function str_repeat;
use function strlen;

class TaskRenderer extends Renderer
{
    use HasSpinner;

    /**
     * Render the task.
     */
    public function __invoke(Task $task): string
    {
        $maxWidth = $task->terminal()->cols() - 6;
        $labelMaxWidth = $maxWidth - 3;
        $leadPadding = str_repeat(' ', 3);
        $stableLineMaxWidth = $maxWidth - strlen($leadPadding) - 2;

        $stableMessages = array_slice($task->stableMessages, -$task->maxStableMessages);

        // Static tasks also collect stable messages, so a kept summary takes precedence over the static frame.
        if ($task->finished && $task->keepSummary && count($stableMessages) > 0) {
            $this->line(" {$this->cyan('•')} {$this->truncate($task->label, $labelMaxWidth)}");

            foreach ($stableMessages as $stableMessage) {
                $this->line($leadPadding . $this->stableMessageSymbol($stableMessage['type']) . ' ' . $this->truncate($stableMessage['message'], $stableLineMaxWidth));
            }

            $this->newLine();

            return (string) $this;
        }

        if ($task->static) {
            return (string) $this->line(" {$this->cyan($this->staticFrame)} {$this->truncate($task->label, $maxWidth)}");
        }

        $task->interval = $this->interval;

        $this->line(" {$this->cyan($this->spinnerFrame($task->count))} {$this->truncate($task->label, $labelMaxWidth)}");

        if ($task->subLabel !== null && $task->subLabel !== '') {
            $this->line($leadPadding . $this->dim($this->truncate($task->subLabel, $stableLineMaxWidth)));
        }

        foreach ($stableMessages as $stableMessage) {
            $this->line($leadPadding . $this->stableMessageSymbol($stableMessage['type']) . ' ' . $this->truncate($stableMessage['message'], $stableLineMaxWidth));
        }

        if (count($task->stableMessages) > 0 || count($task->logs) > 0) {
            $this->line($this->gray(' ' . str_repeat('─', $maxWidth)));
        } else {
            $this->newLine();
        }

        $logs = array_slice($task->logs, -$task->limit);

        foreach ($logs as $log) {
            $this->line(' ' . $this->dim(OutputFormatter::escape($log)));
        }

        $remaining = $task->limit - count($task->logs);

        while ($remaining > 0) {
            $this->line('');
            --$remaining;
        }

        return (string) $this;
    }

    /**
     * Render a stable message symbol.
     */
    protected function stableMessageSymbol(string $type): string
    {
        return match ($type) {
            'success' => $this->green('✔'),
            'error' => $this->red('✘'),
            'warning' => $this->yellow('⚠'),
            default => '',
        };
    }
}
