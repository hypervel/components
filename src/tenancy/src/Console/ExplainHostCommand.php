<?php

declare(strict_types=1);

namespace Hypervel\Tenancy\Console;

use Hypervel\Console\Command;
use Hypervel\Context\RequestContext;
use Hypervel\Coroutine\Exceptions\WaitTimeoutException;
use Hypervel\Http\RedirectResponse;
use Hypervel\Http\Request;
use Hypervel\Tenancy\Exceptions\MisconfigurationException;
use Hypervel\Tenancy\Exceptions\RoleMismatchException;
use Hypervel\Tenancy\Exceptions\TenancyException;
use Hypervel\Tenancy\Http\Middleware\ResolveTenant;
use Hypervel\Tenancy\Resolution\ResolutionOutcome;
use Hypervel\Tenancy\TenancyManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function array_filter;
use function array_values;
use function get_debug_type;
use function Hypervel\Coroutine\wait;
use function in_array;
use function is_string;

#[AsCommand(name: 'tenancy:explain-host')]
class ExplainHostCommand extends Command
{
    protected ?string $signature = 'tenancy:explain-host {host : The hostname to resolve} {--role= : The route role to apply}';

    /**
     * The console command description.
     */
    protected string $description
        = 'Explain how tenancy resolves a hostname';

    /**
     * Create the tenant-host explanation command.
     */
    public function __construct(
        protected ResolveTenant $resolver,
        protected TenancyManager $tenancy,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $host = (string) $this->argument('host');
        $option = $this->option('role');
        $role = is_string($option) && $option !== '' ? $option : null;

        try {
            $snapshot = wait(
                fn (): array => $this->resolve($host, $role),
            );
        } catch (WaitTimeoutException $exception) {
            throw new TenancyException(
                "Tenant resolution for host [{$host}] timed out.",
                previous: $exception,
            );
        }

        $this->table(['Field', 'Value'], $this->rows($snapshot));

        return in_array(
            $snapshot['result'],
            ['not found', 'role mismatch', 'misconfiguration'],
            true,
        ) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Resolve the synthetic request inside its isolated child coroutine.
     *
     * @return array<string, null|int|string>
     */
    protected function resolve(string $host, ?string $routeRole): array
    {
        // Coroutine propagation may seed the caller's tenant into this child.
        // A synthetic request must begin with the same empty frame as a new request.
        $this->tenancy->restoreState(null);

        $request = Request::create('/', server: [
            'HTTP_HOST' => $host,
            'HTTPS' => 'on',
            'SERVER_PORT' => 443,
        ]);
        RequestContext::set($request);
        $continued = false;

        try {
            $response = $this->resolver->handle(
                $request,
                static function () use (&$continued): null {
                    $continued = true;

                    return null;
                },
                $routeRole,
            );
        } catch (
            NotFoundHttpException
            |RoleMismatchException
            |MisconfigurationException $exception
        ) {
            return $this->snapshot(
                $request,
                match (true) {
                    $exception instanceof RoleMismatchException => 'role mismatch',
                    $exception instanceof MisconfigurationException => 'misconfiguration',
                    default => 'not found',
                },
                message: $exception instanceof RoleMismatchException
                    ? $exception->diagnosticMessage()
                    : $exception->getMessage(),
            );
        }

        if ($continued) {
            $role = $this->tenancy->currentRole();
            $outcome = $this->tenancy->resolution();
            $result = match (true) {
                $outcome !== null => 'resolved',
                $role?->resolver === 'token' => 'token deferral',
                $routeRole === null && $role !== null => 'optional tenantless continuation',
                default => 'resolver not applicable',
            };

            return $this->snapshot($request, $result);
        }

        if ($response instanceof RedirectResponse) {
            return $this->snapshot(
                $request,
                'redirect',
                redirect: $response->getTargetUrl(),
                status: $response->getStatusCode(),
            );
        }

        return $this->snapshot(
            $request,
            'handled unresolved request',
            response: $response instanceof Response
                ? $response::class
                : get_debug_type($response),
            status: $response instanceof Response
                ? $response->getStatusCode()
                : null,
        );
    }

    /**
     * Capture the private scalar result returned across the coroutine boundary.
     *
     * @return array<string, null|int|string>
     */
    protected function snapshot(
        Request $request,
        string $result,
        ?string $redirect = null,
        ?string $response = null,
        ?int $status = null,
        ?string $message = null,
    ): array {
        $outcome = $this->tenancy->resolution() ?? $request->attributes->get(ResolutionOutcome::class);
        $role = $outcome->role ?? $this->tenancy->currentRole();

        return [
            'host' => $request->getHost(),
            'scheme' => $request->getScheme(),
            'result' => $result,
            'tenant' => $outcome?->tenant->getTenantKey() ?? $this->tenancy->tenantKey(),
            'role' => $role?->name,
            'resolver' => $outcome->resolver ?? $role?->resolver,
            'domain' => $outcome?->domain?->hostname,
            'redirect' => $redirect,
            'response' => $response,
            'status' => $status,
            'message' => $message,
        ];
    }

    /**
     * Build the console report rows.
     *
     * @param array<string, null|int|string> $snapshot
     * @return list<array{string, int|string}>
     */
    protected function rows(array $snapshot): array
    {
        $rows = [
            ['Host', $snapshot['host'] ?? ''],
            ['Assumed scheme', $snapshot['scheme'] ?? ''],
            ['Result', $snapshot['result'] ?? ''],
            ['Tenant', $snapshot['tenant'] ?? ''],
            ['Role', $snapshot['role'] ?? ''],
            ['Resolver', $snapshot['resolver'] ?? ''],
            ['Matched domain', $snapshot['domain'] ?? ''],
            ['Redirect', $snapshot['redirect'] ?? ''],
            ['Response', $snapshot['response'] ?? ''],
            ['Status', $snapshot['status'] ?? ''],
            ['Message', $snapshot['message'] ?? ''],
            [
                'Note',
                'The production resolver ran; optional resolution events and unresolved handlers were not suppressed.',
            ],
        ];

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => $row[1] !== ''
                || in_array(
                    $row[0],
                    ['Host', 'Assumed scheme', 'Result', 'Note'],
                    true,
                ),
        ));
    }
}
