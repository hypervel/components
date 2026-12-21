<?php

declare(strict_types=1);

namespace Hypervel\OpenTelemetry\Integrations\Tenancy;

use Hypervel\Console\Command;
use Hypervel\Contracts\Events\Dispatcher;
use Hypervel\OpenTelemetry\Support\RequestTelemetryState;
use Hypervel\Queue\Jobs\JobContext;
use Hypervel\Support\Attributes\BootOnly;
use Hypervel\Tenancy\Concerns\TenantAwareCommand;
use Hypervel\Tenancy\Events\TenantResolved;
use Hypervel\Tenancy\TenancyManager;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeyInterface;
use Symfony\Component\Console\Input\InputInterface;

use function is_string;

class TenancyIntegration
{
    public const string TENANT_ID_ATTRIBUTE = 'hypervel.tenant.id';

    /** @var ContextKeyInterface<SpanInterface> */
    protected readonly ContextKeyInterface $grpcServerSpanKey;

    /**
     * Create the OpenTelemetry tenancy integration.
     */
    public function __construct(
        protected Dispatcher $events,
        protected TenancyManager $tenancy,
    ) {
        $this->grpcServerSpanKey = Context::createKey('hypervel.opentelemetry.tenancy.grpc_server_span');
    }

    /**
     * Listen for resolved request and gRPC tenants.
     */
    #[BootOnly]
    public function boot(): void
    {
        $this->events->listen(TenantResolved::class, function (TenantResolved $event): void {
            $this->attachResolvedTenant($event->tenant->getTenantKey());
        });
    }

    /**
     * Store the active gRPC server span in the operation context.
     */
    public function withGrpcServerSpan(ContextInterface $context, SpanInterface $span): ContextInterface
    {
        return $context->with($this->grpcServerSpanKey, $span);
    }

    /**
     * Attach the payload's effective tenant to a recording queue producer span.
     *
     * @param array<string, mixed> $payload
     */
    public function attachToQueueProducerSpan(SpanInterface $span, array $payload): void
    {
        $tenantKey = JobContext::value($payload, TenancyManager::LOG_CONTEXT_KEY);

        if (is_string($tenantKey) && $tenantKey !== '') {
            $span->setAttribute(self::TENANT_ID_ATTRIBUTE, $tenantKey);
        }
    }

    /**
     * Attach the active tenant to a recording queue consumer span.
     */
    public function attachToQueueConsumerSpan(SpanInterface $span): void
    {
        $tenantKey = $this->tenancy->tenantKey();

        if ($tenantKey !== null) {
            $span->setAttribute(self::TENANT_ID_ATTRIBUTE, $tenantKey);
        }
    }

    /**
     * Attach the active tenant to a recording single-tenant console command span.
     */
    public function attachToConsoleSpan(SpanInterface $span, Command $command, InputInterface $input): void
    {
        if (isset(class_uses_recursive($command)[TenantAwareCommand::class])
            && $input->hasOption('all-tenants')
            && $input->getOption('all-tenants') === true
        ) {
            return;
        }

        $tenantKey = $this->tenancy->tenantKey();

        if ($tenantKey !== null) {
            $span->setAttribute(self::TENANT_ID_ATTRIBUTE, $tenantKey);
        }
    }

    /**
     * Attach a resolved tenant to the active gRPC or HTTP server span.
     */
    protected function attachResolvedTenant(string $tenantKey): void
    {
        $grpcSpan = Context::getCurrent()->get($this->grpcServerSpanKey);

        if ($grpcSpan instanceof SpanInterface) {
            if ($grpcSpan->isRecording()) {
                $grpcSpan->setAttribute(self::TENANT_ID_ATTRIBUTE, $tenantKey);
            }

            return;
        }

        $requestState = RequestTelemetryState::current();

        if ($requestState !== null && ! $requestState->completed && $requestState->span?->isRecording()) {
            $requestState->span->setAttribute(self::TENANT_ID_ATTRIBUTE, $tenantKey);
        }
    }
}
