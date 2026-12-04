<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RoleMismatchException extends TenancyException implements HttpExceptionInterface
{
    /**
     * Create a role mismatch with a report-only diagnostic.
     */
    private function __construct(
        protected readonly string $diagnosticMessage,
    ) {
        // HTTP-exception messages reach clients even with debug disabled, so
        // operator detail travels through context() instead.
        parent::__construct();
    }

    /**
     * Create an exception for a route and domain role conflict.
     */
    public static function forDomain(string $routeRole, string $domainRole, string $host): self
    {
        return new self("Route role [{$routeRole}] conflicts with domain role [{$domainRole}] for [{$host}]. Align the route middleware role with the domain's configured type.");
    }

    /**
     * Create an exception for the landlord role on another host.
     */
    public static function landlordOffHost(string $host): self
    {
        return new self("The landlord role cannot be used on [{$host}]. Register it only on a configured landlord surface hostname.");
    }

    /**
     * Create an exception for a non-landlord role on the landlord host.
     */
    public static function nonLandlordOnLandlordHost(string $routeRole, string $host): self
    {
        return new self("Route role [{$routeRole}] cannot be used on configured landlord surface [{$host}]. Move the route to a tenant or central hostname, or use the landlord role.");
    }

    /**
     * Return the operator-facing diagnostic.
     */
    public function diagnosticMessage(): string
    {
        return $this->diagnosticMessage;
    }

    /**
     * Return diagnostic context for exception reporting.
     *
     * @return array{role_mismatch: string}
     */
    public function context(): array
    {
        return ['role_mismatch' => $this->diagnosticMessage];
    }

    /**
     * Return the non-disclosing HTTP status code.
     */
    public function getStatusCode(): int
    {
        return 404;
    }

    /**
     * Return response headers.
     *
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return [];
    }
}
