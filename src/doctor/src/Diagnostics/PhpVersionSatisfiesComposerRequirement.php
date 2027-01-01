<?php

declare(strict_types=1);

namespace Hypervel\Doctor\Diagnostics;

use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Hypervel\Doctor\Diagnostic;
use Hypervel\Doctor\Results\DiagnosticResult;
use Hypervel\Doctor\Results\Link;
use Hypervel\Doctor\Results\Message;
use Hypervel\Doctor\Support\InstalledPackages;
use Hypervel\Doctor\Support\PhpRuntime;
use RuntimeException;
use UnexpectedValueException;

use function implode;
use function preg_last_error_msg;
use function preg_replace;

final class PhpVersionSatisfiesComposerRequirement extends Diagnostic
{
    public string $name = 'PHP satisfies Composer';

    public string $group = 'environment';

    /**
     * Create a new diagnostic instance.
     */
    public function __construct(
        private readonly InstalledPackages $packages,
        private readonly PhpRuntime $php,
    ) {
        parent::__construct();
    }

    /**
     * Get the diagnostic's named message definitions.
     *
     * @return array<string, Message|string>
     */
    protected function messages(): array
    {
        return [
            'constraint-missing' => 'No applicable Composer PHP version constraints were found.',
            'satisfied' => 'The current PHP version satisfies the application and installed packages.',
            'unsatisfied' => Message::make(
                summary: 'PHP {version} does not satisfy the application or installed package requirements.',
                remediation: 'Use a compatible PHP version or install dependency versions that support this PHP version.',
            )->link(Link::docs('deployment', 'server-requirements')),
        ];
    }

    /**
     * Run the diagnostic.
     */
    public function check(): DiagnosticResult
    {
        $requirements = $this->packages->platformRequirements()['php']['requirements'] ?? [];

        if ($requirements === []) {
            return $this->skip('constraint-missing');
        }

        $version = $this->php->version;
        $parser = new VersionParser;

        try {
            $normalized = $parser->normalize($version);
        } catch (UnexpectedValueException) {
            // Composer strips distribution suffixes only when the version is otherwise invalid.
            $normalized = $parser->normalize(preg_replace('#^([^~+-]+).*$#', '$1', $version) ?? throw new RuntimeException(preg_last_error_msg()));
        }

        $unsatisfied = [];

        foreach ($requirements as $package => $constraint) {
            if (! Semver::satisfies($normalized, $constraint)) {
                $unsatisfied[] = "- {$package} requires php {$constraint}.";
            }
        }

        if ($unsatisfied === []) {
            return $this->pass('satisfied');
        }

        return $this->fail('unsatisfied', [
            'version' => $version,
        ])->withDetails(implode(PHP_EOL, $unsatisfied));
    }
}
