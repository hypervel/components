<?php

declare(strict_types=1);

namespace Hypervel\Tests\Integration\Ai\Database\Postgres;

use Generator;
use Hypervel\Ai\Ai;
use Hypervel\Ai\AiServiceProvider;
use Hypervel\Ai\AnonymousAgent;
use Hypervel\Ai\Contracts\ConversationStore;
use Hypervel\Ai\Contracts\Providers\TextProvider;
use Hypervel\Ai\Prompts\AgentPrompt;
use Hypervel\Ai\Responses\AgentResponse;
use Hypervel\Ai\Responses\Data\Meta;
use Hypervel\Ai\Responses\Data\TextUsage;
use Hypervel\Ai\Responses\StreamableAgentResponse;
use Hypervel\Ai\Storage\DatabaseConversationStore;
use Hypervel\Ai\Streaming\Events\TextDelta;
use Hypervel\Contracts\Foundation\Application;
use Hypervel\Support\Facades\DB;
use Hypervel\Support\Str;
use Hypervel\Tenancy\Models\Tenant;
use Hypervel\Tenancy\TenancyManager;
use Hypervel\Testbench\Attributes\RequiresDatabase;
use Hypervel\Tests\Integration\Tenancy\Fixtures\InteractsWithPostgresRls;
use Hypervel\Tests\Tenancy\TestCase;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;

use function dirname;

#[RequiresDatabase('pgsql')]
class AiTenancyRlsTest extends TestCase
{
    use InteractsWithPostgresRls;
    use VerifiesDoubles;

    protected function getPackageProviders(Application $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            AiServiceProvider::class,
        ];
    }

    protected function defineEnvironment(Application $app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set([
            'cache.default' => 'array',
        ]);
    }

    public function testDeferredStreamWritesUnderCapturedTenantRlsSessionAndRestoresConsumerTenant(): void
    {
        $this->withIsolatedPostgresRls(
            'ai',
            ['agent_conversations', 'agent_conversation_messages'],
            static function (): void {
                $aiMigration = require dirname(__DIR__, 5) . '/src/ai/database/migrations/2026_01_11_000001_create_agent_conversations_table.php';
                $aiMigration->up();
            },
            function (TenancyManager $tenancy, string $tenantVariable, string $bypassVariable): void {
                $tenantA = Tenant::factory()->create(['slug' => 'ai-rls-alpha']);
                $tenantB = Tenant::factory()->create(['slug' => 'ai-rls-beta']);
                /** @var DatabaseConversationStore $store */
                $store = $this->app->make(ConversationStore::class);
                $prompt = new AgentPrompt(
                    new AnonymousAgent('', [], []),
                    'Hello',
                    [],
                    Double::for(TextProvider::class)->strict(),
                    'model',
                );
                $response = new AgentResponse('invocation', 'Hello back', new TextUsage, new Meta('test', 'model'));

                $thenSession = null;
                $conversationId = (string) Str::uuid7();
                $stream = $tenancy->forTenant($tenantA, static function () use (&$thenSession, $store, $conversationId, $prompt, $response, $tenantVariable, $bypassVariable): StreamableAgentResponse {
                    return (new StreamableAgentResponse('inv-rls', static function (): Generator {
                        yield new TextDelta('1', 'msg', 'Hello', 1);
                    }))->usingContext(Ai::captureContext())->then(static function () use (&$thenSession, $store, $conversationId, $prompt, $response, $tenantVariable, $bypassVariable): void {
                        $thenSession = [
                            'tenant' => DB::scalar("select current_setting('{$tenantVariable}', true)"),
                            'bypass' => DB::scalar("select current_setting('{$bypassVariable}', true)"),
                        ];
                        $store->storeTurn($conversationId, 'RLS Streamed A', 'user', 1, $prompt, $response);
                    });
                });

                $consumerSessions = [];
                $tenancy->forTenant($tenantB, function () use ($stream, $tenantVariable, $tenantB, &$consumerSessions): void {
                    foreach ($stream as $event) {
                        $consumerSessions[] = DB::scalar("select current_setting('{$tenantVariable}', true)");
                    }

                    $this->assertSame($tenantB->id, DB::scalar("select current_setting('{$tenantVariable}', true)"));
                    $this->assertSame(0, DB::table('agent_conversations')->count());
                    $this->assertSame(0, DB::table('agent_conversation_messages')->count());
                });

                $this->assertSame([$tenantB->id], $consumerSessions);
                $this->assertIsArray($thenSession);
                $this->assertSame($tenantA->id, $thenSession['tenant']);
                $this->assertSame('false', $thenSession['bypass']);

                $this->assertRlsRejectsUnscopedQuery(static fn (): int => DB::table('agent_conversations')->count());
                $this->assertRlsRejectsUnscopedQuery(static fn (): int => DB::table('agent_conversation_messages')->count());

                $tenancy->forTenant($tenantA, function (): void {
                    $this->assertSame(1, DB::table('agent_conversations')->count());
                    $this->assertSame(2, DB::table('agent_conversation_messages')->count());
                });
            },
        );
    }
}
