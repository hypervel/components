<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Results;

use Hypervel\Contracts\Support\Arrayable;
use Hypervel\Doctor\Contracts\Fixable;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\DiagnosticDefinition;
use Hypervel\Doctor\EnvironmentMode;
use JsonSerializable;

use function array_column;

/**
 * @implements Arrayable<array<string, mixed>>
 */
final readonly class DiagnosticOutcome implements Arrayable, JsonSerializable
{
    /**
     * Create a new diagnostic outcome instance.
     *
     * @param null|Diagnostic $instance The instance that was checked, or null when it could not be built
     * @param EnvironmentMode $mode The mode of the application whose Doctor ran the diagnostic
     */
    public function __construct(
        public DiagnosticDefinition $diagnostic,
        public ?Diagnostic $instance,
        public DiagnosticResult $result,
        public EnvironmentMode $mode,
    ) {
    }

    /**
     * Determine whether this outcome may be fixed.
     */
    public function fixable(): bool
    {
        return $this->instance instanceof Fixable
            && $this->result->status === Status::Fail
            && $this->result->fixableIn($this->mode);
    }

    /**
     * Get the array representation of the outcome.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $source = $this->diagnostic->source();

        return [
            'class' => $this->diagnostic->class,
            'group' => $this->diagnostic->group,
            'name' => $this->diagnostic->name,
            'source' => [
                'label' => $source->label(),
                'package' => $source->package,
                'file' => $source->relativeFile,
                'application' => $source->application,
            ],
            'code' => $this->result->code,
            'status' => $this->result->status->value,
            'fixable' => $this->fixable(),
            'summary' => $this->result->summary,
            'details' => $this->result->details,
            'remediation' => $this->result->remediation,
            'links' => $this->links(),
        ];
    }

    /**
     * Get the JSON representation of the outcome.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [...$this->toArray(), 'links' => (object) $this->links(agent: true)];
    }

    /**
     * Get the result's links keyed by label.
     *
     * @return array<string, string>
     */
    private function links(bool $agent = false): array
    {
        return array_column(
            $this->result->links,
            $agent ? 'agentUrl' : 'url',
            'label',
        );
    }
}
