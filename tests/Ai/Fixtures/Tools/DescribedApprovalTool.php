<?php

declare(strict_types=1);

namespace Hypervel\Tests\Ai\Fixtures\Tools;

use Hypervel\Ai\Approvals\Approval;
use Hypervel\Ai\Concerns\InteractsWithApprovals;
use Hypervel\Ai\Contracts\Approvable;
use Hypervel\Ai\Contracts\Tool;
use Hypervel\Ai\Tools\Request;
use Hypervel\Contracts\JsonSchema\JsonSchema;

class DescribedApprovalTool implements Approvable, Tool
{
    use InteractsWithApprovals;

    /**
     * Get the tool's description.
     */
    public function description(): string
    {
        return 'Deletes the account after a confirmation the client renders.';
    }

    /**
     * Execute the tool.
     */
    public function handle(Request $request): string
    {
        return 'deleted';
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /**
     * Determine whether the tool needs approval for the given request.
     */
    protected function needsApproval(Request $request): Approval|bool
    {
        return Approval::required('Deletes the account.', data: ['scope' => 'account:delete']);
    }
}
