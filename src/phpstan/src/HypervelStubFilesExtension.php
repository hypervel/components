<?php

declare(strict_types=1);

namespace Hypervel\PHPStan;

use Hypervel\Ai\Contracts\HasTools;
use Hypervel\Mcp\Client\Primitives\Tool as ClientTool;
use Hypervel\Mcp\Server\Tool as ServerTool;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\PhpDoc\StubFilesExtension;
use Symfony\Component\Finder\Finder;

use function class_exists;
use function interface_exists;

#[AutowiredService]
class HypervelStubFilesExtension implements StubFilesExtension
{
    /**
     * Get the stub files for the installed packages.
     */
    public function getFiles(): array
    {
        $files = [];

        foreach (Finder::create()->files()->name('*.stub')->in(__DIR__ . '/../stubs/common') as $stubFile) {
            $files[] = $stubFile->getRealPath();
        }

        // Inherited tools() return types must not reference MCP classes in apps without MCP.
        if (interface_exists(HasTools::class) && class_exists(ClientTool::class) && class_exists(ServerTool::class)) {
            $files[] = __DIR__ . '/../stubs/optional/AiHasToolsMcp.stub';
        }

        return $files;
    }
}
