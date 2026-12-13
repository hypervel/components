<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Generators;

use Hypervel\Ai\AiServiceProvider;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Data\DataServiceProvider;
use Hypervel\Doctor\DoctorServiceProvider;
use Hypervel\Inertia\InertiaServiceProvider;
use Hypervel\Mcp\Server\McpServiceProvider;
use Hypervel\Pennant\PennantServiceProvider;
use Hypervel\Tests\Foundation\Modules\Concerns\CreatesTemporaryModules;
use PHPUnit\Framework\Attributes\DataProvider;

class ModuleGeneratorsTest extends TestCase
{
    use CreatesTemporaryModules;

    /**
     * Get the package providers needed by optional generators.
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders(ApplicationContract $app): array
    {
        return [
            AiServiceProvider::class,
            DataServiceProvider::class,
            DoctorServiceProvider::class,
            InertiaServiceProvider::class,
            McpServiceProvider::class,
            PennantServiceProvider::class,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('generators')]
    public function testGeneratorWritesToModuleWithModuleNamespace(
        string $command,
        array $arguments,
        string $expectedRelativePath,
        string $expectedNamespace,
    ): void {
        $module = $this->createTemporaryModule();

        $this->artisan($command, [
            ...$arguments,
            '--module' => $module->name,
            '--no-interaction' => true,
        ])->assertExitCode(0);

        $path = $module->sourcePath($expectedRelativePath);
        $this->assertFileExists($path);
        $this->assertStringContainsString("namespace {$expectedNamespace};", (string) file_get_contents($path));
    }

    /**
     * Provide every generator that delegates path and namespace resolution to GeneratorCommand.
     *
     * @return array<string, array{string, array<string, mixed>, string, string}>
     */
    public static function generators(): array
    {
        return [
            'make:cast' => ['make:cast', ['name' => 'OrderStatusCast'], 'Casts/OrderStatusCast.php', 'Modules\Shop\Casts'],
            'make:channel' => ['make:channel', ['name' => 'OrderChannel'], 'Broadcasting/OrderChannel.php', 'Modules\Shop\Broadcasting'],
            'make:class' => ['make:class', ['name' => 'OrderCalculator'], 'OrderCalculator.php', 'Modules\Shop'],
            'make:event' => ['make:event', ['name' => 'OrderPlaced'], 'Events/OrderPlaced.php', 'Modules\Shop\Events'],
            'make:exception' => ['make:exception', ['name' => 'OrderFailedException'], 'Exceptions/OrderFailedException.php', 'Modules\Shop\Exceptions'],
            'make:job' => ['make:job', ['name' => 'ProcessOrder'], 'Jobs/ProcessOrder.php', 'Modules\Shop\Jobs'],
            'make:job-middleware' => ['make:job-middleware', ['name' => 'RateLimitOrders'], 'Jobs/Middleware/RateLimitOrders.php', 'Modules\Shop\Jobs\Middleware'],
            'make:observer' => ['make:observer', ['name' => 'OrderObserver'], 'Observers/OrderObserver.php', 'Modules\Shop\Observers'],
            'make:request' => ['make:request', ['name' => 'StoreOrderRequest'], 'Http/Requests/StoreOrderRequest.php', 'Modules\Shop\Http\Requests'],
            'make:resource' => ['make:resource', ['name' => 'OrderResource'], 'Http/Resources/OrderResource.php', 'Modules\Shop\Http\Resources'],
            'make:rule' => ['make:rule', ['name' => 'ValidOrderCode'], 'Rules/ValidOrderCode.php', 'Modules\Shop\Rules'],
            'make:middleware' => ['make:middleware', ['name' => 'EnsureOrderOpen'], 'Http/Middleware/EnsureOrderOpen.php', 'Modules\Shop\Http\Middleware'],
            'make:agent' => ['make:agent', ['name' => 'OrderAssistant'], 'Ai/Agents/OrderAssistant.php', 'Modules\Shop\Ai\Agents'],
            'make:agent-middleware' => ['make:agent-middleware', ['name' => 'LogAgentPrompt'], 'Ai/Middleware/LogAgentPrompt.php', 'Modules\Shop\Ai\Middleware'],
            'make:tool' => ['make:tool', ['name' => 'LookupOrder'], 'Ai/Tools/LookupOrder.php', 'Modules\Shop\Ai\Tools'],
            'make:data' => ['make:data', ['name' => 'OrderData'], 'Data/OrderData.php', 'Modules\Shop\Data'],
            'make:diagnostic' => ['make:diagnostic', ['name' => 'OrdersAreValid'], 'Doctor/Diagnostics/OrdersAreValid.php', 'Modules\Shop\Doctor\Diagnostics'],
            'make:mcp-prompt' => ['make:mcp-prompt', ['name' => 'SummarizeOrderPrompt'], 'Mcp/Prompts/SummarizeOrderPrompt.php', 'Modules\Shop\Mcp\Prompts'],
            'make:mcp-resource' => ['make:mcp-resource', ['name' => 'OrderDetailsResource'], 'Mcp/Resources/OrderDetailsResource.php', 'Modules\Shop\Mcp\Resources'],
            'make:mcp-server' => ['make:mcp-server', ['name' => 'ShopServer'], 'Mcp/Servers/ShopServer.php', 'Modules\Shop\Mcp\Servers'],
            'make:mcp-tool' => ['make:mcp-tool', ['name' => 'CreateOrderTool'], 'Mcp/Tools/CreateOrderTool.php', 'Modules\Shop\Mcp\Tools'],
            'pennant:feature' => ['pennant:feature', ['name' => 'ExpressCheckout'], 'Features/ExpressCheckout.php', 'Modules\Shop\Features'],
            'inertia:middleware' => ['inertia:middleware', ['name' => 'HandleShopInertiaRequests'], 'Http/Middleware/HandleShopInertiaRequests.php', 'Modules\Shop\Http\Middleware'],
        ];
    }
}
