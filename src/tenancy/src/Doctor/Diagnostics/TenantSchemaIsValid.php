<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Doctor\Diagnostics;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Doctor\Attributes\DiagnosticMetadata;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\UnclassifiedTablesException;
use InvalidArgumentException;

#[DiagnosticMetadata(group: 'tenancy', package: 'hypervel/tenancy')]
final class TenantSchemaIsValid extends Diagnostic
{
    /**
     * Create the tenant schema diagnostic.
     */
    public function __construct(
        private readonly DataOperationPreflight $preflight,
        private readonly Repository $config,
    ) {
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'valid' => 'The tenancy schema and domain configuration are valid.',
            'unclassified' => Message::make(
                summary: 'One or more database tables are unclassified for tenancy.',
                remediation: 'Add a tenant_id column ($table->tenantUuid()) to each table or list it under schema.global_tables in config/tenancy.php, then run `php artisan tenancy:schema:check`.',
            )->link(Link::docs('tenancy', 'schema-classification')),
            'invalid' => Message::make(
                summary: 'The tenancy schema check failed.',
                remediation: 'Resolve the schema issue and re-run `php artisan tenancy:schema:check`.',
            )->link(Link::docs('tenancy', 'schema-checks')),
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        try {
            $exportDiskConfigured = $this->config->nullableString('tenancy.export.disk', null) !== null;
            $this->preflight->validateSchema(forArchive: $exportDiskConfigured);
        } catch (UnclassifiedTablesException $exception) {
            return $this->fail('unclassified')
                ->withDetails($exception->getMessage());
        } catch (MisconfigurationException|InvalidArgumentException $exception) {
            return $this->fail('invalid')
                ->withDetails($exception->getMessage());
        }

        return $this->pass('valid');
    }
}
