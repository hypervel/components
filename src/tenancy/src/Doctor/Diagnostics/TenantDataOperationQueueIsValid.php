<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Doctor\Diagnostics;

use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use InvalidArgumentException;

final class TenantDataOperationQueueIsValid extends Diagnostic
{
    public string $name = 'Tenant data-operation queue is valid';

    public string $group = 'tenancy';

    /**
     * Create the tenant data-operation queue diagnostic.
     */
    public function __construct(
        private readonly DataOperationPreflight $preflight,
    ) {
        parent::__construct();
    }

    /**
     * Get the Composer package that provides the diagnostic.
     */
    public function package(): string
    {
        return 'hypervel/tenancy';
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'valid' => 'The tenancy data-operation queue and external-state cleaners are valid.',
            'invalid' => Message::make(
                summary: 'The tenancy data-operation queue or external-state cleaner configuration is invalid.',
                remediation: 'Review tenancy.data_operations, its queue connection, and any registered external-state cleaners, then re-run `php artisan tenancy:schema:check`.',
            )->link(Link::docs('tenancy', 'data-operations')),
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        try {
            $this->preflight->validateQueue();
            $this->preflight->validateExternalStateCleaners();
        } catch (MisconfigurationException|InvalidArgumentException $exception) {
            return $this->fail('invalid')
                ->withDetails($exception->getMessage());
        }

        return $this->pass('valid');
    }
}
