<?php

declare(strict_types=1);

namespace Hypervel\SdkGenerator\Console;

use Hypervel\SdkGenerator\Output\OutputManager;
use Hypervel\SdkGenerator\SdkGenerator;
use Symfony\Component\Console\Application as ConsoleApplication;

class Application extends ConsoleApplication
{
    /**
     * Register standalone SDK tooling without an application container.
     */
    public function __construct(SdkGenerator $generator, OutputManager $output)
    {
        parent::__construct('Hypervel SDK Generator');

        $this->addCommand(new GenerateCommand($generator, $output));
    }
}
