<?php

declare(strict_types=1);

namespace Hypervel\Testbench\Attributes;

use Attribute;
use Closure;
use Composer\Semver\Semver;
use Hypervel\Contracts\Foundation\Application as ApplicationContract;
use Hypervel\Foundation\Application;
use Hypervel\Testbench\Contracts\Attributes\Actionable;

use function preg_match;
use function trim;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class RequiresHypervel implements Actionable
{
    private readonly bool $satisfied;

    /**
     * Construct a new attribute.
     */
    public function __construct(
        public readonly string $versionRequirement
    ) {
        $constraint = trim($versionRequirement);

        // A bare version is a minimum in Testbench and an exact match in Composer.
        if (preg_match('/\Av?\d+(?:\.\d+)*(?:-?(?:dev|alpha|beta|rc|patch|p|pl)\.?\d*)?\z/i', $constraint)) {
            $constraint = '>=' . $constraint;
        }

        $this->satisfied = Semver::satisfies(Application::VERSION, $constraint);
    }

    /**
     * Handle the attribute.
     */
    public function handle(ApplicationContract $app, Closure $action): mixed
    {
        if (! $this->satisfied) {
            $action('markTestSkipped', ["Requires Hypervel Framework:{$this->versionRequirement}"]);
        }

        return null;
    }
}
