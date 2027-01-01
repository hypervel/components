<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Doctor\Diagnostics;

use Hypervel\Contracts\Config\Repository;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Tenancy\Database\DataOperationPreflight;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use InvalidArgumentException;

final class TenantExportStorageIsValid extends Diagnostic
{
    public string $group = 'tenancy';

    /**
     * Create the tenant export storage diagnostic.
     */
    public function __construct(
        private readonly DataOperationPreflight $preflight,
        private readonly Repository $config,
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
            'not-configured' => 'Tenant archive export storage is not configured.',
            'valid' => 'Tenant archive storage, dataset participants and import finalizers are configured correctly.',
            'invalid' => Message::make(
                summary: 'The tenant archive configuration is invalid.',
                remediation: 'Check the Flysystem disk in tenancy.export.disk, replica settings, dataset participants and import finalizers.',
            )->link(Link::docs('tenancy', 'export-and-import')),
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        try {
            if ($this->config->nullableString('tenancy.export.disk', null) === null) {
                return $this->skip('not-configured');
            }

            $this->preflight->validateExportStorage();
        } catch (MisconfigurationException|InvalidArgumentException $exception) {
            return $this->fail('invalid')
                ->withDetails($exception->getMessage());
        }

        return $this->pass('valid');
    }
}
