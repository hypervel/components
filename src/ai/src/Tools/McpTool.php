<?php

declare(strict_types=1);

namespace Hypervel\Ai\Tools;

use Hypervel\Ai\Approvals\Approval;
use Hypervel\Ai\Concerns\InteractsWithApprovals;
use Hypervel\Ai\Contracts\Approvable;
use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Schema\SchemaNormalizer;
use Hypervel\Ai\Tools\Concerns\NormalizesMcpResult;
use Hypervel\Contracts\JsonSchema\JsonSchema;
use Hypervel\JsonSchema\JsonSchema as JsonSchemaFactory;
use Hypervel\JsonSchema\Types\ObjectType;
use Hypervel\JsonSchema\Types\Type;
use Hypervel\Mcp\Client\Primitives\Tool as ClientTool;
use Hypervel\Mcp\Client\Schema\ToolResult;
use Throwable;

class McpTool implements Approvable, Tool
{
    use InteractsWithApprovals;
    use NormalizesMcpResult;

    /**
     * The MCP client tool primitive class name.
     */
    protected const string MCP_CLIENT_TOOL = ClientTool::class;

    /**
     * The prefix applied to MCP client tool names.
     */
    protected const string NAME_PREFIX = 'mcp_tools_';

    /**
     * Create a new MCP client tool wrapper instance.
     *
     * @param ClientTool $tool
     */
    public function __construct(protected object $tool)
    {
    }

    /**
     * Determine whether the given value is an MCP client tool primitive.
     */
    public static function supports(mixed $tool): bool
    {
        return $tool instanceof ClientTool;
    }

    /**
     * Get the name of the tool.
     */
    public function name(): string
    {
        return self::NAME_PREFIX . $this->tool->name;
    }

    /**
     * Get the description of the tool's purpose.
     */
    public function description(): string
    {
        return $this->tool->description ?? $this->tool->title ?? $this->tool->name;
    }

    /**
     * Get the MCP annotations describing the tool's behavior.
     *
     * @return array<string, mixed>
     */
    public function annotations(): array
    {
        return $this->tool->annotations;
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): string
    {
        return $this->convertResult($this->tool->call($request->all()));
    }

    /**
     * Get the tool's schema definition.
     *
     * @return array<array-key, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        $input = $this->tool->inputSchema;

        if ($input === []) {
            return [];
        }

        try {
            $type = JsonSchemaFactory::fromArray(SchemaNormalizer::normalize($input));
        } catch (Throwable) {
            return [];
        }

        return $type instanceof ObjectType
            ? $type->getProperties()
            : [];
    }

    /**
     * Convert an MCP tool result into tool output.
     *
     * @param ToolResult $result
     */
    protected function convertResult(object $result): string
    {
        if ($result->isError) {
            return $this->errorResult($result);
        }

        if ($result->structuredContent !== null) {
            return $this->json($result->structuredContent);
        }

        return $this->text($result);
    }

    /**
     * Convert an MCP error result into tool output.
     *
     * @param ToolResult $result
     */
    protected function errorResult(object $result): string
    {
        $text = $this->text($result);

        if ($text === '' && $result->structuredContent !== null) {
            $text = $this->json($result->structuredContent);
        }

        return $this->errorMessage($text);
    }

    /**
     * Extract the text content from an MCP tool result.
     *
     * @param ToolResult $result
     */
    protected function text(object $result): string
    {
        return $result->text();
    }

    /**
     * Determine whether the tool needs approval for the given request.
     */
    protected function needsApproval(Request $request): Approval|bool
    {
        return false;
    }
}
