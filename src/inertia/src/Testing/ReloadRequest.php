<?php

declare(strict_types=1);

namespace Hypervel\Inertia\Testing;

use Hypervel\Foundation\Application;
use Hypervel\Foundation\Testing\Concerns\MakesHttpRequests;
use Hypervel\Inertia\Support\Header;
use Hypervel\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class ReloadRequest
{
    use MakesHttpRequests;

    /**
     * The application instance.
     */
    protected Application $app;

    /**
     * Create a new Inertia reload request instance.
     */
    public function __construct(
        protected string $url,
        protected string $component,
        protected string $version,
        protected ?string $only = null,
        protected ?string $except = null,
        ?Application $app = null
    ) {
        $this->app = $app ?? app();
    }

    /**
     * Execute the reload request with appropriate Inertia headers.
     *
     * @return TestResponse<SymfonyResponse>
     */
    public function __invoke(): TestResponse
    {
        $headers = [
            Header::INERTIA => 'true',
            Header::VERSION => $this->version,
        ];

        if (! blank($this->only)) {
            $headers[Header::PARTIAL_COMPONENT] = $this->component;
            $headers[Header::PARTIAL_ONLY] = $this->only;
        }

        if (! blank($this->except)) {
            $headers[Header::PARTIAL_COMPONENT] = $this->component;
            $headers[Header::PARTIAL_EXCEPT] = $this->except;
        }

        return $this->get($this->url, $headers);
    }
}
