<?php

declare(strict_types=1);

namespace Hypervel\Reverb\Console\Components;

use Hypervel\Console\View\Components\Component;
use Symfony\Component\Console\Output\OutputInterface;

use function extract;
use function ob_end_clean;
use function ob_get_contents;
use function ob_start;

class Message extends Component
{
    /**
     * Render the component using the given arguments.
     */
    public function render(string $message, int $verbosity = OutputInterface::VERBOSITY_NORMAL): void
    {
        $this->renderView('message', [
            'message' => $message,
        ], $verbosity);
    }

    /**
     * Compile the given view contents.
     *
     * @param array<string, mixed> $data
     */
    protected function compile(string $view, array $data): string
    {
        extract($data);

        ob_start();

        include __DIR__ . "/views/{$view}.php";

        // @phpstan-ignore return.type (output buffering was started above)
        return tap(ob_get_contents(), function () {
            ob_end_clean();
        });
    }
}
